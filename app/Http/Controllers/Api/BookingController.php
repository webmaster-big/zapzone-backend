<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Traits\RecordsPageAnalytics;
use App\Http\Traits\ScopesByAuthUser;
use App\Http\Traits\LimitsListingsToRequester;
use App\Traits\GeneratesAvailableTimeSlots;
use App\Mail\BookingConfirmation;
use App\Mail\BookingReminder;
use App\Mail\StaffBookingNotification;
use App\Services\DiscountService;
use App\Services\EmailNotificationService;
use App\Services\GmailApiService;
use App\Services\GoogleCalendarService;
use App\Models\ActivityLog;
use App\Http\Traits\CapturesChangeReason;
use App\Models\EmailNotification;
use App\Models\Booking;
use App\Models\BookingAttraction;
use App\Models\BookingInternalNote;
use App\Models\BookingInternalNoteRevision;
use App\Models\BookingAddOn;
use App\Models\Contact;
use App\Models\CustomerNotification;
use App\Models\Notification;
use App\Models\PackageTimeSlot;
use App\Models\User;
use App\Models\Membership;
use App\Services\MembershipBenefitService;
use App\Services\Checkout\BookingRepricer;
use App\Services\Checkout\CheckoutPricer;
use App\Services\Checkout\CheckoutTotalGuard;
use App\Services\Checkout\CustomPackagePricer;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Barryvdh\DomPDF\Facade\Pdf;

class BookingController extends Controller
{
    use \App\Http\Traits\ReversesGiftCards;
    use ScopesByAuthUser;
    use CapturesChangeReason;
    use LimitsListingsToRequester;
    use RecordsPageAnalytics;
    use GeneratesAvailableTimeSlots;

    /**
     * Free-text staff/guest notes are recorded as "changed", never as their content.
     *
     * activity_logs is append-only by design, so anything written there can never be redacted.
     * Internal notes are staff-private commentary about a guest, so copying the text into a
     * permanent, undeletable log creates a retention problem and a second place the note lives.
     */
    public const REDACTED_CHANGE_FIELDS = ['internal_notes', 'notes', 'special_requests'];

    private const CHECKOUT_KEY_CACHE_PREFIX = 'booking-checkout:';

    private const SYNC_OVERLAP_SECONDS = 300;

    private const SYNC_UNSUPPORTED_FILTERS = ['status', 'search', 'booking_date', 'date_from', 'date_to', 'customer_id', 'reference_number'];

    private const SPACE_RELATIONS = ['timeSlots:id,booking_id,room_id,status', 'timeSlots.room:id,name'];

    private static function redactedChange($oldValue, $newValue): array
    {
        $describe = static function ($value): string {
            if ($value === null || $value === '') {
                return 'empty';
            }

            return mb_strlen((string) $value) . ' characters';
        };

        return [
            'from' => $describe($oldValue),
            'to' => $describe($newValue),
            'redacted' => true,
        ];
    }

    private function applyBookingSearch($query, string $search): void
    {
        $terms = preg_split('/\s+/', trim($search), -1, PREG_SPLIT_NO_EMPTY);

        foreach ($terms as $term) {
            $like = '%' . $term . '%';
            $query->where(function ($q) use ($like, $term) {
                $q->where('reference_number', 'like', $like)
                  ->orWhere('guest_name', 'like', $like)
                  ->orWhere('guest_email', 'like', $like)
                  ->orWhere('guest_phone', 'like', $like)
                  ->orWhere('notes', 'like', $like)
                  ->orWhere('transaction_id', 'like', $like)
                  ->orWhere('guest_of_honor_name', 'like', $like)
                  ->orWhere('custom_package_name', 'like', $like)
                  ->orWhereHas('customer', function ($c) use ($like) {
                      $c->where('first_name', 'like', $like)
                        ->orWhere('last_name', 'like', $like)
                        ->orWhere('email', 'like', $like)
                        ->orWhere('phone', 'like', $like)
                        ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", [$like]);
                  })
                  ->orWhereHas('package', function ($p) use ($like) {
                      $p->where('name', 'like', $like);
                  })
                  ->orWhereHas('location', function ($l) use ($like) {
                      $l->where('name', 'like', $like);
                  })
                  ->orWhereHas('room', function ($r) use ($like) {
                      $r->where('name', 'like', $like);
                  });

                if (ctype_digit($term)) {
                    $q->orWhere('id', (int) $term);
                }

                // Phones are stored inconsistently ("+1 313-919-8233", "13139198233",
                // "2483107892"), so a raw LIKE only matches when the caller happens to type
                // the same punctuation. Compare digits-to-digits whenever the term has enough
                // digits to be a phone fragment.
                $termDigits = preg_replace('/\D+/', '', $term);
                if (strlen($termDigits) >= 4) {
                    $digitsLike = '%' . $termDigits . '%';
                    $strip = fn (string $col) => "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(COALESCE($col, ''), ' ', ''), '-', ''), '(', ''), ')', ''), '+', '')";
                    $q->orWhereRaw($strip('guest_phone') . ' LIKE ?', [$digitsLike])
                      ->orWhereHas('customer', function ($c) use ($digitsLike, $strip) {
                          $c->whereRaw($strip('phone') . ' LIKE ?', [$digitsLike]);
                      });
                }
            });
        }
    }

    private function bookingSyncScope(Request $request, ?User $authUser): string
    {
        if (! $authUser) {
            return 'none';
        }

        $pinned = in_array($authUser->role, ['location_manager', 'attendant'], true) && $authUser->location_id;
        $filter = $request->has('location_id') && is_scalar($request->location_id) ? (string) $request->location_id : '*';

        return implode(':', [
            (int) $authUser->id,
            (string) $authUser->role,
            (int) $authUser->company_id,
            $pinned ? (int) $authUser->location_id : '*',
            $filter,
        ]);
    }

    private function syncWindowStart(int $cursor): Carbon
    {
        $since = Carbon::createFromTimestamp($cursor, config('app.timezone'));

        return $since->getOffset() === now()->getOffset() ? $since : $since->subHour();
    }

    private function bookingIdsChangedSince(Carbon $since, ?User $authUser): array
    {
        $pinnedLocationId = $authUser && in_array($authUser->role, ['location_manager', 'attendant'], true) && $authUser->location_id
            ? (int) $authUser->location_id
            : null;

        return DB::table('bookings')
            ->when($pinnedLocationId, fn ($bookings) => $bookings->where('location_id', $pinnedLocationId))
            ->where('updated_at', '>=', $since)
            ->pluck('id')
            ->merge(DB::table('booking_internal_notes')
                ->where(function ($recent) use ($since) {
                    $recent->where('created_at', '>=', $since)->orWhere('edited_at', '>=', $since);
                })
                ->pluck('booking_id'))
            ->merge(DB::table('bookings')
                ->whereIn('customer_id', DB::table('customers')->where('updated_at', '>=', $since)->select('id'))
                ->pluck('id'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function bookingIdsDeletedSince(Request $request, ?User $authUser, Carbon $since): array
    {
        $trashed = Booking::onlyTrashed()->where('bookings.deleted_at', '>=', $since);
        $removed = \App\Models\BookingTombstone::tableExists()
            ? \App\Models\BookingTombstone::query()->where('removed_at', '>=', $since)
            : null;
        $locationFilter = $request->has('location_id') && is_scalar($request->location_id) ? $request->location_id : null;
        $companyLocations = $authUser && $authUser->company_id
            ? \App\Models\Location::where('company_id', $authUser->company_id)->select('id')
            : null;

        $this->applyAuthScope($trashed, $request);

        if ($companyLocations) {
            $trashed->whereIn('bookings.location_id', $companyLocations);
        }

        if ($removed) {
            if ($authUser && in_array($authUser->role, ['location_manager', 'attendant'], true) && $authUser->location_id) {
                $removed->where('location_id', $authUser->location_id);
            }

            if ($companyLocations) {
                $removed->where(function ($inCompany) use ($authUser, $companyLocations) {
                    $inCompany->where('company_id', $authUser->company_id)
                        ->orWhere(fn ($unstamped) => $unstamped->whereNull('company_id')->whereIn('location_id', $companyLocations));
                });
            }
        }

        foreach (array_filter([$trashed, $removed]) as $query) {
            if ($locationFilter !== null) {
                $query->where($query->getModel()->qualifyColumn('location_id'), $locationFilter);
            }
        }

        return $trashed->pluck('bookings.id')
            ->merge($removed?->pluck('booking_id') ?? [])
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    public function index(Request $request): JsonResponse
    {
        $updatedSince = $request->query('updated_since');
        if ($updatedSince !== null && (! is_string($updatedSince) || ! preg_match('/^\d{1,12}$/', $updatedSince))) {
            return response()->json([
                'success' => false,
                'message' => 'updated_since must be a sync cursor returned by this endpoint.',
            ], 422);
        }

        $staffRequester = app(\App\Services\AddOnRuleService::class)->isStaff($request->user('sanctum'));
        $syncRequested = $updatedSince !== null || $request->boolean('sync');
        $beforeId = $request->query('before_id');
        if ($syncRequested) {
            if (! $staffRequester) {
                return response()->json([
                    'success' => false,
                    'message' => 'Only staff can keep a synced copy of the bookings list.',
                ], 403);
            }

            foreach (self::SYNC_UNSUPPORTED_FILTERS as $filter) {
                if ($request->has($filter)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'A synced bookings list cannot be combined with filters.',
                    ], 422);
                }
            }

            if ($beforeId !== null && (! is_string($beforeId) || ! preg_match('/^\d{1,18}$/', $beforeId))) {
                return response()->json([
                    'success' => false,
                    'message' => 'before_id must be a booking id.',
                ], 422);
            }
        }

        $syncCursor = (string) (now()->getTimestamp() - self::SYNC_OVERLAP_SECONDS);

        try {
            $query = Booking::select(array_merge([
                    'id', 'reference_number', 'customer_id', 'package_id', 'location_id', 'room_id',
                    'is_custom_package', 'custom_package_name', 'custom_package_category', 'custom_package_terms',
                    'package_price_at_booking', 'price_per_additional_at_booking', 'package_pricing_type_at_booking',
                    'created_by', 'guest_name', 'guest_email', 'guest_phone', 'booking_date', 'booking_time',
                    'participants', 'duration', 'duration_unit', 'total_amount', 'amount_paid',
                    'discount_amount', 'applied_fees', 'applied_discounts', 'payment_method', 'payment_status', 'status', 'notes',
                    'special_requests', 'transaction_id',
                    'guest_address', 'guest_city', 'guest_state', 'guest_zip', 'guest_country',
                    'guest_of_honor_name', 'guest_of_honor_age', 'guest_of_honor_gender', 'checked_in_at', 'created_at', 'updated_at'
                ], $staffRequester ? ['internal_notes'] : []))
                ->with([
                    'customer:id,first_name,last_name,email,phone',
                    'package:id,name,price,category,display_label' . (\App\Models\Package::supportsEscapeRoomFlag() ? ',is_escape_room' : ''),
                    'location:id,name',
                    'room:id,name',
                    $staffRequester ? 'creator:id,first_name,last_name,email' : 'creator:id,first_name,last_name',
                    'attractions:id,name,price',  // BelongsToMany - pivot data loaded automatically
                    'addOns:id,name',       // BelongsToMany - pivot data loaded automatically
                    'customFieldResponses:id,respondable_type,respondable_id,label,value',
                    'payments:' . \App\Models\Payment::listColumns('id,payable_id,payable_type,status,method,card_last_four,card_type,amount,currency,paid_at,created_at'),
                    'timeSlots:id,booking_id,room_id,status',
                    'timeSlots.room:id,name',
                ]);

            if ($refusal = $this->limitListingToRequester($query, $request)) {
                return $refusal;
            }

            $this->applyAuthScope($query, $request);

            // bookings table has no direct company_id — scope through location instead
            $authUser = $this->resolveAuthUser($request);
            if ($authUser && $authUser->company_id) {
                $query->whereIn('bookings.location_id', \App\Models\Location::where('company_id', $authUser->company_id)->select('id'));
            }

            if ($request->has('location_id')) {
                $query->byLocation($request->location_id);
            }

            if ($request->has('reference_number')) {
                $query->where('reference_number', $request->reference_number);
            }

            if ($request->has('status')) {
                $query->byStatus($request->status);
            }

            if ($request->has('customer_id')) {
                $query->byCustomer($request->customer_id);
            }

            if ($request->has('booking_date')) {
                $query->byDate($request->booking_date);
            }

            if ($request->filled('date_from') && $request->filled('date_to')) {
                $from = Carbon::parse($request->date_from)->toDateString();
                $to = Carbon::parse($request->date_to)->toDateString();
                if ($from <= $to) {
                    $query->whereBetween('booking_date', [$from, $to]);
                }
            } elseif ($request->filled('date_from')) {
                $query->where('booking_date', '>=', Carbon::parse($request->date_from)->toDateString());
            } elseif ($request->filled('date_to')) {
                $query->where('booking_date', '<=', Carbon::parse($request->date_to)->toDateString());
            }

            if ($request->has('search')) {
                $this->applyBookingSearch($query, (string) $request->search);
            }

            $sync = null;
            if ($syncRequested) {
                $sync = [
                    'cursor' => $syncCursor,
                    'scope' => $this->bookingSyncScope($request, $authUser),
                ];
            }

            $sortBy = $request->get('sort_by', 'booking_date');
            $sortOrder = strtolower((string) $request->get('sort_order', 'desc'));
            if (!in_array($sortOrder, ['asc', 'desc'])) {
                $sortOrder = 'desc';
            }

            if ($syncRequested) {
                $query->orderBy('bookings.id', 'desc');
            } elseif (in_array($sortBy, ['booking_date', 'booking_time', 'total_amount', 'status', 'created_at', 'reference_number', 'participants', 'amount_paid', 'payment_status', 'payment_method', 'updated_at', 'id'])) {
                $query->orderBy($sortBy, $sortOrder);
            }

            $perPage = max(1, min((int) $request->get('per_page', 15), $updatedSince !== null ? 500 : 100));
            $page = $syncRequested && $beforeId !== null ? 1 : null;
            $onlyBelowCursorId = function ($listed) use ($syncRequested, $beforeId) {
                if ($syncRequested && $beforeId !== null) {
                    $listed->where('bookings.id', '<', (int) $beforeId);
                }
            };

            if ($updatedSince !== null) {
                $since = $this->syncWindowStart((int) $updatedSince);
                if ($since->lt(now()->subHours(3))) {
                    return response()->json([
                        'success' => false,
                        'message' => 'That sync cursor has expired. Download the bookings list again.',
                    ], 422);
                }

                $read = DB::transaction(function () use ($query, $request, $authUser, $since, $perPage, $page, $onlyBelowCursorId) {
                    $changedIds = $this->bookingIdsChangedSince($since, $authUser);
                    if (count($changedIds) > (int) config('booking_rules.sync_max_changed_ids', 10000)) {
                        return null;
                    }

                    $total = (clone $query)->count();
                    $deletedIds = $this->bookingIdsDeletedSince($request, $authUser, $since);
                    if ($deletedIds) {
                        $stillListed = (clone $query)->whereIn('bookings.id', $deletedIds)->pluck('bookings.id')->map(fn ($id) => (int) $id)->all();
                        $deletedIds = array_values(array_diff($deletedIds, $stillListed));
                    }
                    $query->whereIn('bookings.id', $changedIds);
                    $onlyBelowCursorId($query);

                    return [$query->paginate($perPage, ['*'], 'page', $page), $total, $deletedIds];
                });

                if ($read === null) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Too many bookings changed since that sync cursor. Download the bookings list again.',
                    ], 422);
                }

                [$bookings, $sync['total'], $sync['deleted_ids']] = $read;
            } else {
                $onlyBelowCursorId($query);
                $bookings = $query->paginate($perPage, ['*'], 'page', $page);
            }

            $data = [
                'bookings' => $bookings->items(),
                'pagination' => [
                    'current_page' => $bookings->currentPage(),
                    'last_page' => $bookings->lastPage(),
                    'per_page' => $bookings->perPage(),
                    'total' => $bookings->total(),
                    'from' => $bookings->firstItem(),
                    'to' => $bookings->lastItem(),
                ],
            ];
            if ($sync !== null) {
                $data['sync'] = $sync;
            }

            return response()->json([
                'success' => true,
                'data' => $data,
            ]);
        } catch (\Exception $e) {
            Log::error('Error in bookings index', [
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch bookings',
                'error' => config('app.debug') ? $e->getMessage() : 'Server error',
            ], 500);
        }
    }

    public function customerBookings(Request $request): JsonResponse
    {
        $query = Booking::select([
                'id', 'reference_number', 'customer_id', 'package_id', 'location_id', 'room_id',
                'is_custom_package', 'custom_package_name', 'custom_package_category', 'custom_package_terms',
                'package_price_at_booking', 'price_per_additional_at_booking', 'package_pricing_type_at_booking',
                'created_by', 'guest_name', 'guest_email', 'guest_phone',
                'guest_address', 'guest_city', 'guest_state', 'guest_zip', 'guest_country',
                'booking_date', 'booking_time',
                'participants', 'duration', 'duration_unit',
                'total_amount', 'amount_paid', 'discount_amount',
                'payment_method', 'payment_status', 'status',
                'notes', 'special_requests',
                'guest_of_honor_name', 'guest_of_honor_age', 'guest_of_honor_gender',
                'transaction_id', 'created_at', 'updated_at'
            ])
            ->with([
                'customer:id,first_name,last_name,email,phone',
                'package:id,name,price,category,display_label,duration,duration_unit',
                'location:id,name',
                'room:id,name',
                'creator:id,first_name,last_name',
                'attractions:id,name,price',
                'addOns:id,name',
                'payments:' . \App\Models\Payment::listColumns('id,payable_id,payable_type,status,method,card_last_four,card_type,amount,currency,paid_at,created_at'),
            ]);

        if ($refusal = $this->limitListingToRequester($query, $request)) {
            return $refusal;
        }

        if ($request->has('search')) {
            $this->applyBookingSearch($query, (string) $request->search);
        }

        if ($request->has('guest_email')) {
            $guestEmail = $request->guest_email;
            $query->where(function ($q) use ($guestEmail) {
                $q->where('guest_email', $guestEmail)
                  ->orWhereHas('customer', function ($customerQuery) use ($guestEmail) {
                      $customerQuery->where('email', $guestEmail);
                  });
            });
        }

        $sortBy = $request->get('sort_by', 'booking_date');
        $sortOrder = strtolower((string) $request->get('sort_order', 'desc'));
        if (!in_array($sortOrder, ['asc', 'desc'])) {
            $sortOrder = 'desc';
        }

        if (in_array($sortBy, ['booking_date', 'booking_time', 'total_amount', 'status', 'created_at', 'reference_number', 'participants', 'amount_paid', 'payment_status', 'payment_method', 'updated_at', 'id'])) {
            $query->orderBy($sortBy, $sortOrder);
        }

        $perPage = max(1, min((int) $request->get('per_page', 15), 100)); // Max 100 items per page
        $bookings = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => [
                'bookings' => $bookings->items(),
                'pagination' => [
                    'current_page' => $bookings->currentPage(),
                    'last_page' => $bookings->lastPage(),
                    'per_page' => $bookings->perPage(),
                    'total' => $bookings->total(),
                    'from' => $bookings->firstItem(),
                    'to' => $bookings->lastItem(),
                ],
            ],
        ]);
    }


    public function store(Request $request, DiscountService $discounts): JsonResponse
    {
        $data = $request->all();
        foreach ($data as $key => $value) {
            if ($value === 'undefined' || $value === 'null') {
                $data[$key] = null;
            }
        }
        if (isset($data['guest_email']) && trim((string) $data['guest_email']) === '') {
            $data['guest_email'] = null;
        }
        $request->merge($data);

        $customPricer = app(CustomPackagePricer::class);
        $customRequested = ! in_array($request->input('custom_package'), [null, ''], true);

        if ($customRequested) {
            if (! \App\Support\StaffActor::current()) {
                return response()->json([
                    'success' => false,
                    'code' => CustomPackagePricer::STAFF_ONLY_CODE,
                    'message' => CustomPackagePricer::STAFF_ONLY_MESSAGE,
                ], 422);
            }

            if (! in_array($request->input('package_id'), [null, ''], true)) {
                return $this->customPackageRefusal('package_id', CustomPackagePricer::HAS_PACKAGE_MESSAGE);
            }

            if (! empty($request->input('additional_attractions'))) {
                return $this->customPackageRefusal('additional_attractions', CustomPackagePricer::ATTRACTIONS_MESSAGE);
            }

            if ($discountField = $customPricer->firstDiscountField($request->all())) {
                return $this->customPackageRefusal($discountField, CustomPackagePricer::DISCOUNT_MESSAGE);
            }
        }

        $staffCreating = app(\App\Services\AddOnRuleService::class)->isStaff($request->user('sanctum'));

        $validated = $request->validate([
            'customer_id' => $staffCreating
                ? 'nullable|required_without:guest_name|exists:customers,id'
                : 'nullable|integer|required_without:guest_name',
            'guest_name' => 'nullable|required_without:customer_id|string|max:255',
            'guest_email' => $staffCreating
                ? 'nullable|email|max:255'
                : 'nullable|required_with:guest_name|email|max:255',
            'guest_phone' => 'nullable|string|max:20',
            'guest_address' => 'nullable|string|max:255',
            'guest_city' => 'nullable|string|max:100',
            'guest_state' => 'nullable|string|max:50',
            'guest_zip' => 'nullable|string|max:20',
            'guest_country' => 'nullable|string|max:100',
            'package_id' => [
                'nullable',
                'exists:packages,id',
                function ($attribute, $value, $fail) {
                    if ($value) {
                        $package = \App\Models\Package::find($value);
                        if ($package && !$package->is_active) {
                            $fail('The selected package is currently not available for booking.');
                        }
                    }
                },
            ],
            'location_id' => 'required|exists:locations,id',
            'room_id' => 'nullable|exists:rooms,id',
            'room_ids' => 'nullable|array|max:20',
            'room_ids.*' => 'integer|distinct|exists:rooms,id',
            'created_by' => 'nullable|exists:users,id',
            'gift_card_id' => 'nullable|exists:gift_cards,id',
            'promo_id' => 'nullable|exists:promos,id',
            'membership_id' => 'nullable|exists:memberships,id',
            'membership_applied' => 'nullable|array',
            'membership_applied.*.membership_plan_benefit_id' => 'nullable|integer',
            'membership_applied.*.benefit_type' => 'nullable|string',
            'membership_applied.*.value_mode' => 'nullable|string',
            'membership_applied.*.value_applied' => 'nullable|numeric',
            'promo_code' => 'nullable|string',
            'gift_card_code' => 'nullable|string',
            'type' => ['required', Rule::in(['package'])],
            'booking_date' => 'required|date',
            'booking_time' => 'required|date_format:H:i',
            'participants' => 'required|integer|min:1',
            'duration' => 'required|numeric|min:0.01',
            'overlap_override_token' => 'nullable|string',
            'duration_unit' => ['required', Rule::in(['hours', 'minutes', 'hours and minutes'])],
            'total_amount' => 'required|numeric|min:0',
            'amount_paid' => 'numeric|min:0',
            'discount_amount' => 'nullable|numeric|min:0',
            'applied_fees' => 'nullable|array',
            'applied_fees.*.fee_name' => 'required_with:applied_fees|string|max:255',
            'applied_fees.*.fee_amount' => 'required_with:applied_fees|numeric|min:0',
            'applied_fees.*.fee_application_type' => ['required_with:applied_fees', Rule::in(['additive', 'inclusive'])],
            'applied_fees.*.fee_label' => 'sometimes|nullable|string|max:64',
            'applied_fees.*.fee_calculation_type' => ['sometimes', 'nullable', Rule::in(['fixed', 'percentage'])],
            'applied_fees.*.fee_support_id' => 'sometimes|nullable|integer',
            'applied_discounts' => 'nullable|array',
            'applied_discounts.*.discount_name' => 'required_with:applied_discounts|string|max:255',
            'applied_discounts.*.discount_amount' => 'required_with:applied_discounts|numeric|min:0',
            'applied_discounts.*.discount_type' => ['required_with:applied_discounts', Rule::in(['fixed', 'percentage'])],
            'applied_discounts.*.original_price' => 'required_with:applied_discounts|numeric|min:0',
            'applied_discounts.*.special_pricing_id' => 'nullable|integer',
            'applied_discounts.*.source' => 'nullable|string',
            'applied_discounts.*.discount_label' => 'nullable|string|max:50',
            'applied_discounts.*.unit_discount_amount' => 'nullable|numeric|min:0',
            'applied_discounts.*.quantity' => 'nullable|integer|min:1',
            'payment_method' => ['nullable', Rule::in(['card', 'in-store', 'paylater', 'authorize.net'])],
            'notes' => 'nullable|string',
            // POST /bookings is public for storefront checkout, so it must not be able to put
            // anything into the staff log — which is permanent and cannot be deleted.
            'send_notification' => 'nullable|boolean',
            'send_email' => 'nullable|boolean',
            'sent_email_to_staff' => 'nullable|boolean',
            'special_requests' => 'nullable|string',
            'guest_of_honor_name' => 'nullable|string|max:255',
            'guest_of_honor_age' => 'nullable|integer|min:0|max:150',
            'guest_of_honor_gender' => ['nullable', Rule::in(['male', 'female', 'other'])],
            'transaction_id' => 'nullable|string|max:255',
            'attraction_ids' => 'nullable|array',
            'attraction_ids.*' => 'exists:attractions,id',
            'addon_ids' => 'nullable|array',
            'addon_ids.*' => 'exists:add_ons,id',
            'additional_attractions' => 'nullable|array',
            'additional_attractions.*.attraction_id' => 'required|exists:attractions,id',
            'additional_attractions.*.quantity' => 'required|integer|min:1',
            'additional_attractions.*.price_at_booking' => 'nullable|numeric|min:0',
            'additional_addons' => 'nullable|array',
            'additional_addons.*.addon_id' => 'required|exists:add_ons,id',
            'additional_addons.*.quantity' => 'required|integer|min:1',
            'additional_addons.*.price_at_booking' => 'nullable|numeric|min:0',
            'sms_consent' => 'nullable|boolean',
            'custom_fields' => 'nullable|array|max:50',
            'custom_fields.*.id' => 'required_with:custom_fields|integer|min:1',
            'custom_fields.*.value' => 'nullable|boolean',
            'checkout_key' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            'book_another' => 'nullable|boolean',
            'custom_package' => 'nullable|array',
        ]);

        $customPackageInput = $validated['custom_package'] ?? null;
        unset($validated['custom_package']);

        $roomIds = array_values(array_unique(array_map('intval', array_filter((array) ($validated['room_ids'] ?? [])))));
        unset($validated['room_ids']);

        if (count($roomIds) > 1 && ! $customRequested) {
            return response()->json([
                'success' => false,
                'message' => 'Only a custom package booking can use more than one space.',
                'errors' => ['room_ids' => ['Only a custom package booking can use more than one space.']],
            ], 422);
        }

        if ($roomIds === [] && ! empty($validated['room_id'])) {
            $roomIds = [(int) $validated['room_id']];
        }

        if ($roomIds !== []) {
            $validated['room_id'] = $roomIds[0];
        }

        $customFieldAnswers = $validated['custom_fields'] ?? null;
        unset($validated['custom_fields']);

        $checkoutKey = $validated['checkout_key'] ?? null;
        $bookAnother = (bool) ($validated['book_another'] ?? false);
        unset($validated['checkout_key'], $validated['book_another']);

        $rules = app(\App\Services\AddOnRuleService::class);
        $isStaff = $rules->isStaff($request->user('sanctum'));
        $addOnLines = $rules->normalize($validated['additional_addons'] ?? [], 'addon_id', 'price_at_booking');
        $attractionLines = $rules->normalize($validated['additional_attractions'] ?? [], 'attraction_id', 'price_at_booking');

        $customTerms = null;
        if ($customRequested) {
            $customTerms = $customPricer->normalizeTerms($customPackageInput);

            if ($denied = $this->denyStaffElsewhere((int) $validated['location_id'], 'location')) {
                $switchTo = $denied->getData(true)['switch_location_id'] ?? null;
                $switchName = $switchTo ? \App\Models\Location::find($switchTo)?->name : null;

                return response()->json(array_filter([
                    'success' => false,
                    'message' => $switchName
                        ? "To book at {$switchName}, switch to {$switchName} in the sidebar first."
                        : 'You can only book a custom package at your own location.',
                    'switch_location_id' => $switchTo,
                ], fn ($value) => $value !== null), 403);
            }

            $customAssessment = $customPricer->assess($customTerms, [
                'location_id' => (int) $validated['location_id'],
                'room_id' => $validated['room_id'] ?? null,
                'room_ids' => $roomIds,
                'participants' => (int) $validated['participants'],
                'add_on_lines' => $addOnLines,
                'client_total' => $validated['total_amount'],
                'amount_paid' => $validated['amount_paid'] ?? 0,
            ]);

            if ($customAssessment['refusal']) {
                return response()->json($customAssessment['refusal']['body'], $customAssessment['refusal']['status']);
            }

            $addOnLines = $this->customPricedAddOnLines($customAssessment['lines']);
            $validated = array_merge($validated, $customPricer->columnsFor($customTerms), [
                'package_id' => null,
                'total_amount' => $customAssessment['total_amount'],
                'applied_fees' => $customAssessment['applied_fees'] ?: null,
                'discount_amount' => '0.00',
                'applied_discounts' => null,
            ]);
        }

        if (! $isStaff && in_array($validated['payment_method'] ?? null, ['in-store', 'card'], true)) {
            Log::warning('A checkout without a staff login asked to be recorded as paid at the venue; saved as pay later instead', [
                'requested_payment_method' => $validated['payment_method'],
                'location_id' => $validated['location_id'] ?? null,
                'ip' => $request->ip(),
            ]);
            $validated['payment_method'] = 'paylater';
        }

        if (! $isStaff && ($validated['payment_method'] ?? 'paylater') === 'paylater') {
            $validated['amount_paid'] = 0;
        }

        if (! $isStaff) {
            $requester = $request->user('sanctum');
            $validated['customer_id'] = $requester instanceof \App\Models\Customer ? $requester->id : null;
            $validated['created_by'] = null;

            if ($validated['customer_id'] === null && (empty($validated['guest_name']) || empty($validated['guest_email']))) {
                return response()->json([
                    'success' => false,
                    'message' => 'Please enter the guest name and email.',
                    'errors' => ['guest_email' => ['Please enter the guest name and email.']],
                ], 422);
            }
        }

        if (empty($validated['package_id']) && $customTerms === null) {
            if ((string) config('booking_rules.package_required', 'log') === 'enforce') {
                return response()->json([
                    'success' => false,
                    'message' => 'Please choose a package for this booking.',
                ], 422);
            }

            Log::warning('Booking store without package_id (log-only)', [
                'location_id' => $validated['location_id'] ?? null,
                'staff' => $isStaff,
                'guest_email' => $validated['guest_email'] ?? null,
            ]);

            if (! empty($validated['room_id'])) {
                return response()->json([
                    'success' => false,
                    'message' => 'Choose a package for this booking before giving it a space.',
                ], 422);
            }
        }

        if (!empty($validated['package_id'])) {
            $bookedPackage = \App\Models\Package::find($validated['package_id']);
            if ($bookedPackage && (int) ($validated['location_id'] ?? 0) !== (int) $bookedPackage->location_id) {
                Log::warning('Booking location_id did not match package location; corrected to package location', [
                    'package_id' => $bookedPackage->id,
                    'submitted_location_id' => $validated['location_id'] ?? null,
                    'package_location_id' => $bookedPackage->location_id,
                ]);
                $validated['location_id'] = $bookedPackage->location_id;
            }

            // a booking lasts as long as its package says it does — staff choose the package, never
            // the length, so a submitted duration is only ever a mirror of the package's own
            if ($bookedPackage) {
                $submittedMinutes = $this->getDurationInMinutes($validated['duration'], $validated['duration_unit']);
                $packageMinutes = $this->getDurationInMinutes($bookedPackage->duration, $bookedPackage->duration_unit);

                if ($packageMinutes > 0 && $submittedMinutes !== $packageMinutes) {
                    Log::warning('Booking duration did not match the package; corrected to the package duration', [
                        'package_id' => $bookedPackage->id,
                        'submitted' => $validated['duration'] . ' ' . $validated['duration_unit'],
                        'package' => $bookedPackage->duration . ' ' . $bookedPackage->duration_unit,
                    ]);

                    $validated['duration'] = $bookedPackage->duration;
                    $validated['duration_unit'] = $bookedPackage->duration_unit;
                }
            }
        }

        if (\App\Support\OnlineBookingGate::closedFor($request->user('sanctum'), [$validated['location_id']])) {
            return \App\Support\OnlineBookingGate::refusal();
        }

        $bookingDate = Carbon::parse($validated['booking_date'])->toDateString();
        $bookingTime = $validated['booking_time'];
        $bookingLocationId = (int) $validated['location_id'];
        $bookingEndTime = Carbon::parse($bookingTime)
            ->addMinutes($this->getDurationInMinutes($validated['duration'], $validated['duration_unit']))
            ->format('H:i');
        if (! $isStaff && !empty($validated['room_id']) && !empty($validated['package_id'])) {
            $packageRoomIds = \App\Models\Package::query()->select(['id'])->whereKey($validated['package_id'])->first()?->rooms()->pluck('rooms.id')->map(fn ($id) => (int) $id)->all() ?? [];

            if ($packageRoomIds !== [] && ! in_array((int) $validated['room_id'], $packageRoomIds, true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'That space is not part of this package. Please choose another time.',
                ], 422);
            }
        }

        $blockGuard = app(\App\Services\AvailabilityBlockGuard::class);
        $blockedPackageId = !empty($validated['package_id']) ? (int) $validated['package_id'] : null;
        $blockedRoomId = !empty($validated['room_id']) ? (int) $validated['room_id'] : null;
        $addedAttractionIds = array_column($attractionLines, 'id');
        $blockedPeriods = $blockGuard->forPackageBooking(
            $bookingLocationId,
            $blockedPackageId,
            $blockedRoomId,
            $bookingDate,
            $bookingTime,
            $bookingEndTime,
            $addedAttractionIds
        );
        foreach (array_slice($roomIds, 1) as $extraRoomId) {
            $blockedPeriods = $blockedPeriods
                ->merge($blockGuard->forPackageBooking($bookingLocationId, $blockedPackageId, $extraRoomId, $bookingDate, $bookingTime, $bookingEndTime, $addedAttractionIds))
                ->unique('id')
                ->values();
        }
        $closedMessage = $blockGuard->addedAttractionsMessage($blockedPeriods, $blockedPackageId, $blockedRoomId, $addedAttractionIds)
            ?? 'The selected date or time is closed. Please choose another slot.';
        if ($refusal = $blockGuard->refusal($request, $blockedPeriods, $closedMessage)) {
            return $refusal;
        }

        $requestCarriesCode = !empty($validated['gift_card_code']) || !empty($validated['gift_card_id'])
            || !empty($validated['promo_code']) || !empty($validated['promo_id']);

        $earlierAttempt = ($requestCarriesCode && !$checkoutKey) ? null : $this->earlierAttempt($validated, $checkoutKey);
        $sameCheckoutTriedBefore = $checkoutKey && $earlierAttempt !== null;

        if ($earlierAttempt && $checkoutKey && !$this->isSameCheckout($earlierAttempt, $validated)) {
            if (!$isStaff && !$bookAnother
                && (int) $earlierAttempt->package_id === (int) ($validated['package_id'] ?? 0)
                && (int) $earlierAttempt->location_id === (int) $validated['location_id']
                && $this->bookingWentThrough($earlierAttempt)) {
                Log::info('Keyed checkout repeated with different guest details after the first attempt went through; asking first', [
                    'existing_booking_id' => $earlierAttempt->id,
                    'checkout_key' => $checkoutKey,
                ]);

                return response()->json([
                    'success' => false,
                    'code' => 'BOOKED_SAME_TIME',
                    'message' => 'A booking was already made from this page a moment ago. Choose OK only if you want to make another booking; otherwise please check your email or call us first so you are not charged twice.',
                ], 409);
            }

            $earlierAttempt = null;
        }

        if ($earlierAttempt && $this->bookingWentThrough($earlierAttempt)) {
            Log::info('Repeat of a checkout that already went through refused', [
                'existing_booking_id' => $earlierAttempt->id,
                'package_id' => $validated['package_id'] ?? null,
                'checkout_key' => $checkoutKey,
            ]);

            return response()->json([
                'success' => false,
                'code' => 'ALREADY_BOOKED',
                'message' => $isStaff
                    ? "This booking was already saved (reference {$earlierAttempt->reference_number}). Check it in Bookings before taking payment again."
                    : "This booking already went through (reference {$earlierAttempt->reference_number}), so your card was not charged again. Please check your email for your confirmation.",
                'reference_number' => $earlierAttempt->reference_number,
                'booking_id' => $earlierAttempt->id,
                'checkout_token' => $isStaff
                    || $checkoutKey
                    || (($alreadyBookedAsker = $request->user('sanctum')) instanceof \App\Models\Customer && (int) $earlierAttempt->customer_id === (int) $alreadyBookedAsker->id)
                    ? \App\Support\CheckoutToken::for('booking', $earlierAttempt->id)
                    : null,
                'confirmation_pending' => $earlierAttempt->status === 'confirmed'
                    && empty($earlierAttempt->qr_code_path)
                    && !$this->bookingWasCharged($earlierAttempt),
                'booking' => [
                    'package_name' => $earlierAttempt->package?->name,
                    'booking_date' => Carbon::parse($earlierAttempt->booking_date)->toDateString(),
                    'booking_time' => Carbon::parse($earlierAttempt->booking_time)->format('H:i'),
                    'participants' => (int) $earlierAttempt->participants,
                    'total_amount' => (float) $earlierAttempt->total_amount,
                    'amount_paid' => (float) $earlierAttempt->amount_paid,
                    'booking_fee' => \App\Support\BookingFee::netForPayable(\App\Models\Payment::TYPE_BOOKING, $earlierAttempt->id),
                ],
            ], 409);
        }

        if (\App\Support\OnlineBookingGate::packageClosedOnline($validated['package_id'] ?? null)) {
            $packageRemoved = \App\Support\OnlineBookingGate::packageRemoved($validated['package_id'] ?? null);
            $staffAtPackage = app(\App\Services\AvailabilityBlockGuard::class)->isStaff(
                $request,
                \App\Support\OnlineBookingGate::packageLocationId($validated['package_id'] ?? null) ?? (int) $validated['location_id']
            );

            if ($packageRemoved || !$staffAtPackage) {
                if ($earlierAttempt && $checkoutKey && $earlierAttempt->status === 'pending'
                    && $earlierAttempt->payment_method === 'authorize.net'
                    && !$this->bookingWasCharged($earlierAttempt)) {
                    if ($earlierAttempt->created_at && $earlierAttempt->created_at->gt(now()->subMinutes(2))) {
                        return $this->attemptInProgressResponse();
                    }

                    if (!$this->releaseUnlessCharging(
                        $earlierAttempt,
                        $packageRemoved ? 'was released because its package was deleted' : 'was released because its package can no longer be booked online',
                        $staffAtPackage ? $request->user('sanctum')?->id : null
                    )) {
                        return $this->attemptInProgressResponse();
                    }
                }

                return \App\Support\OnlineBookingGate::packageRefusal($validated['package_id'] ?? null, $sameCheckoutTriedBefore, $staffAtPackage);
            }
        }

        if ($earlierAttempt && !$requestCarriesCode && $this->isUnchangedRetryOf($earlierAttempt, $validated, $addOnLines, $attractionLines, $roomIds)) {
            $earlierAttempt->load($isStaff
                ? ['customer', 'package', 'location', 'room', 'creator', 'attractions', 'addOns']
                : ['package', 'location', 'room', 'attractions', 'addOns']);
            if (! $isStaff) {
                $earlierAttempt->makeHidden(['internal_notes', 'notes', 'special_requests', 'guest_name', 'guest_phone', 'guest_address', 'guest_city', 'guest_state', 'guest_zip', 'guest_country', 'customer_id', 'created_by', 'overlap_override_by', 'applied_discounts', 'gift_card_id', 'promo_id', 'membership_id']);

                $replayAsker = $request->user('sanctum');
                if (! $checkoutKey && ! ($replayAsker instanceof \App\Models\Customer && (int) $earlierAttempt->customer_id === (int) $replayAsker->id)) {
                    $earlierAttempt->makeHidden(['reference_number']);
                }
            }
            if ($isStaff) {
                $earlierAttempt->loadMissing(self::SPACE_RELATIONS);
            }
            Log::info('Duplicate booking prevented (existing pending found)', [
                'existing_booking_id' => $earlierAttempt->id,
                'package_id' => $validated['package_id'] ?? null,
                'customer_id' => $validated['customer_id'] ?? null,
                'guest_email' => $validated['guest_email'] ?? null,
            ]);
            return response()->json([
                'success' => true,
                'message' => 'Booking already exists',
                'data' => $earlierAttempt,
                'checkout_token' => $isStaff
                    || $checkoutKey
                    || (($replayRequester = $request->user('sanctum')) instanceof \App\Models\Customer && (int) $earlierAttempt->customer_id === (int) $replayRequester->id)
                    ? \App\Support\CheckoutToken::for('booking', $earlierAttempt->id)
                    : null,
            ], 200);
        }

        if ($earlierAttempt && $checkoutKey && $earlierAttempt->status === 'pending'
            && $earlierAttempt->payment_method === 'authorize.net'
            && !$this->bookingWasCharged($earlierAttempt)) {
            if ($earlierAttempt->created_at && $earlierAttempt->created_at->gt(now()->subMinutes(2))) {
                return $this->attemptInProgressResponse();
            }

            if (!$this->releaseUnlessCharging($earlierAttempt, 'was replaced by a new attempt from the same checkout', $isStaff ? $request->user('sanctum')?->id : null, true)) {
                return $this->attemptInProgressResponse();
            }
        }

        $alreadyBooked = (!$isStaff && !$bookAnother) ? $this->paidBookingAtThisTime($validated) : null;
        if ($alreadyBooked) {
            $bookedWhen = Carbon::parse($alreadyBooked->booking_date)->format('M j') . ' at ' . Carbon::parse($alreadyBooked->booking_time)->format('g:i A');
            $sameTimeAsker = $request->user('sanctum');
            $askerOwnsIt = $sameTimeAsker instanceof \App\Models\Customer && (int) $alreadyBooked->customer_id === (int) $sameTimeAsker->id;

            return response()->json([
                'success' => false,
                'code' => 'BOOKED_SAME_TIME',
                'message' => "You already have " . ($alreadyBooked->package?->name ?? 'this') . " booked for {$bookedWhen}"
                    . ($askerOwnsIt ? " (reference {$alreadyBooked->reference_number})" : '')
                    . ". Do you want to book another one for the same time?",
                'reference_number' => $askerOwnsIt ? $alreadyBooked->reference_number : null,
            ], 409);
        }

        $overlapOverride = [];
        $overlapLetThrough = false;

        if (!empty($validated['room_id'])) {
            $slotConflicts = $this->roomConflicts($roomIds, $bookingDate, $bookingTime, $validated['duration'], $validated['duration_unit']);

            // Spaces in one area group start apart from each other so staff can run them. This is a
            // comfort rule, not a double booking: at a ten-table venue one party at 3pm would block
            // every table for a quarter of an hour, which would make walk-ins nearly impossible. So
            // it is recorded and shown, never refused — the schedules warn before staff even click.
            $staggeredRooms = array_values(array_filter($roomIds, fn (int $staggerRoomId) => $this->checkAreaGroupStaggerConflict($staggerRoomId, $bookingDate, $bookingTime)));

            if ($staggeredRooms !== []) {
                Log::info('Booking starts close to another space in the same area', [
                    'room_id' => $validated['room_id'],
                    'room_ids' => $staggeredRooms,
                    'location_id' => $bookingLocationId,
                    'booking_date' => $bookingDate,
                    'booking_time' => $bookingTime,
                ]);
            }

            // a booking being written down after the fact describes what already happened; refusing
            // it for clashing with the live schedule would make history unrecordable
            $recordingThePast = Carbon::parse($bookingDate)->lt(Carbon::today());
            $overlapLetThrough = !empty($slotConflicts);

            if (!empty($slotConflicts) && ! $recordingThePast) {
                // a manager's PIN, proved by a short-lived token, is what lets an overlap through
                $overlapApprovedBy = \App\Http\Controllers\Api\OverridePinController::approverFromToken(
                    $validated['overlap_override_token'] ?? null,
                    $bookingLocationId
                );

                if (! $overlapApprovedBy && count($roomIds) > 1) {
                    return response()->json([
                        'success' => false,
                        'message' => 'These spaces are not free then: ' . implode('; ', $slotConflicts) . '. Nothing was saved.',
                        'requires_override' => \App\Http\Controllers\Api\OverridePinController::locationHasApprover($bookingLocationId),
                        'conflicts' => $slotConflicts,
                    ], 409);
                }

                $enforcing = (string) config('booking_rules.slot_conflict', 'log') === 'enforce';
                // never refuse a booking nobody at this venue can approve
                $approvable = $enforcing && \App\Http\Controllers\Api\OverridePinController::locationHasApprover($bookingLocationId);

                if (! $overlapApprovedBy && $enforcing && ! $approvable && $isStaff) {
                    Log::warning('Overlap allowed through: no manager at this location holds an override PIN', [
                        'location_id' => $bookingLocationId,
                        'room_id' => $validated['room_id'],
                        'booking_date' => $bookingDate,
                        'booking_time' => $bookingTime,
                        'conflicts' => $slotConflicts,
                    ]);
                }

                // a guest booking online has no manager and no PIN: tell them plainly that the time
                // went, and never show them the desk's wording or the override flag
                if (! $overlapApprovedBy && $enforcing && ! $isStaff) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Sorry — that time was taken while you were booking. Please pick another time.',
                    ], 409);
                }

                if (! $overlapApprovedBy && $approvable) {
                    return response()->json([
                        'success' => false,
                        'message' => 'That space is not free then — '.implode(', ', $slotConflicts).'. A manager can approve it with their override PIN.',
                        'requires_override' => true,
                        'conflicts' => $slotConflicts,
                    ], 409);
                }

                if ($overlapApprovedBy) {
                    $overlapOverride = [
                        'overlap_override_by' => $overlapApprovedBy,
                        'overlap_override_at' => now(),
                        'overlap_override_reason' => implode(', ', $slotConflicts),
                    ];

                    ActivityLog::log(
                        'booking_overlap_override',
                        'bookings',
                        'An overlapping booking was saved with a manager override: '.implode(', ', $slotConflicts),
                        \App\Support\StaffActor::id(),
                        $bookingLocationId,
                        'room',
                        (int) $validated['room_id'],
                        [
                            'approved_by_user_id' => $overlapApprovedBy,
                            'booking_date' => $bookingDate,
                            'booking_time' => $bookingTime,
                            'conflicts' => $slotConflicts,
                        ]
                    );
                } else {
                    Log::warning('Booking store into an occupied slot (log-only)', [
                        'room_id' => $validated['room_id'],
                        'package_id' => $validated['package_id'] ?? null,
                        'booking_date' => $bookingDate,
                        'booking_time' => $bookingTime,
                        'conflicts' => $slotConflicts,
                        'staff' => $isStaff,
                    ]);
                }
            }
        }

        if (!empty($validated['package_id']) && isset($bookedPackage) && $bookedPackage) {
            $players = (int) $validated['participants'];
            $label = strtolower($bookedPackage->participant_label ?: 'participant');

            $minRequired = $bookedPackage->effectiveMinParticipants(Carbon::parse($validated['booking_date'])->toDateString());

            if ($players < $minRequired) {
                return response()->json([
                    'success' => false,
                    'message' => "This experience needs at least {$minRequired} {$label}s.",
                ], 422);
            }

            if ($bookedPackage->max_participants !== null && $players > (int) $bookedPackage->max_participants) {
                return response()->json([
                    'success' => false,
                    'message' => "This experience takes at most {$bookedPackage->max_participants} {$label}s.",
                ], 422);
            }
        }

        $checkoutActor = $request->user('sanctum');
        $checkoutMembership = app(MembershipBenefitService::class)->membershipForCheckout(
            $validated['membership_id'] ?? null,
            $checkoutActor,
            isset($validated['customer_id']) ? (int) $validated['customer_id'] : null,
            (int) $validated['location_id'],
            'booking'
        );
        if (! $checkoutMembership) {
            if (app(MembershipBenefitService::class)->refusesDroppedClaim($validated)) {
                return response()->json(['success' => false, 'message' => MembershipBenefitService::DROPPED_CLAIM_MESSAGE], 422);
            }
            unset($validated['membership_id'], $validated['membership_applied']);
        }

        if (!empty($validated['package_id']) && isset($bookedPackage) && $bookedPackage) {
            $expectation = app(CheckoutPricer::class)->forBooking($validated, $bookedPackage, $checkoutMembership);
            $serverExpectedTotal = (float) $expectation['expected_total'];
            $rejection = app(CheckoutTotalGuard::class)->check($expectation, (float) $validated['total_amount'], $checkoutActor, [
                'purchase_type' => 'booking',
                'package_id' => $bookedPackage->id,
                'location_id' => $validated['location_id'],
                'customer_id' => $validated['customer_id'] ?? null,
                'created_by' => $validated['created_by'] ?? null,
                'manual_entry' => $request->boolean('is_manual_entry'),
                'payment_method' => $validated['payment_method'] ?? null,
                'amount_paid' => $validated['amount_paid'] ?? null,
                'client_applied_fees' => $validated['applied_fees'] ?? null,
                'client_applied_discounts' => $validated['applied_discounts'] ?? null,
                'client_membership_applied' => $validated['membership_applied'] ?? null,
            ]);
            if ($rejection) {
                return response()->json(['success' => false, 'code' => 'PRICE_MISMATCH', 'message' => $rejection], 422);
            }

            $trustedFees = app(CheckoutTotalGuard::class)->trustedAppliedFees(
                $validated['applied_fees'] ?? null,
                $expectation['fees'] ?? [],
                $checkoutActor,
                ['fee_name', 'fee_amount', 'fee_application_type', 'fee_label', 'fee_calculation_type', 'fee_support_id'],
                ['purchase_type' => 'booking', 'package_id' => $bookedPackage->id, 'location_id' => $validated['location_id']]
            );

            if ($trustedFees !== ($validated['applied_fees'] ?? null)) {
                $validated['applied_fees'] = $trustedFees;
            }
        }

        do {
            $validated['reference_number'] = 'BK' . now()->format('Ymd') . strtoupper(Str::random(6));
        } while (Booking::where('reference_number', $validated['reference_number'])->exists());

        if (!isset($validated['payment_method'])) {
            $validated['payment_method'] = 'paylater';
        }

        if ($validated['payment_method'] === 'authorize.net') {
            $validated['amount_paid'] = 0;
        }

        $discountItems = [];
        if (!empty($validated['package_id'])) {
            $discountItems[] = ['type' => 'package', 'id' => (int) $validated['package_id']];
        }
        foreach (($validated['additional_attractions'] ?? []) as $attraction) {
            if (!empty($attraction['attraction_id'])) {
                $discountItems[] = ['type' => 'attraction', 'id' => (int) $attraction['attraction_id']];
            }
        }

        try {
            $serverExpectedTotal = $serverExpectedTotal ?? null;
            $booking = DB::transaction(function () use (&$validated, $discountItems, $request, $discounts, $customFieldAnswers, $rules, $isStaff, $addOnLines, $attractionLines, $serverExpectedTotal, $overlapOverride, $overlapLetThrough, $roomIds, $bookingDate, $bookingTime) {
            if ($roomIds !== []) {
                \App\Models\Room::query()->whereIn('id', $roomIds)->orderBy('id')->lockForUpdate()->pluck('id');

                if (! $overlapLetThrough && Carbon::parse($bookingDate)->gte(Carbon::today())) {
                    $lateConflicts = $this->roomConflicts($roomIds, $bookingDate, $bookingTime, $validated['duration'], $validated['duration_unit']);

                    if ($lateConflicts !== []) {
                        throw new \App\Exceptions\SlotTakenException(count($roomIds) > 1
                            ? 'These spaces are not free then: ' . implode('; ', $lateConflicts) . '. Nothing was saved.'
                            : null);
                    }
                }
            }

            $capPackage = null;

            if (!empty($validated['package_id'])) {
                $capPackage = \App\Models\Package::where('id', $validated['package_id'])->lockForUpdate()->first();

                if ($capPackage) {
                    $slotDate = Carbon::parse($validated['booking_date'])->toDateString();
                    $slotTime = substr($validated['booking_time'], 0, 5);
                    $remaining = $capPackage->remainingTicketsForSlot($slotDate, $slotTime);

                    if ($remaining !== null && (int) $validated['participants'] > $remaining) {
                        $label = strtolower($capPackage->participant_label ?: 'ticket');
                        throw new \RuntimeException(
                            $remaining === 0
                                ? 'That time slot just sold out. Please pick another slot.'
                                : "Only {$remaining} {$label}" . ($remaining === 1 ? '' : 's') . ' left for that time slot.'
                        );
                    }
                }
            }

            if ($capPackage) {
                $rules->assertForced($capPackage, $addOnLines, $isStaff, 'booking.store');
            }

            $rules->assertQuantities($addOnLines, $capPackage?->id, $isStaff, 'booking.store');

            if (!$isStaff) {
                $validated['gift_card_id'] = null;
            }

            $giftCardRedeemed = 0.0;
            $appliedGiftCardId = null;
            $serverDiscountApplied = 0.0;

            $hasCode = !empty($validated['promo_id']) || !empty($validated['gift_card_id'])
                || !empty($validated['promo_code']) || !empty($validated['gift_card_code']);

            if ($hasCode) {
                $discountResult = $discounts->applyToCheckout([
                    'promo_id' => $validated['promo_id'] ?? null,
                    'gift_card_id' => $validated['gift_card_id'] ?? null,
                    'promo_code' => $validated['promo_code'] ?? null,
                    'gift_card_code' => $validated['gift_card_code'] ?? null,
                    'location_id' => $validated['location_id'] ?? null,
                    'customer_id' => $validated['customer_id'] ?? null,
                    'subtotal' => (float) ($validated['total_amount'] ?? 0),
                    'items' => $discountItems,
                    'tracking_prefix' => 'srv:booking:' . ($validated['reference_number'] ?? ''),
                ], $request);

                if ($discountResult['discount_amount'] > 0) {
                    $giftCardRedeemed = round((float) ($discountResult['gift_card_discount'] ?? 0), 2);
                    $appliedGiftCardId = $discountResult['gift_card_id'] ?? null;
                    $serverDiscountApplied = round((float) $discountResult['discount_amount'], 2);
                    $validated['total_amount'] = max(0, round(((float) ($validated['total_amount'] ?? 0)) - $discountResult['discount_amount'], 2));
                    $validated['discount_amount'] = round(((float) ($validated['discount_amount'] ?? 0)) + $discountResult['discount_amount'], 2);
                    $validated['applied_discounts'] = array_merge($validated['applied_discounts'] ?? [], $discountResult['applied_discounts']);
                    $validated['promo_id'] = $discountResult['promo_id'] ?? ($validated['promo_id'] ?? null);
                    $validated['gift_card_id'] = $discountResult['gift_card_id'] ?? ($validated['gift_card_id'] ?? null);
                }
            }

            if (in_array($validated['payment_method'], ['in-store', 'card'])) {
                $validated['status'] = 'confirmed';
                $validated['payment_status'] = ($validated['amount_paid'] ?? 0) >= $validated['total_amount'] ? 'paid' : 'partial';
            } else {
                $validated['status'] = 'pending';
                $validated['payment_status'] = 'pending';
            }

            if ($giftCardRedeemed <= 0) {
                $validated['gift_card_id'] = null;
            }

            if (($validated['payment_method'] ?? null) === 'authorize.net'
                && round((float) ($validated['total_amount'] ?? 0), 2) <= 0
                && $giftCardRedeemed > 0
                && $serverExpectedTotal !== null
                && $serverDiscountApplied >= $serverExpectedTotal - (float) config('checkout.total_tolerance', 0.05)) {
                $validated['status'] = 'confirmed';
                $validated['payment_status'] = 'paid';
            }

            if (($validated['payment_method'] ?? null) === 'authorize.net'
                && round((float) ($validated['total_amount'] ?? 0), 2) <= 0
                && $giftCardRedeemed > 0
                && ($validated['status'] ?? null) !== 'confirmed') {
                throw new \RuntimeException('The price of this order has changed. Please refresh the page and try again.');
            }

            if (!empty($validated['applied_discounts'])) {
                $membershipDiscount = collect($validated['applied_discounts'])
                    ->filter(fn($d) => str_starts_with($d['discount_name'] ?? '', 'Member Savings'))
                    ->sum('discount_amount');
                if ($membershipDiscount > 0) {
                    $validated['membership_discount'] = $membershipDiscount;
                }
            }

            if ($capPackage) {
                $validated['package_price_at_booking'] = $capPackage->price;
                $validated['price_per_additional_at_booking'] = $capPackage->price_per_additional;
                $validated['package_pricing_type_at_booking'] = $capPackage->pricing_type;
            }

            // the token is proof of approval, never a stored column
            unset($validated['overlap_override_token']);

            $created = Booking::create($validated + $overlapOverride);

            if ($giftCardRedeemed > 0 && $appliedGiftCardId) {
                $discounts->recordRedemptionForPayable((int) $appliedGiftCardId, $giftCardRedeemed, \App\Models\Payment::TYPE_BOOKING, (int) $created->id);
            }

            foreach ($attractionLines as $line) {
                BookingAttraction::create([
                    'booking_id' => $created->id,
                    'attraction_id' => $line['id'],
                    'quantity' => $line['quantity'],
                    'price_at_booking' => $line['price'] ?? 0,
                ]);
            }

            foreach ($addOnLines as $line) {
                BookingAddOn::create([
                    'booking_id' => $created->id,
                    'add_on_id' => $line['id'],
                    'quantity' => $line['quantity'],
                    'price_at_booking' => $line['price'] ?? 0,
                ]);
            }

            // Inside the transaction on purpose: an unticked required box must undo the
            // booking rather than leave one behind with a missing answer.
            if (!empty($validated['package_id'])) {
                $customFields = app(\App\Services\CustomFieldService::class);
                $customFields->handle(
                    $created,
                    'package',
                    (int) $validated['package_id'],
                    $customFieldAnswers,
                    $customFields->audienceFor($request->user('sanctum')),
                );
            }

            foreach ($roomIds as $slotRoomId) {
                (new PackageTimeSlot([
                    'package_id' => $validated['package_id'] ?? null,
                    'booking_id' => $created->id,
                    'room_id' => $slotRoomId,
                    'customer_id' => $validated['customer_id'] ?? null,
                    'user_id' => $validated['created_by'] ?? null,
                    'booked_date' => $validated['booking_date'],
                    'time_slot_start' => $validated['booking_time'],
                    'duration' => $validated['duration'],
                    'duration_unit' => $validated['duration_unit'],
                    'status' => 'booked',
                    'notes' => $validated['notes'] ?? null,
                ]))->allowOverlap($overlapLetThrough)->save();
            }

            return $created;
            });
        } catch (\App\Exceptions\SlotTakenException $e) {
            return response()->json([
                'success' => false,
                'message' => $isStaff ? $e->getMessage() : 'Sorry — that time was taken while you were booking. Please pick another time.',
            ], 409);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            Log::warning('Booking save lost a race for its space slot', ['error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => $isStaff ? (new \App\Exceptions\SlotTakenException())->getMessage() : 'Sorry — that time was taken while you were booking. Please pick another time.',
            ], 409);
        } catch (\Illuminate\Database\QueryException $e) {
            Log::error('Booking save failed', ['error' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => 'We could not save this right now. Please try again.'], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $this->rememberCheckoutKey($checkoutKey, $booking);

        $blockGuard->recordBookedInside($request, $blockedPeriods, 'booking', (int) $booking->id, [
            'label' => 'Booking',
            'reference' => $booking->reference_number,
            'booking_date' => $bookingDate,
            'booking_time' => $bookingTime,
            'package_id' => $booking->package_id,
            'room_id' => $booking->room_id,
            'guest_name' => $booking->guest_name,
        ]);

        // Create a pending waiver if a template covers this booking's package/attractions,
        // so the confirmation email/SMS can include the {{waiver_link}}. Non-fatal.
        // The signing URL is also surfaced in the create response so the post-checkout
        // "Complete Waiver Now" prompt can link the customer straight to their waiver.
        $bookingWaiver = null;
        try {
            $bookingWaiver = app(\App\Services\WaiverService::class)->ensureForBooking($booking);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Failed to create waiver for booking', [
                'booking_id' => $booking->id,
                'error' => $e->getMessage(),
            ]);
        }

        $booking->load(['customer', 'package', 'location', 'room', 'creator', 'attractions', 'addOns', 'timeSlots:id,booking_id,room_id,status', 'timeSlots.room:id,name']);

        $this->recordMembershipRedemptions($booking, $validated);

        if ($booking->customer_id && $booking->status === 'confirmed' && (float) ($booking->amount_paid ?? 0) > 0) {
            CustomerNotification::create([
                'customer_id' => $booking->customer_id,
                'location_id' => $booking->location_id,
                'type' => 'booking',
                'priority' => 'high',
                'title' => 'Booking Confirmed',
                'message' => "Your booking {$booking->reference_number} has been confirmed for {$booking->booking_date} at {$booking->booking_time}.",
                'status' => 'unread',
                'action_url' => "/bookings/{$booking->id}",
                'action_text' => 'View Booking',
                'metadata' => [
                    'booking_id' => $booking->id,
                    'reference_number' => $booking->reference_number,
                    'booking_date' => $booking->booking_date,
                    'booking_time' => $booking->booking_time,
                ],
            ]);
        }

        $customerName = $booking->customer ? "{$booking->customer->first_name} {$booking->customer->last_name}" : $booking->guest_name;
        if ($booking->status === 'confirmed' && (float) ($booking->amount_paid ?? 0) > 0) {
            $formattedDate = \Carbon\Carbon::parse($booking->booking_date)->format('m-d');
            $formattedTime = \Carbon\Carbon::parse($booking->booking_time)->format('g:i A');
            Notification::create([
                'location_id' => $booking->location_id,
                'type' => 'booking',
                'priority' => 'medium',
                'user_id' => $booking->created_by ?? \App\Support\StaffActor::id(),
                'title' => 'New Booking Received',
                'message' => "{$customerName} — {$formattedDate} at {$formattedTime} • $" . number_format($booking->total_amount, 2) . " ({$booking->reference_number})",
                'status' => 'unread',
                'action_url' => "/bookings/{$booking->id}",
                'action_text' => 'View Booking',
                'metadata' => [
                    'booking_id' => $booking->id,
                    'reference_number' => $booking->reference_number,
                    'customer_id' => $booking->customer_id,
                    'total_amount' => $booking->total_amount,
                    'booking_date' => $booking->booking_date,
                ],
            ]);
        }

        if($booking->created_by){
            $booking->load('creator');
            $customMetadata = $booking->isCustomPackage() ? $customPricer->activityMetadata($booking) : null;

        ActivityLog::log(
            action: 'Booking Created',
            category: 'create',
            description: "Booking {$booking->reference_number} created for {$customerName}",
            userId: $booking->created_by,
            locationId: $booking->location_id,
            entityType: 'booking',
            entityId: $booking->id,
            metadata: array_merge([
                'reference_number' => $booking->reference_number,
                'customer_name' => $customerName,
                'customer_id' => $booking->customer_id,
                'guest_email' => $booking->guest_email,
                'created_by' => $booking->creator ? $booking->creator->name ?? $booking->creator->email : 'System',
                'created_at' => $booking->created_at->toIso8601String(),
                'booking_details' => [
                    'booking_date' => $booking->booking_date,
                    'booking_time' => $booking->booking_time,
                    'duration' => $booking->duration,
                    'duration_unit' => $booking->duration_unit,
                    'participants' => $booking->participants,
                ],
                'package' => $customMetadata['package'] ?? ($booking->package ? [
                    'id' => $booking->package->id,
                    'name' => $booking->package->name,
                ] : null),
                'room' => $booking->room ? [
                    'id' => $booking->room->id,
                    'name' => $booking->room->name,
                ] : null,
                'location' => $booking->location ? [
                    'id' => $booking->location->id,
                    'name' => $booking->location->name,
                ] : null,
                'financial' => [
                    'total_amount' => $booking->total_amount,
                    'amount_paid' => $booking->amount_paid,
                    'discount_amount' => $booking->discount_amount,
                    'payment_method' => $booking->payment_method,
                    'payment_status' => $booking->payment_status,
                ],
                'status' => $booking->status,
                'addons_count' => $booking->addOns->count(),
                'attractions_count' => $booking->attractions->count(),
            ], $customMetadata ? ['custom_package' => $customMetadata['custom_package']] : [], count($booking->room_ids) > 1 ? [
                'rooms' => $booking->timeSlots->sortBy('id')->map(fn ($slot) => ['id' => (int) $slot->room_id, 'name' => $slot->room?->name])->unique('id')->values()->all(),
            ] : [])
          );
        }

        try {
            $contactEmail = null;
            $contactData = [];

            if ($booking->customer_id && $booking->customer) {
                $contactEmail = $booking->customer->email;
                $contactData = [
                    'email' => $booking->customer->email,
                    'first_name' => $booking->customer->first_name,
                    'last_name' => $booking->customer->last_name,
                    'phone' => $booking->customer->phone,
                    'address' => $booking->customer->address,
                    'city' => $booking->customer->city,
                    'state' => $booking->customer->state,
                    'zip' => $booking->customer->zip,
                    'country' => $booking->customer->country,
                    'sms_consent' => $validated['sms_consent'] ?? false,
                ];
            } elseif ($booking->guest_email) {
                $contactEmail = $booking->guest_email;
                $contactData = [
                    'email' => $booking->guest_email,
                    'name' => $booking->guest_name,
                    'phone' => $booking->guest_phone,
                    'address' => $booking->guest_address,
                    'city' => $booking->guest_city,
                    'state' => $booking->guest_state,
                    'zip' => $booking->guest_zip,
                    'country' => $booking->guest_country,
                    'sms_consent' => $validated['sms_consent'] ?? false,
                ];
            }

            if ($contactEmail && $booking->location && $booking->location->company_id) {
                Contact::createOrUpdateFromSource(
                    companyId: $booking->location->company_id,
                    data: $contactData,
                    source: 'booking',
                    tags: ['booking', 'customer'],
                    locationId: $booking->location_id,
                    createdBy: $booking->created_by ?? \App\Support\StaffActor::id()
                );
            }
        } catch (\Exception $e) {
            Log::warning('Failed to create/update contact from booking', [
                'booking_id' => $booking->id,
                'error' => $e->getMessage(),
            ]);
        }


        if (config('google_calendar.auto_sync', true)) {
            try {
                $gcalService = new GoogleCalendarService($booking->location_id);
                if ($gcalService->isConnected()) {
                    $gcalService->createEventFromBooking($booking);
                }
            } catch (\Exception $e) {
                Log::warning('Google Calendar auto-sync failed for new booking', [
                    'booking_id' => $booking->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->recordConversion('booking_completed', $booking, (float) ($booking->total_amount ?? 0));

        // Surface the pending waiver link for the post-checkout "Complete Waiver Now" prompt.
        if ($bookingWaiver && $bookingWaiver->status === \App\Models\Waiver::STATUS_PENDING) {
            $booking->setAttribute('waiver_signing_url', $bookingWaiver->signing_url);
            $booking->setAttribute('waiver_status', $bookingWaiver->status);
        }

        return response()->json([
            'success' => true,
            'message' => 'Booking created successfully',
            'data' => $booking,
            'checkout_token' => \App\Support\CheckoutToken::for('booking', $booking->id),
        ], 201);
    }

    private function recordMembershipRedemptions(Booking $booking, array $validated): void
    {
        if (empty($validated['membership_id'])) {
            return;
        }

        try {
            $membership = Membership::find($validated['membership_id']);
            if (! $membership) {
                return;
            }

            // Use pre-computed applied data if sent by frontend (correct original prices)
            if (! empty($validated['membership_applied'])) {
                app(MembershipBenefitService::class)->recordPurchaseRedemptions(
                    $membership,
                    $booking,
                    $validated['membership_applied'],
                    $booking->location_id,
                    \App\Support\StaffActor::id()
                );
                return;
            }

            $qty       = max(1, (int) ($booking->participants ?? 1));
            $unitPrice = $qty > 0 ? (float) $booking->total_amount / $qty : (float) $booking->total_amount;

            $quote = app(MembershipBenefitService::class)->quote($membership, $booking->location_id, [[
                'type'       => 'package',
                'id'         => $booking->package_id,
                'unit_price' => $unitPrice,
                'quantity'   => $qty,
            ]]);

            if (! empty($quote['applied'])) {
                app(MembershipBenefitService::class)->recordPurchaseRedemptions(
                    $membership,
                    $booking,
                    $quote['applied'],
                    $booking->location_id,
                    \App\Support\StaffActor::id()
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to record membership redemptions for booking', [
                'booking_id' => $booking->id,
                'error'      => $e->getMessage(),
            ]);
        }
    }

    public function exportIndex(Request $request): JsonResponse
    {
        $query = Booking::select([
                'id', 'reference_number', 'customer_id', 'package_id', 'location_id', 'room_id',
                'is_custom_package', 'custom_package_name', 'custom_package_category', 'custom_package_terms',
                'package_price_at_booking', 'price_per_additional_at_booking', 'package_pricing_type_at_booking',
                'created_by', 'guest_name', 'guest_email', 'guest_phone',
                'guest_address', 'guest_city', 'guest_state', 'guest_zip', 'guest_country',
                'booking_date', 'booking_time',
                'participants', 'duration', 'duration_unit', 'total_amount', 'amount_paid',
                'discount_amount', 'applied_fees', 'applied_discounts',
                'payment_method', 'payment_status', 'transaction_id', 'status', 'notes',
                'internal_notes', 'special_requests',
                'guest_of_honor_name', 'guest_of_honor_age', 'guest_of_honor_gender',
                'checked_in_at', 'checked_in_by', 'created_at', 'updated_at'
            ])
            ->with([
                'customer:id,first_name,last_name,email,phone',
                'package:id,name,price,category,display_label' . (\App\Models\Package::supportsEscapeRoomFlag() ? ',is_escape_room' : ''),
                'location:id,name',
                'room:id,name',
                'timeSlots:id,booking_id,room_id,status',
                'timeSlots.room:id,name',
                'creator:id,first_name,last_name,email',
                'checkedInByUser:id,first_name,last_name',
                'attractions:id,name,price',  // BelongsToMany - pivot data loaded automatically
                'addOns:id,name',       // BelongsToMany - pivot data loaded automatically
                'payments:' . \App\Models\Payment::listColumns('id,payable_id,payable_type,status,method,card_last_four,card_type,amount,currency,paid_at,created_at'),
            ]);

        $this->applyAuthScope($query, $request);

        if ($request->has('location_id')) {
            $locationIds = is_array($request->location_id) ? $request->location_id : explode(',', $request->location_id);
            $query->whereIn('location_id', $locationIds);
        }

        if ($request->has('reference_number')) {
            $query->where('reference_number', $request->reference_number);
        }

        if ($request->has('status')) {
            $statuses = is_array($request->status) ? $request->status : explode(',', $request->status);
            $query->whereIn('status', $statuses);
        }

        if ($request->has('customer_id')) {
            $customerIds = is_array($request->customer_id) ? $request->customer_id : explode(',', $request->customer_id);
            $query->whereIn('customer_id', $customerIds);
        }

        if ($request->has('start_date') && $request->has('end_date')) {
            $query->whereBetween('booking_date', [$request->start_date, $request->end_date]);
        }

        if ($request->has('min_amount') && $request->has('max_amount')) {
            $query->whereBetween('total_amount', [$request->min_amount, $request->max_amount]);
        }

        $sortBy = $request->get('sort_by', 'booking_date');
        $sortOrder = strtolower((string) $request->get('sort_order', 'desc'));
        if (!in_array($sortOrder, ['asc', 'desc'])) {
            $sortOrder = 'desc';
        }

        if (in_array($sortBy, ['booking_date', 'booking_time', 'total_amount', 'status', 'created_at', 'reference_number', 'participants', 'amount_paid', 'payment_status', 'payment_method', 'updated_at', 'id'])) {
            $query->orderBy($sortBy, $sortOrder);
        }

        $limit = filter_var($request->get('limit', 10000), FILTER_VALIDATE_INT);
        if ($limit === false || $limit < 1) {
            $limit = 10000;
        }
        $limit = min($limit, 50000);

        $bookings = $query->limit($limit)->get();

        return response()->json([
            'success' => true,
            'data' => [
                'bookings' => $bookings,
                'limited' => $bookings->count() >= $limit,
            ],
        ]);
    }

    private function earlierAttempt(array $validated, ?string $checkoutKey): ?Booking
    {
        if ($checkoutKey) {
            $keyedBookingId = $this->bookingIdForCheckoutKey($checkoutKey);

            return $keyedBookingId ? Booking::with('package:id,name')->find($keyedBookingId) : null;
        }

        if (!empty($validated['customer_id'])) {
            $identity = ['customer_id', $validated['customer_id']];
        } elseif (!empty($validated['guest_email'])) {
            $identity = ['guest_email', $validated['guest_email']];
        } else {
            return null;
        }

        $sameSlot = Booking::where('package_id', $validated['package_id'] ?? null)
            ->where('booking_date', $validated['booking_date'])
            ->where('booking_time', $validated['booking_time'])
            ->where($identity[0], $identity[1])
            ->where('status', 'pending');

        if (!empty($validated['room_id'])) {
            $sameSlot->where('room_id', $validated['room_id']);
        } else {
            $sameSlot->whereNull('room_id');
        }

        return $sameSlot->latest('id')->first();
    }

    private function isSameCheckout(Booking $earlier, array $validated): bool
    {
        return (int) $earlier->package_id === (int) ($validated['package_id'] ?? 0)
            && (int) $earlier->location_id === (int) $validated['location_id']
            && (int) ($earlier->customer_id ?? 0) === (int) ($validated['customer_id'] ?? 0)
            && strcasecmp(trim((string) $earlier->guest_email), trim((string) ($validated['guest_email'] ?? ''))) === 0
            && strcasecmp(trim((string) $earlier->guest_name), trim((string) ($validated['guest_name'] ?? ''))) === 0
            && $this->sameCustomPackageTerms($earlier, $validated);
    }

    private function sameCustomPackageTerms(Booking $earlier, array $validated): bool
    {
        $pricer = app(CustomPackagePricer::class);

        return $pricer->signature($earlier->only(CustomPackagePricer::SIGNATURE_FIELDS)) === $pricer->signature($validated);
    }

    private function customPackageRefusal(string $field, string $message): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'errors' => [$field => [$message]],
        ], 422);
    }

    private function customPricedAddOnLines(array $lines): array
    {
        return array_map(fn (array $line) => [
            'id' => $line['id'],
            'quantity' => $line['quantity'],
            'price' => CustomPackagePricer::money($line['unit_cents']),
        ], $lines);
    }

    private function releaseAbandonedAttempt(Booking $booking, ?int $staffUserId = null, string $outcome = 'was replaced by a new attempt from the same checkout'): void
    {
        try {
            $gcalService = new GoogleCalendarService($booking->location_id);
            if ($gcalService->isConnected() && $booking->google_calendar_event_id) {
                $gcalService->deleteEvent($booking);
            }
        } catch (\Exception $e) {
            Log::warning('Google Calendar cleanup failed while releasing an abandoned checkout attempt', [
                'booking_id' => $booking->id,
                'error' => $e->getMessage(),
            ]);
        }

        $this->reverseGiftCardFor($booking, \App\Models\Payment::TYPE_BOOKING, 'payment_error_cleanup');

        Log::info('Released an abandoned, uncharged checkout attempt so the same checkout can try again', [
            'booking_id' => $booking->id,
            'reference_number' => $booking->reference_number,
        ]);

        $bookingId = $booking->id;
        $referenceNumber = $booking->reference_number;
        $locationId = $booking->location_id;

        $booking->forceDelete();

        ActivityLog::log(
            action: 'Booking Force Deleted (Abandoned Checkout)',
            category: 'delete',
            description: "Unpaid checkout attempt {$referenceNumber} {$outcome}",
            userId: $staffUserId,
            locationId: $locationId,
            entityType: 'booking',
            entityId: $bookingId,
            metadata: [
                'reason' => 'abandoned_checkout_attempt',
                'reference_number' => $referenceNumber,
                'deleted_at' => now()->toIso8601String(),
            ]
        );
    }

    private function releaseUnlessCharging(Booking $attempt, string $outcome, ?int $staffUserId = null, bool $newBookingFollows = false): bool
    {
        try {
            $chargeLock = \Illuminate\Support\Facades\Cache::lock('payable-charge:' . \App\Models\Payment::TYPE_BOOKING . ':' . $attempt->id, 900);
            $locked = $chargeLock->get();
        } catch (\Throwable $e) {
            Log::warning('Charge lock unavailable, so the abandoned checkout attempt is left for the cleanup job', [
                'booking_id' => $attempt->id,
                'new_booking_follows' => $newBookingFollows,
                'error' => $e->getMessage(),
            ]);

            return !$newBookingFollows;
        }

        if (!$locked) {
            return false;
        }

        try {
            $current = Booking::find($attempt->id);

            if (!$current) {
                return true;
            }

            if ($current->status !== 'pending' || $current->payment_method !== 'authorize.net' || $this->bookingWasCharged($current)) {
                return false;
            }

            $this->releaseAbandonedAttempt($current, $staffUserId, $outcome);

            return true;
        } finally {
            try {
                $chargeLock->release();
            } catch (\Throwable $e) {
                Log::warning('Could not release the charge lock after checking an abandoned checkout attempt', [
                    'booking_id' => $attempt->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function attemptInProgressResponse(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'code' => 'ATTEMPT_IN_PROGRESS',
            'message' => 'Your previous attempt is still being processed. Please wait a minute, check your email, and then try again.',
        ], 409);
    }

    private function bookingWentThrough(Booking $booking): bool
    {
        if ((string) $booking->status === 'cancelled') {
            return false;
        }

        return in_array((string) $booking->status, ['confirmed', 'checked-in', 'completed'], true)
            || $this->bookingWasCharged($booking);
    }

    private function isUnchangedRetryOf(Booking $earlier, array $validated, array $addOnLines = [], array $attractionLines = [], array $roomIds = []): bool
    {
        $heldRooms = PackageTimeSlot::where('booking_id', $earlier->id)->pluck('room_id')->filter()->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
        $askedRooms = collect($roomIds)->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();

        if ($heldRooms !== [] && $askedRooms !== [] && $heldRooms !== $askedRooms) {
            return false;
        }

        $sameLines = fn ($stored, array $lines) => $stored
            ->map(fn ($item) => $item->id . 'x' . (int) $item->pivot->quantity)
            ->sort()->values()->all()
            === collect($lines)->map(fn ($line) => $line['id'] . 'x' . (int) $line['quantity'])->sort()->values()->all();
        $sameText = fn ($stored, $submitted) => trim((string) $stored) === trim((string) $submitted);

        return $earlier->status === 'pending'
            && $earlier->created_at !== null
            && $earlier->created_at->gt(now()->subMinutes(30))
            && !$this->bookingWasCharged($earlier)
            && (int) $earlier->package_id === (int) ($validated['package_id'] ?? 0)
            && (int) $earlier->location_id === (int) $validated['location_id']
            && Carbon::parse($earlier->booking_date)->toDateString() === Carbon::parse($validated['booking_date'])->toDateString()
            && Carbon::parse($earlier->booking_time)->format('H:i') === Carbon::parse($validated['booking_time'])->format('H:i')
            && (int) ($earlier->room_id ?? 0) === (int) ($validated['room_id'] ?? 0)
            && (int) ($earlier->customer_id ?? 0) === (int) ($validated['customer_id'] ?? 0)
            && strcasecmp((string) $earlier->guest_email, (string) ($validated['guest_email'] ?? '')) === 0
            && (int) $earlier->participants === (int) $validated['participants']
            && (string) $earlier->payment_method === (string) ($validated['payment_method'] ?? 'paylater')
            && abs((float) $earlier->total_amount - (float) $validated['total_amount']) <= (float) config('checkout.total_tolerance', 0.05)
            && $sameText($earlier->guest_of_honor_name, $validated['guest_of_honor_name'] ?? null)
            && $sameText($earlier->guest_of_honor_age, $validated['guest_of_honor_age'] ?? null)
            && $sameText($earlier->guest_of_honor_gender, $validated['guest_of_honor_gender'] ?? null)
            && $sameText($earlier->notes, $validated['notes'] ?? null)
            && $sameText($earlier->special_requests, $validated['special_requests'] ?? null)
            && $sameLines($earlier->addOns()->get(), $addOnLines)
            && $sameLines($earlier->attractions()->get(), $attractionLines)
            && $this->sameCustomPackageTerms($earlier, $validated);
    }

    private function paidBookingAtThisTime(array $validated): ?Booking
    {
        if (!empty($validated['customer_id'])) {
            $identity = ['customer_id', $validated['customer_id']];
        } elseif (!empty($validated['guest_email'])) {
            $identity = ['guest_email', $validated['guest_email']];
        } else {
            return null;
        }

        return Booking::with('package:id,name')
            ->where('package_id', $validated['package_id'] ?? null)
            ->where('booking_date', $validated['booking_date'])
            ->where('booking_time', $validated['booking_time'])
            ->where($identity[0], $identity[1])
            ->where('status', '!=', 'cancelled')
            ->where(function ($went) {
                $went->whereIn('status', ['confirmed', 'checked-in'])
                    ->orWhereHas('payments', fn ($payments) => $payments->where('status', 'completed'));
            })
            ->latest('id')
            ->first();
    }

    private function bookingWasCharged(Booking $booking): bool
    {
        return \App\Models\Payment::where('payable_type', \App\Models\Payment::TYPE_BOOKING)
            ->where('payable_id', $booking->id)
            ->whereIn('status', ['completed', 'refunded'])
            ->exists();
    }

    private function bookingIdForCheckoutKey(string $checkoutKey): ?int
    {
        try {
            $bookingId = \Illuminate\Support\Facades\Cache::get(self::CHECKOUT_KEY_CACHE_PREFIX . $checkoutKey);

            return $bookingId ? (int) $bookingId : null;
        } catch (\Throwable $e) {
            Log::warning('Checkout key lookup failed', ['error' => $e->getMessage()]);

            return null;
        }
    }

    private function rememberCheckoutKey(?string $checkoutKey, Booking $booking): void
    {
        if (!$checkoutKey) {
            return;
        }

        try {
            \Illuminate\Support\Facades\Cache::put(self::CHECKOUT_KEY_CACHE_PREFIX . $checkoutKey, $booking->id, now()->addDay());
        } catch (\Throwable $e) {
            Log::warning('Could not remember the checkout key for a booking', ['booking_id' => $booking->id, 'error' => $e->getMessage()]);
        }
    }

    public function storeQrCode(Request $request, Booking $booking): JsonResponse
    {
        Log::info('QR Code storage initiated', [
            'booking_id' => $booking->id,
            'reference_number' => $booking->reference_number,
        ]);

        $validated = $request->validate([
            'qr_code' => 'required|string', // Base64 encoded QR code image
            'send_email' => 'nullable|boolean', // Optional flag to control email sending
        ]);

        $sendEmail = !isset($validated['send_email']) || $validated['send_email'] !== false;

        $staffStoring = app(\App\Services\AddOnRuleService::class)->isStaff($request->user('sanctum'));

        if (! $staffStoring && ! \App\Support\CheckoutToken::presented($request, 'booking', $booking->id)) {
            if ($sendEmail
                && $booking->status === 'confirmed'
                && empty($booking->qr_code_path)
                && empty($booking->created_by)
                && $booking->created_at?->gt(now()->subMinutes(30))
                && \Illuminate\Support\Facades\Cache::add('booking-confirmation-without-code:' . $booking->id, true, now()->addDay())) {
                $booking->load(['customer', 'package', 'location.company', 'room', 'creator', 'attractions', 'addOns']);
                $confirmationSent = false;

                if ($booking->customer?->email ?? $booking->guest_email) {
                    try {
                        app(EmailNotificationService::class)->triggerBookingNotification($booking, EmailNotification::TRIGGER_BOOKING_CONFIRMED);
                        $confirmationSent = true;
                    } catch (\Exception $e) {
                        Log::error('Failed to send booking confirmation email', [
                            'booking_id' => $booking->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Confirmation sent',
                    'data' => [
                        'qr_code_path' => null,
                        'qr_code_url' => null,
                        'email_sent' => $confirmationSent,
                        'email_error' => null,
                        'recipient_email' => null,
                    ],
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => 'Only the checkout that made this booking can set its check-in code.',
            ], 403);
        }

        if (! $staffStoring && (! empty($booking->qr_code_path) || ($booking->created_at && $booking->created_at->lt(now()->subDay())))) {
            Log::info('QR code store without a staff login ignored: the booking already has one or is not new', [
                'booking_id' => $booking->id,
                'has_qr_code' => ! empty($booking->qr_code_path),
            ]);

            return response()->json([
                'success' => true,
                'message' => 'QR code already stored',
                'data' => [
                    'qr_code_path' => $booking->qr_code_path,
                    'qr_code_url' => $booking->qr_code_path ? asset('storage/' . $booking->qr_code_path) : null,
                    'email_sent' => false,
                    'email_error' => null,
                    'recipient_email' => null,
                ],
            ]);
        }

        if ($sendEmail && ! $staffStoring && ! in_array($booking->status, ['confirmed', 'checked-in', 'completed'], true)) {
            Log::info('Confirmation email held back: the booking is not confirmed yet', [
                'booking_id' => $booking->id,
                'status' => $booking->status,
            ]);
            $sendEmail = false;
        }

        $qrCodeData = $validated['qr_code'];

        if (strpos($qrCodeData, 'data:image') === 0) {
            $qrCodeData = substr($qrCodeData, strpos($qrCodeData, ',') + 1);
        }

        $qrCodeImage = base64_decode($qrCodeData);

        if (!$qrCodeImage) {
            Log::error('Failed to decode QR code base64 data', [
                'booking_id' => $booking->id,
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Invalid QR code data',
            ], 400);
        }

        $fileName = 'qr_' . $booking->id . '.png';
        $qrCodePath = 'qrcodes/' . $fileName;

        $fullPath = storage_path('app/public/' . $qrCodePath);

        $dir = dirname($fullPath);
        if (!file_exists($dir)) {
            mkdir($dir, 0755, true);
            Log::info('Created QR codes directory', ['path' => $dir]);
        }

        $writeResult = file_put_contents($fullPath, $qrCodeImage);

        if ($writeResult === false) {
            Log::error('Failed to write QR code file', [
                'booking_id' => $booking->id,
                'path' => $fullPath,
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to save QR code file',
            ], 500);
        }

        Log::info('QR code file saved successfully', [
            'booking_id' => $booking->id,
            'path' => $fullPath,
            'size' => $writeResult,
        ]);

        $booking->update(['qr_code_path' => $qrCodePath]);

        $emailSent = false;
        $emailError = null;
        $recipientEmail = null;

        if ($sendEmail) {
            $booking->load(['customer', 'package', 'location.company', 'room', 'creator', 'attractions', 'addOns']);
            $recipientEmail = $booking->customer?->email ?? $booking->guest_email;

            if (!$recipientEmail) {
                Log::warning('No customer email for booking confirmation; notifying staff only', [
                    'booking_id' => $booking->id,
                ]);
                $emailError = 'No recipient email address available';
            }

            // Staff are told about every booking, even one without a customer email; the
            // service leaves the customer out when there is no address to send to.
            try {
                $emailService = app(EmailNotificationService::class);
                $emailService->triggerBookingNotification($booking, EmailNotification::TRIGGER_BOOKING_CONFIRMED);
                $emailSent = (bool) $recipientEmail;

                Log::info('Booking confirmation email sent via EmailNotificationService', [
                    'booking_id' => $booking->id,
                    'recipient' => $recipientEmail,
                ]);
            } catch (\Exception $e) {
                $emailError = $e->getMessage();
                Log::error('Failed to send booking confirmation email', [
                    'booking_id' => $booking->id,
                    'error' => $e->getMessage(),
                ]);
            }
        } else {
            Log::info('Email sending skipped per user request', [
                'booking_id' => $booking->id,
            ]);
        }

        return response()->json([
            'success' => true,
            'message' => 'QR code stored successfully',
            'data' => [
                'qr_code_path' => $qrCodePath,
                'qr_code_url' => asset('storage/' . $qrCodePath),
                'email_sent' => $emailSent,
                'email_error' => $staffStoring ? $emailError : null,
                'recipient_email' => $staffStoring ? $recipientEmail : \App\Services\WaiverProfileService::maskEmail($recipientEmail),
            ],
        ]);
    }

    public function customPackageCategories(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => CustomPackagePricer::CUSTOM_CATEGORIES,
        ]);
    }

    public function show(Request $request, Booking $booking): JsonResponse
    {
        $booking->load(['customer', 'package', 'location', 'room', 'creator', 'giftCard', 'promo', 'attractions', 'addOns', 'payments:' . \App\Models\Payment::listColumns('id,payable_id,payable_type,status,method,card_last_four,card_type,amount,currency,notes,paid_at,created_at'), 'customFieldResponses', 'timeSlots:id,booking_id,room_id,status', 'timeSlots.room:id,name']);

        if (!$this->authorizeRecordScope($booking)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized to view this booking',
            ], 403);
        }

        if ($booking->location && ($denied = $this->guardCompanyAccess($request, $booking->location->company_id))) {
            return $denied;
        }

        $escapeRoom = null;

        try {
            $escapeRoom = app(\App\Services\EscapeRoomSessionService::class)->bookingGameSummary($booking);
        } catch (\Throwable $e) {
            Log::warning('Escape-room summary could not be built for a booking', ['booking_id' => $booking->id, 'error' => $e->getMessage()]);
        }

        return response()->json([
            'success' => true,
            'data' => $escapeRoom ? array_merge($booking->toArray(), ['escape_room' => $escapeRoom]) : $booking,
        ]);
    }

    private function repriceIntent(array $validated, ?array $addOnLines, ?array $attractionLines): array
    {
        $intent = [];

        foreach (['participants', 'package_id', 'booking_date', 'booking_time', 'location_id'] as $key) {
            if (array_key_exists($key, $validated) && $validated[$key] !== null) {
                $intent[$key] = $validated[$key];
            }
        }

        if ($addOnLines !== null) {
            $intent['additional_addons'] = array_map(fn ($line) => [
                'addon_id' => $line['id'],
                'quantity' => $line['quantity'],
            ], $addOnLines);
        }

        if ($attractionLines !== null) {
            $intent['additional_attractions'] = array_map(fn ($line) => [
                'attraction_id' => $line['id'],
                'quantity' => $line['quantity'],
            ], $attractionLines);
        }

        return $intent;
    }

    public function repriceQuote(Request $request, Booking $booking): JsonResponse
    {
        if (! $this->authorizeRecordScope($booking)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized to view this booking',
            ], 403);
        }

        $validated = $request->validate([
            'participants' => 'sometimes|integer|min:1',
            'package_id' => 'sometimes|nullable|exists:packages,id',
            'booking_date' => 'sometimes|date',
            'booking_time' => ['sometimes', 'nullable', 'regex:/^\d{1,2}:\d{2}(:\d{2})?$/'],
            'location_id' => 'sometimes|exists:locations,id',
            'additional_addons' => 'sometimes|nullable|array',
            'additional_addons.*.addon_id' => 'required_with:additional_addons|integer|exists:add_ons,id',
            'additional_addons.*.quantity' => 'required_with:additional_addons|integer|min:1',
            'additional_attractions' => 'sometimes|nullable|array',
            'additional_attractions.*.attraction_id' => 'required_with:additional_attractions|integer|exists:attractions,id',
            'additional_attractions.*.quantity' => 'required_with:additional_attractions|integer|min:1',
        ]);

        if ($booking->isCustomPackage()) {
            return response()->json(['success' => true, 'data' => app(CustomPackagePricer::class)->quote($booking, $validated)]);
        }

        $quote = app(BookingRepricer::class)->quote($booking, $validated);

        if (! $quote) {
            return response()->json([
                'success' => false,
                'message' => 'This booking has no package to price.',
            ], 422);
        }

        return response()->json(['success' => true, 'data' => $quote]);
    }

    public function update(Request $request, Booking $booking): JsonResponse
    {
        if ($denied = $this->denyForeignRecord($booking, 'booking')) {
            return $denied;
        }

        $data = $request->all();
        foreach ($data as $key => $value) {
            if ($value === 'undefined' || $value === 'null') {
                $data[$key] = null;
            }
        }
        $request->merge($data);

        $customPricer = app(CustomPackagePricer::class);
        $customBooking = $booking->isCustomPackage();

        if ($customBooking && ! in_array($request->input('package_id'), [null, ''], true)) {
            return $this->customPackageRefusal('package_id', CustomPackagePricer::SWITCH_TO_PACKAGE_MESSAGE);
        }

        if (! $customBooking && ! in_array($request->input('custom_package'), [null, ''], true)) {
            return $this->customPackageRefusal('custom_package', CustomPackagePricer::NOT_CUSTOM_MESSAGE);
        }

        $validated = $request->validate([
            'customer_id' => 'sometimes|nullable|exists:customers,id',
            'guest_name' => 'sometimes|nullable|string|max:255',
            'guest_email' => 'sometimes|nullable|email|max:255',
            'guest_phone' => 'sometimes|nullable|string|max:20',
            'package_id' => [
                'sometimes',
                'nullable',
                'exists:packages,id',
                function ($attribute, $value, $fail) use ($booking) {
                    if ($value && (int) $value !== (int) $booking->package_id) {
                        $package = \App\Models\Package::find($value);
                        if ($package && !$package->is_active) {
                            $fail('The selected package is currently not available for booking.');
                        }
                    }
                },
            ],
            'location_id' => 'sometimes|exists:locations,id',
            'room_id' => 'sometimes|nullable|exists:rooms,id',
            'room_ids' => 'sometimes|nullable|array|max:20',
            'room_ids.*' => 'integer|distinct|exists:rooms,id',
            'gift_card_id' => 'sometimes|nullable|exists:gift_cards,id',
            'promo_id' => 'sometimes|nullable|exists:promos,id',
            'booking_date' => 'sometimes|date',
            'booking_time' => 'sometimes|date_format:H:i',
            'participants' => 'sometimes|integer|min:1',
            'duration' => 'sometimes|numeric|min:0.01',
            'duration_unit' => ['sometimes', Rule::in(['hours', 'minutes', 'hours and minutes'])],
            'overlap_override_token' => 'nullable|string',
            'total_amount' => 'sometimes|numeric|min:0',
            'amount_paid' => 'sometimes|numeric|min:0',
            'discount_amount' => 'sometimes|nullable|numeric|min:0',
            'applied_fees' => 'sometimes|nullable|array',
            'applied_fees.*.fee_name' => 'required_with:applied_fees|string|max:255',
            'applied_fees.*.fee_amount' => 'required_with:applied_fees|numeric|min:0',
            'applied_fees.*.fee_application_type' => ['required_with:applied_fees', Rule::in(['additive', 'inclusive'])],
            'applied_fees.*.fee_label' => 'sometimes|nullable|string|max:64',
            'applied_fees.*.fee_calculation_type' => ['sometimes', 'nullable', Rule::in(['fixed', 'percentage'])],
            'applied_fees.*.fee_support_id' => 'sometimes|nullable|integer',
            'applied_discounts' => 'sometimes|nullable|array',
            'applied_discounts.*.discount_name' => 'required_with:applied_discounts|string|max:255',
            'applied_discounts.*.discount_amount' => 'required_with:applied_discounts|numeric|min:0',
            'applied_discounts.*.discount_type' => ['required_with:applied_discounts', Rule::in(['fixed', 'percentage'])],
            'applied_discounts.*.original_price' => 'required_with:applied_discounts|numeric|min:0',
            'applied_discounts.*.special_pricing_id' => 'nullable|integer',
            'applied_discounts.*.source' => 'nullable|string|max:50',
            'applied_discounts.*.promo_id' => 'nullable|integer',
            'applied_discounts.*.gift_card_id' => 'nullable|integer',
            'applied_discounts.*.code' => 'nullable|string|max:255',
            'applied_discounts.*.discount_label' => 'nullable|string|max:50',
            'applied_discounts.*.unit_discount_amount' => 'nullable|numeric|min:0',
            'applied_discounts.*.quantity' => 'nullable|integer|min:1',
            'payment_method' => ['sometimes', 'nullable', Rule::in(['card', 'in-store', 'paylater', 'authorize.net'])],
            'payment_status' => ['sometimes', Rule::in(['paid', 'partial', 'pending', 'refunded', 'voided'])],
            'status' => ['sometimes', Rule::in(['pending', 'confirmed', 'checked-in', 'completed', 'cancelled'])],
            'notes' => 'sometimes|nullable|string',
            // internal_notes is a permanent log now, written only through the notes endpoint.
            // Accepting it here would let an ordinary save replace the whole history.
            'send_notification' => 'sometimes|nullable|boolean',
            'special_requests' => 'sometimes|nullable|string',
            'guest_of_honor_name' => 'sometimes|nullable|string|max:255',
            'guest_of_honor_age' => 'sometimes|nullable|integer|min:0|max:150',
            'guest_of_honor_gender' => ['sometimes', 'nullable', Rule::in(['male', 'female', 'other'])],
            'additional_attractions' => 'sometimes|nullable|array',
            'additional_attractions.*.attraction_id' => 'required|exists:attractions,id',
            'additional_attractions.*.quantity' => 'required|integer|min:1',
            'additional_attractions.*.price_at_booking' => 'nullable|numeric|min:0',
            'additional_addons' => 'sometimes|nullable|array',
            'additional_addons.*.addon_id' => 'required|exists:add_ons,id',
            'additional_addons.*.quantity' => 'required|integer|min:1',
            'additional_addons.*.price_at_booking' => 'nullable|numeric|min:0',
            'custom_package' => 'sometimes|nullable|array',
        ]);

        $customPackageInput = $validated['custom_package'] ?? null;
        unset($validated['custom_package']);

        $currentRoomIds = $this->assignedRoomIds($booking);
        $requestedRoomIds = array_key_exists('room_ids', $validated)
            ? array_values(array_unique(array_map('intval', array_filter((array) ($validated['room_ids'] ?? [])))))
            : null;
        unset($validated['room_ids']);

        if ($requestedRoomIds !== null && count($requestedRoomIds) > 1 && ! $booking->isCustomPackage()) {
            return response()->json([
                'success' => false,
                'message' => 'Only a custom package booking can use more than one space.',
                'errors' => ['room_ids' => ['Only a custom package booking can use more than one space.']],
            ], 422);
        }

        if ($requestedRoomIds === null && array_key_exists('room_id', $validated) && count($currentRoomIds) > 1
            && ! empty($validated['room_id']) && (int) $validated['room_id'] !== (int) $currentRoomIds[0]) {
            return response()->json([
                'success' => false,
                'message' => 'This booking uses several spaces. Change its spaces in Edit Booking.',
                'errors' => ['room_id' => ['This booking uses several spaces. Change its spaces in Edit Booking.']],
            ], 422);
        }

        if ($requestedRoomIds === null && array_key_exists('room_id', $validated) && count($currentRoomIds) > 1) {
            $requestedRoomIds = empty($validated['room_id'])
                ? []
                : array_values(array_unique(array_merge([(int) $validated['room_id']], array_slice($currentRoomIds, 1))));
        }

        if ($requestedRoomIds !== null) {
            $validated['room_id'] = $requestedRoomIds[0] ?? null;
        }

        $targetRoomIds = $requestedRoomIds
            ?? (array_key_exists('room_id', $validated) ? (empty($validated['room_id']) ? [] : [(int) $validated['room_id']]) : $currentRoomIds);

        if (array_key_exists('location_id', $validated)
            && (int) $validated['location_id'] !== (int) $booking->location_id) {
            if ($guard = $this->guardLocationAccess($request, $booking->location_id)) {
                return $guard;
            }
            if ($guard = $this->guardLocationAccess($request, (int) $validated['location_id'])) {
                return $guard;
            }
        }

        if (!empty($validated['package_id'])
            && (int) $validated['package_id'] !== (int) $booking->package_id
            && \App\Support\OnlineBookingGate::packageRemoved($validated['package_id'])) {
            return response()->json([
                'success' => false,
                'code' => \App\Support\OnlineBookingGate::REMOVED_PACKAGE_CODE,
                'message' => 'That package was deleted, so this booking cannot be moved onto it. Please choose another package.',
            ], 422);
        }

        // Resolve the reason BEFORE the transaction. Resolving it afterwards meant a staff caller
        // who omitted it got a 422 with the booking already committed and NOTHING logged - worse
        // than logging without a reason. cancel() and updateLocation() already resolve up front.
        $changeReason = $this->resolveChangeReason($request, self::CHANGE_GUEST_VISIBLE);

        if (($validated['status'] ?? null) === 'confirmed'
            && array_key_exists('amount_paid', $validated)
            && in_array($booking->status, ['checked-in', 'completed', 'cancelled'], true)) {
            unset($validated['status']);
        }

        if ($booking->status === 'cancelled' && isset($validated['status']) && $validated['status'] !== 'cancelled'
            && $this->giftCardWasReversedFor(\App\Models\Payment::TYPE_BOOKING, (int) $booking->id)) {
            return response()->json(['success' => false, 'message' => 'This record was cancelled and its gift card refunded. It cannot be reactivated - create a new one so the gift card is redeemed again.'], 422);
        }

        $slotFieldsTouched = array_intersect_key($validated, array_flip(['participants', 'booking_date', 'booking_time', 'package_id'])) !== []
            || (isset($validated['status']) && $booking->status === 'cancelled' && $validated['status'] !== 'cancelled');
        $targetPackageId = array_key_exists('package_id', $validated) ? $validated['package_id'] : $booking->package_id;
        $targetStatus = $validated['status'] ?? $booking->status;

        if ($slotFieldsTouched && $targetPackageId && $targetStatus !== 'cancelled') {
            $capPackage = \App\Models\Package::find($targetPackageId);

            if ($capPackage) {
                $players = (int) ($validated['participants'] ?? $booking->participants);
                $label = strtolower($capPackage->participant_label ?: 'participant');

                $minRequired = $capPackage->effectiveMinParticipants(Carbon::parse($validated['booking_date'] ?? $booking->booking_date)->toDateString());

                if ($players < $minRequired) {
                    return response()->json([
                        'success' => false,
                        'message' => "This experience needs at least {$minRequired} {$label}s.",
                    ], 422);
                }

                if ($capPackage->max_participants !== null && $players > (int) $capPackage->max_participants) {
                    return response()->json([
                        'success' => false,
                        'message' => "This experience takes at most {$capPackage->max_participants} {$label}s.",
                    ], 422);
                }
            }
        }

        $rules = app(\App\Services\AddOnRuleService::class);
        $isStaff = $rules->isStaff($request->user('sanctum'));
        $addOnLines = isset($validated['additional_addons'])
            ? $rules->normalize(is_array($validated['additional_addons']) ? $validated['additional_addons'] : [], 'addon_id', 'price_at_booking')
            : null;
        $attractionLines = isset($validated['additional_attractions'])
            ? $rules->normalize(is_array($validated['additional_attractions']) ? $validated['additional_attractions'] : [], 'attraction_id', 'price_at_booking')
            : null;

        if ($customBooking) {
            if ($discountField = $customPricer->firstDiscountField($validated)) {
                return $this->customPackageRefusal($discountField, CustomPackagePricer::DISCOUNT_MESSAGE);
            }

            if (! empty($validated['additional_attractions'])) {
                return $this->customPackageRefusal('additional_attractions', CustomPackagePricer::ATTRACTIONS_MESSAGE);
            }

            unset($validated['applied_fees'], $validated['applied_discounts'], $validated['discount_amount']);

            $customTermsReplaced = is_array($customPackageInput);
            $customTerms = $customTermsReplaced
                ? $customPricer->normalizeTerms($customPackageInput, $booking->custom_package_category)
                : $customPricer->termsFromBooking($booking);
            $customPricingInputs = $customTermsReplaced
                || (isset($validated['participants']) && (int) $validated['participants'] !== (int) $booking->participants)
                || array_key_exists('additional_addons', $validated);
            $customPlaceInputs = array_intersect_key($validated, array_flip(['room_id', 'location_id'])) !== [] || $requestedRoomIds !== null;
            $customAssessment = null;

            if ($customPricingInputs || $customPlaceInputs) {
                $customAssessment = $customPricer->assess($customTerms, [
                    'location_id' => (int) ($validated['location_id'] ?? $booking->location_id),
                    'room_id' => array_key_exists('room_id', $validated) ? $validated['room_id'] : $booking->room_id,
                    'room_ids' => $targetRoomIds,
                    'kept_room_ids' => $currentRoomIds,
                    'participants' => (int) ($validated['participants'] ?? $booking->participants),
                    'add_on_lines' => $addOnLines,
                    'stored_lines' => $customPricer->storedLines($booking),
                    'client_total' => $customPricingInputs ? ($validated['total_amount'] ?? null) : null,
                    'amount_paid' => $customPricingInputs ? ($validated['amount_paid'] ?? $booking->amount_paid) : null,
                ]);

                if ($customAssessment['refusal']) {
                    return response()->json($customAssessment['refusal']['body'], $customAssessment['refusal']['status']);
                }
            }

            if ($customPricingInputs && $customAssessment !== null) {
                if ($addOnLines !== null) {
                    $addOnLines = $this->customPricedAddOnLines($customAssessment['lines']);
                }

                $validated['total_amount'] = $customAssessment['total_amount'];
                $validated['discount_amount'] = '0.00';
                $validated['applied_discounts'] = null;

                if (($customAssessment['applied_fees'] ?: null) != $booking->applied_fees) {
                    $validated['applied_fees'] = $customAssessment['applied_fees'] ?: null;
                }
            } else {
                $keptTotal = $customPricer->keepStoredTotal($booking, $validated['total_amount'] ?? null, $validated['amount_paid'] ?? null);

                if ($keptTotal['refusal']) {
                    return response()->json($keptTotal['refusal']['body'], $keptTotal['refusal']['status']);
                }

                unset($validated['total_amount']);

                if ($keptTotal['amount_paid'] !== null) {
                    $validated['amount_paid'] = $keptTotal['amount_paid'];
                }
            }

            if ($customTermsReplaced) {
                $customColumns = array_diff_key(
                    $customPricer->columnsFor($customTerms),
                    array_flip(['is_custom_package', 'price_per_additional_at_booking'])
                );

                if ($customColumns['custom_package_terms'] == $booking->custom_package_terms) {
                    unset($customColumns['custom_package_terms']);
                }

                $validated = array_merge($validated, $customColumns);
            }
        }

        // A package decides how long its booking runs, so swapping the package has to carry its
        // length with it — otherwise the booking keeps the old one and sits on the schedule over
        // minutes it does not own, which the clash check below would then measure wrongly.
        // Only on an actual package change: a booking whose stored length already differs is left
        // exactly as it is, so editing a note never silently resizes it.
        $packageChanged = array_key_exists('package_id', $validated)
            && ! empty($validated['package_id'])
            && (int) $validated['package_id'] !== (int) $booking->package_id;

        if ($packageChanged) {
            $packageForDuration = \App\Models\Package::find($validated['package_id']);

            if ($packageForDuration) {
                $packageMinutes = $this->getDurationInMinutes($packageForDuration->duration, $packageForDuration->duration_unit);
                $submittedMinutes = $this->getDurationInMinutes(
                    $validated['duration'] ?? $booking->duration,
                    $validated['duration_unit'] ?? $booking->duration_unit
                );

                if ($packageMinutes > 0 && $submittedMinutes !== $packageMinutes) {
                    Log::warning('Booking duration did not match the new package; corrected to the package duration', [
                        'booking_id' => $booking->id,
                        'package_id' => $validated['package_id'],
                        'was_minutes' => $submittedMinutes,
                        'now_minutes' => $packageMinutes,
                    ]);

                    $validated['duration'] = $packageForDuration->duration;
                    $validated['duration_unit'] = $packageForDuration->duration_unit;
                }
            }
        }

        // Moving a booking is the same act as making one, so it answers to the same rule. Without
        // this the overlap gate was trivially avoidable: save a booking on a free time, then edit
        // it onto the clash, because update() checked nothing at all.
        $targetRoomId = array_key_exists('room_id', $validated) ? $validated['room_id'] : $booking->room_id;
        $targetDate = Carbon::parse($validated['booking_date'] ?? $booking->booking_date)->toDateString();
        $targetTime = substr((string) ($validated['booking_time'] ?? ($booking->booking_time?->format('H:i') ?? $booking->booking_time)), 0, 5);
        $targetDuration = $validated['duration'] ?? $booking->duration;
        $targetDurationUnit = $validated['duration_unit'] ?? $booking->duration_unit;
        $targetLocationId = (int) ($validated['location_id'] ?? $booking->location_id);

        $currentDate = Carbon::parse($booking->booking_date)->toDateString();
        $currentTime = substr((string) ($booking->booking_time?->format('H:i') ?? $booking->booking_time), 0, 5);

        // only when the booking would occupy different minutes, or a different space. Editing a
        // note or a phone number must never be able to fail on a clash.
        $sortedRooms = fn (array $ids) => collect($ids)->map(fn ($id) => (int) $id)->sort()->values()->all();
        $timeMoved = $targetDate !== $currentDate
            || $targetTime !== $currentTime
            || (float) $targetDuration !== (float) $booking->duration
            || (string) $targetDurationUnit !== (string) $booking->duration_unit;
        $slotMoved = (int) $targetRoomId !== (int) $booking->room_id
            || $sortedRooms($targetRoomIds) !== $sortedRooms($currentRoomIds)
            || $timeMoved;

        $leavesTheSpace = fn (?string $status) => in_array((string) $status, ['cancelled', 'completed'], true);
        $reoccupying = $leavesTheSpace($booking->status) && ! $leavesTheSpace($targetStatus);
        $slotStatusChanges = isset($validated['status']) && (string) $validated['status'] !== (string) $booking->status;
        $slotStatusForTarget = match ((string) $targetStatus) {
            'cancelled' => 'cancelled',
            'completed' => 'completed',
            default => 'booked',
        };

        $currentAttractionIds = $booking->attractions()->pluck('attractions.id')->map(fn ($id) => (int) $id)->all();
        $targetAttractionIds = $attractionLines === null ? $currentAttractionIds : array_column($attractionLines, 'id');
        $attractionsAdded = array_diff($targetAttractionIds, $currentAttractionIds) !== [];

        $closureInputsChanged = $slotMoved
            || (int) $targetPackageId !== (int) $booking->package_id
            || $targetLocationId !== (int) $booking->location_id
            || $attractionsAdded
            || $booking->status === 'cancelled';

        $blockGuard = app(\App\Services\AvailabilityBlockGuard::class);
        $blockedPeriods = collect();

        if ($closureInputsChanged && $targetStatus !== 'cancelled' && Carbon::parse($targetDate)->gte(Carbon::today())) {
            $targetEndTime = Carbon::parse($targetTime)
                ->addMinutes($this->getDurationInMinutes($targetDuration, $targetDurationUnit))
                ->format('H:i');

            $blockedPackageId = ! empty($targetPackageId) ? (int) $targetPackageId : null;
            $blockedRoomId = ! empty($targetRoomId) ? (int) $targetRoomId : null;

            $blockedPeriods = $blockGuard->forPackageBooking(
                $targetLocationId,
                $blockedPackageId,
                $blockedRoomId,
                $targetDate,
                $targetTime,
                $targetEndTime,
                $targetAttractionIds
            );

            foreach (array_slice($targetRoomIds, 1) as $extraRoomId) {
                $blockedPeriods = $blockedPeriods
                    ->merge($blockGuard->forPackageBooking($targetLocationId, $blockedPackageId, $extraRoomId, $targetDate, $targetTime, $targetEndTime, $targetAttractionIds))
                    ->unique('id')
                    ->values();
            }

            $packageLocationId = $blockedPackageId
                ? (int) \App\Models\Package::query()->whereKey($blockedPackageId)->value('location_id')
                : null;

            if ($packageLocationId && $packageLocationId !== $targetLocationId) {
                $blockedPeriods = $blockedPeriods
                    ->merge($blockGuard->forPackageBooking($packageLocationId, $blockedPackageId, null, $targetDate, $targetTime, $targetEndTime, $targetAttractionIds))
                    ->unique('id')
                    ->sortBy('id')
                    ->values();
            }

            $closedMessage = $blockGuard->addedAttractionsMessage($blockedPeriods, $blockedPackageId, $blockedRoomId, $targetAttractionIds)
                ?? 'The selected date or time is closed. Please choose another slot.';

            if ($refusal = $blockGuard->refusal($request, $blockedPeriods, $closedMessage, 'This change')) {
                return $refusal;
            }
        }

        $overlapOverride = [];
        $overlapLetThrough = false;

        $placedRoomIds = $targetRoomIds !== [] ? $targetRoomIds : (! empty($targetRoomId) ? [(int) $targetRoomId] : []);
        $roomsToCheck = $timeMoved || $reoccupying
            ? $placedRoomIds
            : array_values(array_diff($placedRoomIds, $currentRoomIds));

        if (($slotMoved || $reoccupying) && $targetRoomId && $targetStatus !== 'cancelled') {
            $ownSlotIds = PackageTimeSlot::where('booking_id', $booking->id)->pluck('id')->map(fn ($id) => (int) $id)->all();
            $ownSlotId = $ownSlotIds[0] ?? null;
            $slotConflicts = $roomsToCheck === [] ? [] : $this->roomConflicts($roomsToCheck, $targetDate, $targetTime, $targetDuration, $targetDurationUnit, $ownSlotIds, count($placedRoomIds) > 1);

            // as on the create path, the area rule is a comfort rule: recorded, never refused
            foreach ($roomsToCheck as $spacingRoomId) {
                if ($this->staggerClashingSlots((int) $spacingRoomId, $targetDate, $targetTime, $ownSlotId)->whereNotIn('id', $ownSlotIds)->isNotEmpty()) {
                    Log::info('Booking moved close to another space in the same area', [
                        'booking_id' => $booking->id,
                        'room_id' => $spacingRoomId,
                        'location_id' => $targetLocationId,
                        'booking_date' => $targetDate,
                        'booking_time' => $targetTime,
                    ]);
                }
            }

            $recordingThePast = Carbon::parse($targetDate)->lt(Carbon::today());
            $overlapLetThrough = ! empty($slotConflicts);

            if (! empty($slotConflicts) && ! $recordingThePast) {
                $overlapApprovedBy = \App\Http\Controllers\Api\OverridePinController::approverFromToken(
                    $validated['overlap_override_token'] ?? null,
                    $targetLocationId
                );

                if (! $overlapApprovedBy && count($targetRoomIds) > 1) {
                    return response()->json([
                        'success' => false,
                        'message' => 'These spaces are not free then: ' . implode('; ', $slotConflicts) . '. Nothing was changed.',
                        'requires_override' => \App\Http\Controllers\Api\OverridePinController::locationHasApprover($targetLocationId),
                        'conflicts' => $slotConflicts,
                    ], 409);
                }

                $enforcing = (string) config('booking_rules.slot_conflict', 'log') === 'enforce';
                $approvable = $enforcing && \App\Http\Controllers\Api\OverridePinController::locationHasApprover($targetLocationId);

                if (! $overlapApprovedBy && $enforcing && ! $approvable && $isStaff) {
                    Log::warning('Overlapping edit allowed through: no manager at this location holds an override PIN', [
                        'booking_id' => $booking->id,
                        'location_id' => $targetLocationId,
                        'conflicts' => $slotConflicts,
                    ]);
                }

                // a customer moving their own booking gets plain words and never the desk's wording
                if (! $overlapApprovedBy && $enforcing && ! $isStaff) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Sorry — that time is no longer free. Please pick another time.',
                    ], 409);
                }

                if (! $overlapApprovedBy && $approvable) {
                    return response()->json([
                        'success' => false,
                        'message' => 'That space is not free then — '.implode(', ', $slotConflicts).'. A manager can approve it with their override PIN.',
                        'requires_override' => true,
                        'conflicts' => $slotConflicts,
                    ], 409);
                }

                if ($overlapApprovedBy) {
                    $overlapOverride = [
                        'overlap_override_by' => $overlapApprovedBy,
                        'overlap_override_at' => now(),
                        'overlap_override_reason' => implode(', ', $slotConflicts),
                    ];

                    ActivityLog::log(
                        'booking_overlap_override',
                        'booking',
                        'A manager approved moving a booking onto an occupied time',
                        $request->user('sanctum')?->getKey(),
                        $targetLocationId,
                        'booking',
                        $booking->id,
                        ['conflicts' => $slotConflicts, 'approved_by' => $overlapApprovedBy]
                    );
                }
            }
        }

        // the token is proof, not a column; merging the outcome into $validated keeps it out of the
        // transaction closure entirely, where a new variable would have to be added to use()
        unset($validated['overlap_override_token']);
        if ($overlapOverride !== []) {
            $validated = array_merge($validated, $overlapOverride);
        }

        $previousLocationId = (int) $booking->location_id;
        $previousBooker = \App\Services\VisitFollowUpService::bookerIdentity($booking);
        $originalValues = $booking->only([
            'status', 'payment_status', 'total_amount', 'amount_paid', 'discount_amount',
            'applied_fees', 'booking_date', 'booking_time', 'participants', 'duration', 'duration_unit',
            'room_id', 'package_id', 'notes', 'internal_notes', 'special_requests',
            'guest_of_honor_name', 'guest_of_honor_age', 'guest_of_honor_gender',
            'custom_package_name', 'custom_package_category', 'custom_package_terms',
            'package_price_at_booking', 'package_pricing_type_at_booking'
        ]);
        $originalAddons = $booking->addOns()->get()->map(fn($a) => [
            'addon_id' => $a->id,
            'name' => $a->name ?? 'N/A',
            'quantity' => $a->pivot->quantity,
            'price' => $a->pivot->price_at_booking,
        ])->toArray();
        $originalAttractions = $booking->attractions()->get()->map(fn($a) => [
            'attraction_id' => $a->id,
            'name' => $a->name ?? 'N/A',
            'quantity' => $a->pivot->quantity,
            'price' => $a->pivot->price_at_booking,
        ])->toArray();

        if (isset($validated['status'])) {
            switch ($validated['status']) {
                case 'checked-in':
                    $validated['checked_in_at'] = now();
                    break;
                case 'completed':
                    $validated['completed_at'] = now();
                    break;
                case 'cancelled':
                    $validated['cancelled_at'] = now();
                    break;
            }
        }

        if (array_key_exists('package_id', $validated)
            && $validated['package_id']
            && (int) $validated['package_id'] !== (int) $booking->package_id) {
            $newPackage = \App\Models\Package::find($validated['package_id']);
            if ($newPackage) {
                $validated['package_price_at_booking'] = $newPackage->price;
                $validated['price_per_additional_at_booking'] = $newPackage->price_per_additional;
                $validated['package_pricing_type_at_booking'] = $newPackage->pricing_type;
            }
        }

        $repricer = app(BookingRepricer::class);
        $repriced = $targetStatus === 'cancelled' || $customBooking ? null : $repricer->reprice($booking, $this->repriceIntent($validated, $addOnLines, $attractionLines));

        if ($repriced) {
            $clientTotal = isset($validated['total_amount']) ? round((float) $validated['total_amount'], 2) : null;
            $pricingTouched = (isset($validated['participants']) && (int) $validated['participants'] !== (int) $booking->participants)
                || (array_key_exists('package_id', $validated) && (int) $validated['package_id'] !== (int) $booking->package_id)
                || (isset($validated['booking_date']) && Carbon::parse($validated['booking_date'])->toDateString() !== Carbon::parse($booking->booking_date)->toDateString())
                || (isset($validated['booking_time']) && \App\Models\SpecialPricing::normalizeTime($validated['booking_time']) !== \App\Models\SpecialPricing::normalizeTime($booking->booking_time))
                || (isset($validated['location_id']) && (int) $validated['location_id'] !== (int) $booking->location_id)
                || $addOnLines !== null
                || $attractionLines !== null;
            $serverPriced = config('checkout.enforce_server_total_on_update') || ($clientTotal === null && $pricingTouched);

            Log::channel(config('checkout.log_channel') ?: config('logging.default'))
                ->info('checkout.booking_update.reprice', [
                    'mode' => config('checkout.enforce_server_total_on_update') ? 'enforce' : 'shadow',
                    'booking_id' => $booking->id,
                    'reference_number' => $booking->reference_number,
                    'client_total' => $clientTotal,
                    'server_total' => $repriced['total_amount'],
                    'delta' => $clientTotal !== null ? round($clientTotal - $repriced['total_amount'], 2) : null,
                    'participants_from' => (int) $booking->participants,
                    'participants_to' => (int) ($validated['participants'] ?? $booking->participants),
                    'redeemed_credit' => $repriced['redeemed_credit'],
                    'additive_fees' => $repriced['additive_fees'],
                    'pricing_touched' => $pricingTouched,
                    'pricing_consistent' => $repriced['pricing_consistent'],
                    'applied' => $serverPriced,
                ]);

            if ($serverPriced) {
                $validated['total_amount'] = $repriced['total_amount'];
                $validated['applied_fees'] = $repriced['applied_fees'];
                $validated['discount_amount'] = $repriced['discount_amount'];
                $validated['membership_discount'] = $repriced['membership_discount'];
                unset($validated['applied_discounts']);
            }

            if ($repriced['applied_discounts'] !== null
                && ! array_key_exists('applied_discounts', $validated)
                && ($serverPriced || ($clientTotal !== null && abs($clientTotal - $repriced['total_amount']) <= 0.01))) {
                $validated['applied_discounts'] = $repriced['applied_discounts'];
                if (! array_key_exists('discount_amount', $validated)) {
                    $validated['discount_amount'] = $repriced['discount_amount'];
                }
            }
        }

        if (in_array($booking->payment_status, ['refunded', 'voided'], true)
            && isset($validated['payment_status'])
            && ! in_array($validated['payment_status'], ['refunded', 'voided'], true)) {
            unset($validated['payment_status']);
        }

        if (! isset($validated['payment_status'])) {
            $validated['payment_status'] = $repricer->derive(
                isset($validated['amount_paid']) ? (float) $validated['amount_paid'] : (float) $booking->amount_paid,
                isset($validated['total_amount']) ? (float) $validated['total_amount'] : (float) $booking->total_amount,
                $booking->payment_status
            );
        }

        $roomBefore = $booking->room_id;
        $raceRoomIds = (($slotMoved || $reoccupying) && $targetStatus !== 'cancelled')
            ? ($targetRoomIds !== [] ? $targetRoomIds : (! empty($targetRoomId) ? [(int) $targetRoomId] : []))
            : [];
        $raceRecheck = $raceRoomIds !== [] && $roomsToCheck !== [] && ! $overlapLetThrough && Carbon::parse($targetDate)->gte(Carbon::today());
        $raceOwnSlotIds = $raceRecheck ? PackageTimeSlot::where('booking_id', $booking->id)->pluck('id')->map(fn ($id) => (int) $id)->all() : [];
        $roomSetChanged = $sortedRooms($targetRoomIds) !== $sortedRooms($currentRoomIds);

        try {
            DB::transaction(function () use (&$validated, $booking, $slotFieldsTouched, $targetPackageId, $targetStatus, $rules, $isStaff, $addOnLines, $attractionLines, $overlapLetThrough, $roomBefore, $slotMoved, $slotStatusChanges, $slotStatusForTarget, $targetRoomIds, $currentRoomIds, $raceRoomIds, $raceRecheck, $raceOwnSlotIds, $roomSetChanged, $roomsToCheck, $targetDate, $targetTime, $targetDuration, $targetDurationUnit) {
                if ($raceRoomIds !== []) {
                    \App\Models\Room::query()->whereIn('id', $raceRoomIds)->orderBy('id')->lockForUpdate()->pluck('id');

                    if ($raceRecheck) {
                        $lateConflicts = $this->roomConflicts($roomsToCheck, $targetDate, $targetTime, $targetDuration, $targetDurationUnit, $raceOwnSlotIds, count($raceRoomIds) > 1);

                        if ($lateConflicts !== []) {
                            throw new \App\Exceptions\SlotTakenException(count($raceRoomIds) > 1
                                ? 'These spaces are not free then: ' . implode('; ', $lateConflicts) . '. Nothing was changed.'
                                : null);
                        }
                    }
                }

                if ($slotFieldsTouched && $targetPackageId && $targetStatus !== 'cancelled') {
                    $capPackage = \App\Models\Package::where('id', $targetPackageId)->lockForUpdate()->first();

                    if ($capPackage) {
                        $players = (int) ($validated['participants'] ?? $booking->participants);
                        $label = strtolower($capPackage->participant_label ?: 'participant');
                        $slotDate = Carbon::parse($validated['booking_date'] ?? $booking->booking_date)->toDateString();
                        $slotTime = substr((string) ($validated['booking_time'] ?? ($booking->booking_time?->format('H:i') ?? $booking->booking_time)), 0, 5);
                        $remaining = $capPackage->remainingTicketsForSlot($slotDate, $slotTime, (int) $booking->id);

                        if ($remaining !== null && $players > $remaining) {
                            throw new \RuntimeException(
                                $remaining === 0
                                    ? 'That time slot is already full.'
                                    : "Only {$remaining} {$label}" . ($remaining === 1 ? '' : 's') . ' fit in that time slot.'
                            );
                        }
                    }
                }

                if ($addOnLines !== null) {
                    $rules->assertQuantities($addOnLines, $targetPackageId ? (int) $targetPackageId : null, $isStaff, 'booking.update');
                }

                $booking->update($validated);

                if ($attractionLines !== null) {
                    BookingAttraction::where('booking_id', $booking->id)->delete();

                    foreach ($attractionLines as $line) {
                        BookingAttraction::create([
                            'booking_id' => $booking->id,
                            'attraction_id' => $line['id'],
                            'quantity' => $line['quantity'],
                            'price_at_booking' => $line['price'] ?? 0,
                        ]);
                    }
                }

                if ($addOnLines !== null) {
                    BookingAddOn::where('booking_id', $booking->id)->delete();

                    foreach ($addOnLines as $line) {
                        BookingAddOn::create([
                            'booking_id' => $booking->id,
                            'add_on_id' => $line['id'],
                            'quantity' => $line['quantity'],
                            'price_at_booking' => $line['price'] ?? 0,
                        ]);
                    }
                }

                if ($attractionLines !== null || $addOnLines !== null) {
                    $booking->touch();
                }

                if (array_key_exists('room_id', $validated) && empty($validated['room_id'])) {
                    PackageTimeSlot::where('booking_id', $booking->id)->delete();
                } elseif ((count($targetRoomIds) > 1 || count($currentRoomIds) > 1) && ($slotMoved || isset($validated['notes']) || ! empty($validated['package_id']))) {
                    $this->syncRoomSlots(
                        $booking,
                        $targetRoomIds,
                        Carbon::parse($validated['booking_date'] ?? $booking->booking_date)->toDateString(),
                        substr((string) ($validated['booking_time'] ?? (Carbon::parse($booking->booking_time)->format('H:i'))), 0, 5),
                        $validated['duration'] ?? $booking->duration,
                        $validated['duration_unit'] ?? $booking->duration_unit,
                        $overlapLetThrough || ! $slotMoved,
                        $slotStatusForTarget,
                        $validated['notes'] ?? null
                    );
                } elseif (isset($validated['room_id']) || isset($validated['booking_date']) || isset($validated['booking_time']) || isset($validated['duration']) || isset($validated['duration_unit']) || ! empty($validated['package_id'])) {
                    $timeSlot = PackageTimeSlot::where('booking_id', $booking->id)->first();

                    if ($timeSlot) {
                        $timeSlot->allowOverlap($overlapLetThrough)->update([
                            'package_id' => $booking->package_id ?: $timeSlot->package_id,
                            'room_id' => $validated['room_id'] ?? $timeSlot->room_id,
                            'booked_date' => $validated['booking_date'] ?? $timeSlot->booked_date,
                            'time_slot_start' => $validated['booking_time'] ?? $timeSlot->time_slot_start,
                            'duration' => $validated['duration'] ?? $timeSlot->duration,
                            'duration_unit' => $validated['duration_unit'] ?? $timeSlot->duration_unit,
                            'notes' => $validated['notes'] ?? $timeSlot->notes,
                        ]);
                    } elseif ($booking->room_id && ($booking->package_id || $booking->isCustomPackage())) {
                        (new PackageTimeSlot())->allowOverlap($overlapLetThrough || ! $slotMoved)->fill([
                            'package_id' => $booking->package_id,
                            'booking_id' => $booking->id,
                            'room_id' => $booking->room_id,
                            'customer_id' => $booking->customer_id,
                            'user_id' => $booking->created_by,
                            'booked_date' => Carbon::parse($booking->booking_date)->toDateString(),
                            'time_slot_start' => Carbon::parse($booking->booking_time)->format('H:i'),
                            'duration' => $booking->duration,
                            'duration_unit' => $booking->duration_unit,
                            'status' => $slotStatusForTarget,
                            'notes' => $validated['notes'] ?? null,
                        ])->save();
                    } elseif (! empty($validated['room_id']) && (int) $validated['room_id'] !== (int) $roomBefore) {
                        throw new \RuntimeException('Choose a package for this booking before giving it a space.');
                    }
                }

                if ($slotStatusChanges) {
                    PackageTimeSlot::where('booking_id', $booking->id)->update(['status' => $slotStatusForTarget]);
                }

                if ($roomSetChanged) {
                    $booking->touch();
                }
            });
        } catch (\App\Exceptions\SlotTakenException $e) {
            return response()->json([
                'success' => false,
                'message' => $isStaff ? $e->getMessage() : 'Sorry — that time is no longer free. Please pick another time.',
            ], 409);
        } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
            Log::warning('Booking change lost a race for its space slot', ['booking_id' => $booking->id, 'error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => $isStaff ? (new \App\Exceptions\SlotTakenException())->getMessage() : 'Sorry — that time is no longer free. Please pick another time.',
            ], 409);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $booking->load(['customer', 'package', 'location', 'room', 'creator', 'attractions', 'addOns', 'timeSlots:id,booking_id,room_id,status', 'timeSlots.room:id,name']);

        $blockGuard->recordBookedInside($request, $blockedPeriods, 'booking', (int) $booking->id, [
            'label' => 'Booking',
            'reference' => $booking->reference_number,
            'booking_date' => $targetDate,
            'booking_time' => $targetTime,
            'package_id' => $booking->package_id,
            'room_id' => $booking->room_id,
            'guest_name' => $booking->guest_name,
            'moved' => true,
        ]);

        if ($request->boolean('send_notification')) {
            $this->sendNotificationEmail($booking, 'updated');
        }

        try {
            $changes = [];
            foreach ($validated as $field => $newValue) {
                if (in_array($field, ['additional_attractions', 'additional_addons', 'send_notification'])) {
                    continue; // Handle separately
                }
                $oldValue = $originalValues[$field] ?? null;
                if ($oldValue !== $newValue) {
                    $changes[$field] = in_array($field, self::REDACTED_CHANGE_FIELDS, true)
                        ? self::redactedChange($oldValue, $newValue)
                        : ['from' => $oldValue, 'to' => $newValue];
                }
            }

            $newAddons = [];
            if (isset($validated['additional_addons'])) {
                $newAddons = $booking->addOns()->get()->map(fn($a) => [
                    'addon_id' => $a->id,
                    'name' => $a->name ?? 'N/A',
                    'quantity' => $a->pivot->quantity,
                    'price' => $a->pivot->price_at_booking,
                ])->toArray();
                if ($originalAddons !== $newAddons) {
                    $changes['addons'] = [
                        'from' => $originalAddons,
                        'to' => $newAddons,
                    ];
                }
            }

            $newAttractions = [];
            if (isset($validated['additional_attractions'])) {
                $newAttractions = $booking->attractions()->get()->map(fn($a) => [
                    'attraction_id' => $a->id,
                    'name' => $a->name ?? 'N/A',
                    'quantity' => $a->pivot->quantity,
                    'price' => $a->pivot->price_at_booking,
                ])->toArray();
                if ($originalAttractions !== $newAttractions) {
                    $changes['attractions'] = [
                        'from' => $originalAttractions,
                        'to' => $newAttractions,
                    ];
                }
            }

            if ($roomSetChanged && (count($currentRoomIds) > 1 || count($targetRoomIds) > 1)) {
                $spaceNames = \App\Models\Room::query()->whereIn('id', array_merge($currentRoomIds, $targetRoomIds))->pluck('name', 'id');
                $namesOf = fn (array $ids) => array_map(fn ($id) => $spaceNames[$id] ?? "Space #{$id}", array_values($ids));
                $changes['rooms'] = ['from' => $namesOf($currentRoomIds), 'to' => $namesOf($targetRoomIds)];
            }

            $customerName = $booking->customer ? "{$booking->customer->first_name} {$booking->customer->last_name}" : $booking->guest_name;
            $changedFieldsList = array_keys($changes);
            $changesSummary = count($changedFieldsList) > 0 ? implode(', ', $changedFieldsList) : 'no fields';

            ActivityLog::log(
                action: 'Booking Edited',
                category: 'update',
                description: "Booking {$booking->reference_number} edited for {$customerName}. Changed: {$changesSummary}",
                userId: auth()->id(),
                locationId: $booking->location_id,
                entityType: 'booking',
                entityId: $booking->id,
                metadata: [
                    'reference_number' => $booking->reference_number,
                    'customer_name' => $customerName,
                    'customer_id' => $booking->customer_id,
                    'updated_by' => auth()->user() ? auth()->user()->name ?? auth()->user()->email : 'System',
                    'updated_at' => now()->toIso8601String(),
                    'changes' => $changes,
                    'updated_fields' => $changedFieldsList,
                    'booking_date' => $booking->booking_date,
                    'booking_time' => $booking->booking_time,
                    'total_amount' => $booking->total_amount,
                    'amount_paid' => $booking->amount_paid,
                    'status' => $booking->status,
                    'payment_status' => $booking->payment_status,
                ],
                reason: $changeReason,
            );
        } catch (\Throwable $e) {
            Log::error('Booking update saved but its change log could not be written', [
                'booking_id' => $booking->id,
                'reference_number' => $booking->reference_number,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            $gcalService = new GoogleCalendarService($booking->location_id);
            if ($gcalService->isConnected()) {
                $gcalService->updateEventFromBooking($booking);
            }
        } catch (\Exception $e) {
            Log::warning('Google Calendar auto-sync failed for booking update', [
                'booking_id' => $booking->id,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            app(\App\Services\EscapeRoomSessionService::class)->followBooking($booking);
        } catch (\Throwable $e) {
            Log::warning('Escape-room waivers could not follow the booking update', [
                'booking_id' => $booking->id,
                'error' => $e->getMessage(),
            ]);
        }

        if ((int) $booking->location_id !== $previousLocationId) {
            try {
                app(\App\Services\VisitFollowUpService::class)->visitMoved(\App\Models\VisitFollowUp::VISIT_BOOKING, (int) $booking->id, (int) $booking->location_id);
            } catch (\Throwable $e) {
                Log::warning('Booking follow-up emails could not follow the location change', ['booking_id' => $booking->id, 'error' => $e->getMessage()]);
            }
        }

        $followUp = $this->followUpAfterStatusChange($booking, $originalValues['status'] ?? null, $request, \App\Services\VisitFollowUpService::bookerIdentity($booking) !== $previousBooker);

        return response()->json(array_filter([
            'success' => true,
            'message' => 'Booking updated successfully',
            'data' => $booking,
            'follow_up' => $followUp,
        ], fn ($value) => $value !== null));
    }

    private function roomConflicts(array $roomIds, string $date, string $time, $duration, $durationUnit, array $ownSlotIds = [], ?bool $named = null): array
    {
        $conflicts = [];
        $named ??= count($roomIds) > 1;
        $names = $named ? \App\Models\Room::query()->whereIn('id', $roomIds)->pluck('name', 'id') : collect();
        $this->forgetSlotLookups();

        foreach ($roomIds as $roomId) {
            $reasons = [];

            if ($this->clashingSlots((int) $roomId, $date, $time, $duration, $durationUnit)->whereNotIn('id', $ownSlotIds)->isNotEmpty()) {
                $reasons[] = 'another booking already occupies this space';
            }

            if ($this->checkBreakTimeConflict((int) $roomId, $date, $time, $duration, $durationUnit)) {
                $reasons[] = 'this time overlaps a scheduled break';
            }

            foreach ($reasons as $reason) {
                $conflicts[] = $named ? ($names[$roomId] ?? 'A space') . ': ' . $reason : $reason;
            }
        }

        return $conflicts;
    }

    private function assignedRoomIds(Booking $booking): array
    {
        $primary = $booking->room_id ? (int) $booking->room_id : null;
        $assigned = PackageTimeSlot::where('booking_id', $booking->id)->orderBy('id')->pluck('room_id')
            ->filter()->map(fn ($id) => (int) $id)->unique()->values()->all();

        if ($assigned === []) {
            return $primary !== null ? [$primary] : [];
        }

        return $primary !== null && in_array($primary, $assigned, true)
            ? array_values(array_unique(array_merge([$primary], $assigned)))
            : $assigned;
    }

    private function syncRoomSlots(Booking $booking, array $roomIds, string $date, string $time, $duration, $durationUnit, bool $allowOverlap, string $status, ?string $notes): void
    {
        $existing = PackageTimeSlot::where('booking_id', $booking->id)->orderBy('id')->get();
        $byRoom = $existing->groupBy(fn (PackageTimeSlot $slot) => (int) $slot->room_id);
        $placement = [
            'package_id' => $booking->package_id,
            'booked_date' => $date,
            'time_slot_start' => $time,
            'duration' => $duration,
            'duration_unit' => $durationUnit,
        ];

        foreach ($existing as $slot) {
            if (! in_array((int) $slot->room_id, $roomIds, true) || ($byRoom[(int) $slot->room_id]->first()->id !== $slot->id)) {
                $slot->delete();
            }
        }

        foreach ($roomIds as $roomId) {
            $slot = $byRoom->get($roomId)?->first();

            if ($slot) {
                $slot->allowOverlap($allowOverlap)->update($placement + ($notes !== null ? ['notes' => $notes] : []));

                continue;
            }

            (new PackageTimeSlot())->allowOverlap($allowOverlap)->fill($placement + [
                'booking_id' => $booking->id,
                'room_id' => $roomId,
                'customer_id' => $booking->customer_id,
                'user_id' => $booking->created_by,
                'status' => $status,
                'notes' => $notes,
            ])->save();
        }
    }

    private function releaseSpaceHeldBy(int $bookingId): void
    {
        PackageTimeSlot::where('booking_id', $bookingId)
            ->where('status', 'booked')
            ->update(['status' => 'cancelled']);
    }

    private function retakeSpaceAfterRestore(Booking $booking, mixed $deletedAt = null): ?string
    {
        if (in_array($booking->status, ['cancelled', 'completed'], true)) {
            return null;
        }

        $released = PackageTimeSlot::with('room')
            ->where('booking_id', $booking->id)
            ->where('status', 'cancelled')
            ->get();

        if ($released->isEmpty()) {
            return null;
        }

        $capacity = app(\App\Services\SlotCapacityGuard::class);
        $ownSlotIds = $released->pluck('id');
        $clashes = [];
        $areaNeighbours = collect();

        foreach ($released as $slot) {
            $date = Carbon::parse($slot->booked_date)->toDateString();

            if (! $capacity->isPast($date)) {
                $start = substr((string) $slot->time_slot_start, 0, 5);
                $this->forgetSlotLookups();
                $sameSpace = $this->takenSince($this->clashingSlots($slot->room_id, $date, $start, $slot->duration, $slot->duration_unit, $slot->id)->pluck('id')->diff($ownSlotIds), $deletedAt);
                $sameArea = $this->takenSince($this->staggerClashingSlots($slot->room_id, $date, $start, $slot->id)->pluck('id')->diff($ownSlotIds)->diff($sameSpace), $deletedAt);

                if ($sameSpace->isNotEmpty()) {
                    $clashes[] = ($slot->room?->name ?? 'This space') . ' is also booked then by ' . $this->referencesHolding($sameSpace)->implode(', ');
                }

                $areaNeighbours = $areaNeighbours->merge($sameArea);
            }

            $slot->update(['status' => 'booked']);
        }

        $this->forgetSlotLookups();

        if ($areaNeighbours->isNotEmpty()) {
            $references = $this->referencesHolding($areaNeighbours->unique()->values());
            $clashes[] = $references->implode(', ') . ($references->count() === 1 ? ' starts' : ' start') . ' too close to it in the same area';
        }

        $clashes = array_values(array_unique($clashes));

        if ($clashes === []) {
            return null;
        }

        return 'Booking restored, but its time was taken while it was deleted: ' . implode('; ', $clashes) . '. Move one of the bookings so they do not clash.';
    }

    private function takenSince($slotIds, mixed $deletedAt)
    {
        $slotIds = collect($slotIds)->values();

        if ($deletedAt === null || $slotIds->isEmpty()) {
            return $slotIds;
        }

        $since = Carbon::parse($deletedAt);

        return PackageTimeSlot::whereIn('id', $slotIds->all())
            ->where(fn ($query) => $query->whereNull('created_at')
                ->orWhere('created_at', '>=', $since)
                ->orWhere('updated_at', '>=', $since))
            ->pluck('id')
            ->values();
    }

    private function referencesHolding($slotIds)
    {
        $references = Booking::withTrashed()
            ->whereIn('id', PackageTimeSlot::whereIn('id', collect($slotIds)->all())->pluck('booking_id'))
            ->orderBy('reference_number')
            ->pluck('reference_number')
            ->filter()
            ->unique()
            ->values();

        return $references->isEmpty() ? collect(['another booking']) : $references;
    }

    private function followUpAfterRestore(Booking $booking): void
    {
        try {
            if ($booking->status !== 'completed' || !request()->user() instanceof User || $this->denyForeignRecord($booking, 'booking') !== null) {
                return;
            }

            app(\App\Services\VisitFollowUpService::class)->visitRestored(\App\Models\VisitFollowUp::VISIT_BOOKING, (int) $booking->id, request()->user());
        } catch (\Throwable $e) {
            Log::warning('Booking follow-up emails could not be restored', ['booking_id' => $booking->id, 'error' => $e->getMessage()]);
        }
    }

    private function followUpAfterStatusChange(Booking $booking, ?string $previousStatus, ?Request $request = null, bool $addressChanged = false): ?array
    {
        try {
            $user = ($request ?? request())->user();

            if (!$user instanceof User || $this->denyForeignRecord($booking, 'booking') !== null) {
                return null;
            }

            $followUps = app(\App\Services\VisitFollowUpService::class);

            if ($booking->status === 'completed' && $previousStatus !== 'completed') {
                return $followUps->bookingCompleted($booking, $user);
            }

            if ($previousStatus === 'completed' && $booking->status !== 'completed') {
                $followUps->visitReopened(\App\Models\VisitFollowUp::VISIT_BOOKING, (int) $booking->id, $user);
            }

            if ($previousStatus === 'completed' && $booking->status === 'completed') {
                return $followUps->bookerChanged($booking, $user, $addressChanged);
            }
        } catch (\Throwable $e) {
            Log::warning('Booking follow-up emails could not be handled', [
                'booking_id' => $booking->id,
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    public function cancel(Request $request, Booking $booking): JsonResponse
    {
        if ($denied = $this->denyStaffElsewhere($booking->location_id, 'booking')) {
            return $denied;
        }

        if (in_array($booking->status, ['completed', 'cancelled'])) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot cancel a ' . $booking->status . ' booking',
            ], 400);
        }

        $changeReason = $this->resolveChangeReason($request, self::CHANGE_GUEST_VISIBLE);

        // Snapshot before mutating - cancelling voids the slot and reverses gift-card value, so
        // the original state has to be captured for the audit trail.
        $previousStatus = $booking->status;
        $previousPaymentStatus = $booking->payment_status;
        $customerName = $booking->customer
            ? trim("{$booking->customer->first_name} {$booking->customer->last_name}")
            : $booking->guest_name;

        $booking->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
        ]);

        PackageTimeSlot::where('booking_id', $booking->id)->update([
            'status' => 'cancelled',
        ]);

        app(MembershipBenefitService::class)->reverseForRedeemable($booking, 'booking_cancelled');
        $this->reverseGiftCardFor($booking, \App\Models\Payment::TYPE_BOOKING, 'booking_cancelled');

        try {
            $gcalService = new GoogleCalendarService($booking->location_id);
            if ($gcalService->isConnected() && $booking->google_calendar_event_id) {
                $gcalService->deleteEvent($booking);
            }
        } catch (\Exception $e) {
            Log::warning('Google Calendar delete failed for cancelled booking', [
                'booking_id' => $booking->id,
                'error' => $e->getMessage(),
            ]);
        }

        try {
            $emailService = app(EmailNotificationService::class);
            $emailService->triggerBookingNotification($booking, EmailNotification::TRIGGER_BOOKING_CANCELLED);
        } catch (\Exception $e) {
            Log::warning('Failed to send booking cancellation email', [
                'booking_id' => $booking->id,
                'error' => $e->getMessage(),
            ]);
        }

        $this->recordConversion(
            'booking_cancelled',
            $booking,
            -1 * (float) ($booking->total_amount ?? 0),
            ['tracking_id' => 'srv:booking:'.$booking->id.':cancelled']
        );

        ActivityLog::log(
            action: 'Booking Cancelled',
            category: 'update',
            description: "Booking {$booking->reference_number} cancelled for {$customerName}",
            userId: $this->resolveAuthUser($request)?->id,
            locationId: $booking->location_id,
            entityType: 'booking',
            entityId: $booking->id,
            metadata: [
                'reference_number' => $booking->reference_number,
                'customer_name' => $customerName,
                'customer_id' => $booking->customer_id,
                'changes' => [
                    'status' => ['from' => $previousStatus, 'to' => 'cancelled'],
                    'cancelled_at' => ['from' => null, 'to' => $booking->cancelled_at?->toIso8601String()],
                ],
                'updated_fields' => ['status', 'cancelled_at'],
                'booking_date' => $booking->booking_date,
                'booking_time' => $booking->booking_time,
                'total_amount' => $booking->total_amount,
                'amount_paid' => $booking->amount_paid,
                'payment_status' => $previousPaymentStatus,
                'time_slots_cancelled' => true,
                'gift_card_reversed' => true,
            ],
            reason: $changeReason
        );

        $booking->loadMissing(self::SPACE_RELATIONS);

        return response()->json([
            'success' => true,
            'message' => 'Booking cancelled successfully',
            'data' => $booking,
        ]);
    }



    public function checkIn(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'reference_number' => 'required|string|exists:bookings,reference_number',
        ]);

        $changeReason = $this->resolveChangeReason($request, self::CHANGE_INTERNAL);

        $authUser = $this->resolveAuthUser($request);
        $booking = Booking::where('reference_number', $validated['reference_number'])->first();

        if (!$this->authorizeRecordScope($booking)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized to check in this booking',
            ], 403);
        }

        if ($booking->status !== 'confirmed') {
            return response()->json([
                'success' => false,
                'message' => 'Only confirmed bookings can be checked in',
                'current_status' => $booking->status,
            ], 400);
        }

        $booking->update([
            'status' => 'checked-in',
            'checked_in_at' => now(),
            'checked_in_by' => $authUser ? $authUser->id : null,
        ]);

        PackageTimeSlot::where('booking_id', $booking->id)->update([
            'status' => 'booked',
        ]);

        $booking->load(['customer', 'package', 'location', 'room', 'creator', 'attractions', 'addOns', ...self::SPACE_RELATIONS]);

        $customerName = $booking->customer
            ? ($booking->customer->first_name . ' ' . $booking->customer->last_name)
            : ($booking->guest_name ?? 'Guest');

        ActivityLog::log(
            action: 'Booking Checked In',
            category: 'check-in',
            description: "Booking {$booking->reference_number} checked in for {$customerName}",
            userId: $authUser ? $authUser->id : null,
            locationId: $booking->location_id,
            entityType: 'booking',
            entityId: $booking->id,
            metadata: [
                'reference_number' => $booking->reference_number,
                'customer_name' => $customerName,
                'checked_in_at' => now()->toIso8601String(),
                'checked_in_by' => $authUser ? ($authUser->name ?? $authUser->email) : 'System',
                'package' => $booking->isCustomPackage()
                    ? app(CustomPackagePricer::class)->activityMetadata($booking)['package']
                    : ($booking->package ? [
                        'id' => $booking->package->id,
                        'name' => $booking->package->name,
                    ] : null),
            ],
                reason: $changeReason
            );

        try {
            $gcalService = new GoogleCalendarService($booking->location_id);
            if ($gcalService->isConnected()) {
                $gcalService->updateEventFromBooking($booking);
            }
        } catch (\Exception $e) {
            Log::warning('Google Calendar sync failed on check-in', ['booking_id' => $booking->id, 'error' => $e->getMessage()]);
        }

        $waiversCheckedIn = app(\App\Services\WaiverCheckInService::class)
            ->checkInForEntity('booking', $booking->id, $authUser);

        return response()->json([
            'success' => true,
            'message' => 'Booking checked in successfully',
            'data' => $booking,
            'waivers_checked_in' => $waiversCheckedIn,
        ]);
    }

    public function complete(Booking $booking): JsonResponse
    {
        if ($denied = $this->denyForeignRecord($booking, 'booking')) {
            return $denied;
        }

        if ($booking->status !== 'checked-in') {
            return response()->json([
                'success' => false,
                'message' => 'Only checked-in bookings can be completed',
            ], 400);
        }

        $changeReason = $this->resolveChangeReason(request(), self::CHANGE_GUEST_VISIBLE);
        $previousStatus = $booking->status;

        $booking->update([
            'status' => 'completed',
            'completed_at' => now(),
        ]);

        PackageTimeSlot::where('booking_id', $booking->id)->update([
            'status' => 'completed',
        ]);

        try {
            $gcalService = new GoogleCalendarService($booking->location_id);
            if ($gcalService->isConnected()) {
                $gcalService->updateEventFromBooking($booking);
            }
        } catch (\Exception $e) {
            Log::warning('Google Calendar sync failed on complete', ['booking_id' => $booking->id, 'error' => $e->getMessage()]);
        }

        ActivityLog::log(
            action: 'Booking Completed',
            category: 'update',
            description: "Booking {$booking->reference_number} marked completed",
            userId: auth()->id(),
            locationId: $booking->location_id,
            entityType: 'booking',
            entityId: $booking->id,
            metadata: [
                'reference_number' => $booking->reference_number,
                'changes' => [
                    'status' => ['from' => $previousStatus, 'to' => 'completed'],
                    'completed_at' => ['from' => null, 'to' => $booking->completed_at?->toIso8601String()],
                ],
                'updated_fields' => ['status', 'completed_at'],
            ],
            reason: $changeReason
        );

        $followUp = $this->followUpAfterStatusChange($booking, $previousStatus);

        $booking->loadMissing(self::SPACE_RELATIONS);

        return response()->json(array_filter([
            'success' => true,
            'message' => 'Booking completed successfully',
            'data' => $booking,
            'follow_up' => $followUp,
        ], fn ($value) => $value !== null));
    }

    private function blockLogDetails(Booking $booking, array $extra = []): array
    {
        return [
            'label' => 'Booking',
            'reference' => $booking->reference_number,
            'booking_date' => $booking->booking_date ? Carbon::parse($booking->booking_date)->toDateString() : null,
            'booking_time' => $booking->booking_time instanceof \DateTimeInterface ? $booking->booking_time->format('H:i') : $booking->booking_time,
            'package_id' => $booking->package_id,
            'room_id' => $booking->room_id,
            'guest_name' => $booking->guest_name,
        ] + $extra;
    }

    public function updateLocation(Request $request, Booking $booking): JsonResponse
    {
        $validated = $request->validate([
            'location_id' => ['required', 'integer', 'exists:locations,id'],
            'room_id' => ['sometimes', 'nullable', 'integer', 'exists:rooms,id'],
            'force' => ['sometimes', 'boolean'],
        ]);

        $changeReason = $this->resolveChangeReason($request, self::CHANGE_GUEST_VISIBLE);

        if (!$this->authorizeRecordScope($booking)) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: this booking is outside your scope',
            ], 403);
        }

        $newLocationId = (int) $validated['location_id'];

        if ($guard = $this->guardLocationAccess($request, $booking->location_id)) {
            return $guard;
        }
        if ($guard = $this->guardLocationAccess($request, $newLocationId)) {
            return $guard;
        }

        if (array_key_exists('room_id', $validated)) {
            $roomId = $validated['room_id'];
            if ($roomId) {
                $room = \App\Models\Room::find($roomId);
                if (!$room || (int) $room->location_id !== $newLocationId) {
                    return response()->json([
                        'success' => false,
                        'message' => 'The selected room does not belong to the destination location.',
                    ], 422);
                }
            }
        } else {
            $roomId = $booking->room_id;
            if ($roomId) {
                $currentRoom = \App\Models\Room::find($roomId);
                if (!$currentRoom || (int) $currentRoom->location_id !== $newLocationId) {
                    $roomId = null;
                }
            }
        }

        if ($booking->room_id && !$roomId) {
            return response()->json([
                'success' => false,
                'message' => 'This booking is assigned a room. Select a room at the destination location so it is not left unassigned.',
            ], 422);
        }

        if ($customMove = app(CustomPackagePricer::class)->moveRefusal($booking, $newLocationId, $roomId)) {
            return $this->customPackageRefusal($customMove[0], $customMove[1]);
        }

        if ($roomId && ! $booking->package_id && ! $booking->isCustomPackage()
            && ! PackageTimeSlot::where('booking_id', $booking->id)->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Choose a package for this booking before giving it a space.',
            ], 422);
        }

        $bookingDate = $booking->booking_date instanceof Carbon
            ? $booking->booking_date->format('Y-m-d')
            : Carbon::parse($booking->booking_date)->format('Y-m-d');
        $startTime = $booking->booking_time instanceof Carbon
            ? $booking->booking_time->format('H:i')
            : substr((string) $booking->booking_time, 0, 5);
        $duration = $booking->duration ?? 2;
        $durationUnit = $booking->duration_unit ?? 'hours';

        $blockGuard = app(\App\Services\AvailabilityBlockGuard::class);
        $blockedPeriods = collect();

        if ($booking->status !== 'cancelled' && Carbon::parse($bookingDate)->gte(Carbon::today())) {
            $endTime = Carbon::parse($startTime)
                ->addMinutes($this->getDurationInMinutes($duration, $durationUnit))
                ->format('H:i');

            $blockedPeriods = $blockGuard->forPackageBooking(
                $newLocationId,
                ! empty($booking->package_id) ? (int) $booking->package_id : null,
                $roomId ? (int) $roomId : null,
                $bookingDate,
                $startTime,
                $endTime
            );

            if ($refusal = $blockGuard->refusal($request, $blockedPeriods, 'The destination location is closed at this booking\'s date and time. Choose another location, or reschedule the booking first.', 'Moving this booking')) {
                return $refusal;
            }
        }

        $conflicts = [];
        if ($roomId) {
            $excludeSlotId = PackageTimeSlot::where('booking_id', $booking->id)->value('id');

            if ($this->checkTimeSlotConflict($roomId, $bookingDate, $startTime, $duration, $durationUnit, $excludeSlotId)) {
                $conflicts[] = ['type' => 'time_slot', 'message' => 'Another booking already occupies this room at the selected date and time.'];
            }
            if ($this->checkAreaGroupStaggerConflict($roomId, $bookingDate, $startTime, $excludeSlotId)) {
                $conflicts[] = ['type' => 'area_stagger', 'message' => 'Another booking in the same area starts too close to this time.'];
            }
            if ($this->checkBreakTimeConflict($roomId, $bookingDate, $startTime, $duration, $durationUnit)) {
                $conflicts[] = ['type' => 'break_time', 'message' => 'This time overlaps a scheduled break for the selected room.'];
            }
        }

        if (!empty($conflicts) && !$request->boolean('force')) {
            return response()->json([
                'success' => false,
                'conflict' => true,
                'conflicts' => $conflicts,
                'message' => 'The destination location has a scheduling conflict for this booking\'s date and time.',
            ], 409);
        }

        $fromLocationId = $booking->location_id;
        $overlapLetThrough = !empty($conflicts);
        try {
            DB::transaction(function () use ($booking, $newLocationId, $roomId, $overlapLetThrough) {
                $booking->location_id = $newLocationId;
                $booking->room_id = $roomId;
                $booking->save();

                $timeSlot = PackageTimeSlot::where('booking_id', $booking->id)->orderBy('id')->first();
                if ($roomId) {
                    if ($timeSlot) {
                        PackageTimeSlot::where('booking_id', $booking->id)->whereKeyNot($timeSlot->id)->delete();
                        $timeSlot->allowOverlap($overlapLetThrough)->update(['room_id' => $roomId]);
                    } else {
                        (new PackageTimeSlot())->allowOverlap($overlapLetThrough)->fill([
                            'package_id' => $booking->package_id,
                            'booking_id' => $booking->id,
                            'room_id' => $roomId,
                            'customer_id' => $booking->customer_id,
                            'user_id' => $booking->created_by,
                            'booked_date' => $booking->booking_date,
                            'time_slot_start' => $booking->booking_time,
                            'duration' => $booking->duration,
                            'duration_unit' => $booking->duration_unit,
                            'status' => 'booked',
                        ])->save();
                    }
                } elseif ($timeSlot) {
                    $timeSlot->delete();
                }
            });
        } catch (QueryException|\App\Exceptions\SlotTakenException $e) {
            Log::warning('Booking location change failed', ['booking_id' => $booking->id, 'error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'conflict' => true,
                'message' => 'The destination room is no longer available for this booking\'s date and time.',
            ], 409);
        }

        try {
            app(\App\Services\VisitFollowUpService::class)->visitMoved(\App\Models\VisitFollowUp::VISIT_BOOKING, (int) $booking->id, $newLocationId);
        } catch (\Throwable $e) {
            Log::warning('Booking follow-up emails could not follow the location change', ['booking_id' => $booking->id, 'error' => $e->getMessage()]);
        }

        ActivityLog::log(
            'booking.location_changed',
            'booking',
            "Changed booking #{$booking->id} location from {$fromLocationId} to {$newLocationId}",
            $this->resolveAuthUser($request)?->id,
            $newLocationId,
            'booking',
            $booking->id,
            [
                'from_location_id' => $fromLocationId,
                'to_location_id' => $newLocationId,
                'room_id' => $roomId,
                'forced' => $request->boolean('force') && !empty($conflicts),
                'conflicts' => $conflicts,
            ],
            $changeReason
        );

        $booking->load(['customer', 'package', 'location', 'room', 'creator', 'attractions', 'addOns', ...self::SPACE_RELATIONS]);

        $blockGuard->recordBookedInside($request, $blockedPeriods, 'booking', (int) $booking->id, [
            'label' => 'Booking',
            'reference' => $booking->reference_number,
            'booking_date' => $bookingDate,
            'booking_time' => $startTime,
            'package_id' => $booking->package_id,
            'room_id' => $booking->room_id,
            'guest_name' => $booking->guest_name,
            'moved_to_location_id' => $newLocationId,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Booking location updated successfully.',
            'data' => $booking,
            'had_conflict' => !empty($conflicts),
        ]);
    }

    public function updateStatus(Request $request, Booking $booking): JsonResponse
    {
        if ($denied = $this->denyForeignRecord($booking, 'booking')) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(['pending', 'confirmed', 'checked-in', 'completed', 'cancelled'])],
        ]);

        $changeReason = $this->resolveChangeReason($request, self::CHANGE_GUEST_VISIBLE);
        $previousStatus = $booking->status;
        $notificationData = null;

        if ($previousStatus === 'cancelled' && $validated['status'] !== 'cancelled'
            && $this->giftCardWasReversedFor(\App\Models\Payment::TYPE_BOOKING, (int) $booking->id)) {
            return response()->json(['success' => false, 'message' => 'This record was cancelled and its gift card refunded. It cannot be reactivated - create a new one so the gift card is redeemed again.'], 422);
        }

        $blockGuard = app(\App\Services\AvailabilityBlockGuard::class);
        $reactivatedInside = collect();

        if ($previousStatus === 'cancelled' && $validated['status'] !== 'cancelled') {
            try {
                app(\App\Services\SlotCapacityGuard::class)->assertBookingFits($booking, 'booking.updateStatus');
            } catch (\RuntimeException $e) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }

            $reactivatedInside = $blockGuard->forExistingBooking($booking);

            if ($refusal = $blockGuard->refusal($request, $reactivatedInside, 'The selected date or time is closed. Please choose another slot.', 'Reactivating this booking')) {
                return $refusal;
            }
        }

        switch ($validated['status']) {
            case 'checked-in':
                $booking->update([
                    'status' => 'checked-in',
                    'checked_in_at' => now(),
                ]);
                PackageTimeSlot::where('booking_id', $booking->id)->update([
                    'status' => 'booked',
                ]);
                $notificationData = [
                    'title' => 'Checked In',
                    'message' => "You have been checked in for booking {$booking->reference_number}. Enjoy your experience!",
                    'priority' => 'medium',
                ];
                break;
            case 'completed':
                $booking->update([
                    'status' => 'completed',
                    'completed_at' => now(),
                ]);
                PackageTimeSlot::where('booking_id', $booking->id)->update([
                    'status' => 'completed',
                ]);
                $notificationData = [
                    'title' => 'Booking Completed',
                    'message' => "Thank you for visiting! Your booking {$booking->reference_number} has been completed.",
                    'priority' => 'low',
                ];
                break;
            case 'cancelled':
                $booking->update([
                    'status' => 'cancelled',
                    'cancelled_at' => now(),
                ]);
                PackageTimeSlot::where('booking_id', $booking->id)->update([
                    'status' => 'cancelled',
                ]);
                app(MembershipBenefitService::class)->reverseForRedeemable($booking, 'booking_cancelled');
                $this->reverseGiftCardFor($booking, \App\Models\Payment::TYPE_BOOKING, 'booking_cancelled');
                $notificationData = [
                    'title' => 'Booking Cancelled',
                    'message' => "Your booking {$booking->reference_number} has been cancelled.",
                    'priority' => 'high',
                ];
                break;
            case 'confirmed':
                $booking->update([
                    'status' => $validated['status'],
                ]);
                $notificationData = [
                    'title' => 'Booking Confirmed',
                    'message' => "Your booking {$booking->reference_number} has been confirmed for {$booking->booking_date} at {$booking->booking_time}.",
                    'priority' => 'high',
                ];
                break;
            default:
                $booking->update([
                    'status' => $validated['status'],
                ]);
                break;
        }

        $blockGuard->recordBookedInside($request, $reactivatedInside, 'booking', (int) $booking->id, $this->blockLogDetails($booking, ['reactivated' => true]));

        if ($booking->customer_id && $notificationData) {
            CustomerNotification::create([
                'customer_id' => $booking->customer_id,
                'location_id' => $booking->location_id,
                'type' => 'booking',
                'priority' => $notificationData['priority'],
                'title' => $notificationData['title'],
                'message' => $notificationData['message'],
                'status' => 'unread',
                'action_url' => "/bookings/{$booking->id}",
                'action_text' => 'View Booking',
                'metadata' => [
                    'booking_id' => $booking->id,
                    'reference_number' => $booking->reference_number,
                    'status' => $validated['status'],
                ],
            ]);
        }

        if ($validated['status'] === 'cancelled') {
            $customerName = $booking->customer ? "{$booking->customer->first_name} {$booking->customer->last_name}" : $booking->guest_name;
            Notification::create([
                'location_id' => $booking->location_id,
                'type' => 'booking',
                'priority' => 'high',
                'user_id' => $booking->created_by ?? auth()->id(),
                'title' => 'Booking Cancelled',
                'message' => "{$customerName} — Booking {$booking->reference_number} cancelled",
                'status' => 'unread',
                'action_url' => "/bookings/{$booking->id}",
                'action_text' => 'View Booking',
                'metadata' => [
                    'booking_id' => $booking->id,
                    'reference_number' => $booking->reference_number,
                    'status' => 'cancelled',
                ],
            ]);
        }

        try {
            $gcalService = new GoogleCalendarService($booking->location_id);
            if ($gcalService->isConnected()) {
                if ($validated['status'] === 'cancelled') {
                    $gcalService->deleteEvent($booking);
                } else {
                    $gcalService->updateEventFromBooking($booking);
                }
            }
        } catch (\Exception $e) {
            Log::warning('Google Calendar sync failed on status update', ['booking_id' => $booking->id, 'error' => $e->getMessage()]);
        }

        $customerName = $booking->customer ? "{$booking->customer->first_name} {$booking->customer->last_name}" : $booking->guest_name;
        ActivityLog::log(
            action: 'Booking Status Changed',
            category: 'update',
            description: "Booking {$booking->reference_number} status changed from '{$previousStatus}' to '{$validated['status']}'",
            userId: auth()->id(),
            locationId: $booking->location_id,
            entityType: 'booking',
            entityId: $booking->id,
            metadata: [
                'reference_number' => $booking->reference_number,
                'customer_name' => $customerName,
                'customer_id' => $booking->customer_id,
                'changed_by' => auth()->user() ? auth()->user()->name ?? auth()->user()->email : 'System',
                'changed_at' => now()->toIso8601String(),
                'status_change' => [
                    'from' => $previousStatus,
                    'to' => $validated['status'],
                ],
                'booking_date' => $booking->booking_date,
                'booking_time' => $booking->booking_time,
                'total_amount' => $booking->total_amount,
                'amount_paid' => $booking->amount_paid,
            ],
            reason: $changeReason,
        );

        $followUp = $this->followUpAfterStatusChange($booking, $previousStatus, $request);

        $booking->loadMissing(self::SPACE_RELATIONS);

        return response()->json(array_filter([
            'success' => true,
            'message' => 'Booking status updated successfully',
            'data' => $booking,
            'follow_up' => $followUp,
        ], fn ($value) => $value !== null));
    }

        public function updatePaymentStatus(Request $request, Booking $booking): JsonResponse
    {
        if ($denied = $this->denyStaffElsewhere($booking->location_id, 'booking')) {
            return $denied;
        }

        $validated = $request->validate([
            'payment_status' => ['required', Rule::in(['paid', 'partial'])],
        ]);

        $changeReason = $this->resolveChangeReason($request, self::CHANGE_GUEST_VISIBLE);

        $previousStatus = $booking->payment_status;

        $booking->update([
            'payment_status' => $validated['payment_status'],
        ]);

        if ($validated['payment_status'] === 'paid' && $previousStatus !== 'paid' && $booking->customer_id) {
            CustomerNotification::create([
                'customer_id' => $booking->customer_id,
                'location_id' => $booking->location_id,
                'type' => 'payment',
                'priority' => 'medium',
                'title' => 'Payment Complete',
                'message' => "Your booking {$booking->reference_number} is now fully paid.",
                'status' => 'unread',
                'action_url' => "/bookings/{$booking->id}",
                'action_text' => 'View Booking',
                'metadata' => [
                    'booking_id' => $booking->id,
                    'reference_number' => $booking->reference_number,
                    'payment_status' => 'paid',
                    'total_amount' => $booking->total_amount,
                ],
            ]);
        }

        $customerName = $booking->customer ? "{$booking->customer->first_name} {$booking->customer->last_name}" : $booking->guest_name;
        ActivityLog::log(
            action: 'Payment Status Changed',
            category: 'update',
            description: "Booking {$booking->reference_number} payment status changed from '{$previousStatus}' to '{$validated['payment_status']}'",
            userId: auth()->id(),
            locationId: $booking->location_id,
            entityType: 'booking',
            entityId: $booking->id,
            metadata: [
                'reference_number' => $booking->reference_number,
                'customer_name' => $customerName,
                'customer_id' => $booking->customer_id,
                'changed_by' => auth()->user() ? auth()->user()->name ?? auth()->user()->email : 'System',
                'changed_at' => now()->toIso8601String(),
                'payment_status_change' => [
                    'from' => $previousStatus,
                    'to' => $validated['payment_status'],
                ],
                'total_amount' => $booking->total_amount,
                'amount_paid' => $booking->amount_paid,
                'booking_date' => $booking->booking_date,
            ],
                reason: $changeReason
            );

        $booking->loadMissing(self::SPACE_RELATIONS);

        return response()->json([
            'success' => true,
            'message' => 'Booking payment status updated successfully',
            'data' => $booking,
        ]);
    }


    public function getByLocationAndDate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'location_id' => 'required|exists:locations,id',
            'date' => 'required|date',
        ]);

        if ($denied = $this->denyStaffElsewhere((int) $validated['location_id'], 'schedule')) {
            return $denied;
        }

        $bookings = Booking::with(['customer', 'package', 'room', ...self::SPACE_RELATIONS])
            ->byLocation($validated['location_id'])
            ->byDate($validated['date'])
            ->orderBy('booking_time')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $bookings,
        ]);
    }

    /**
     * The immutable change history for one booking: who changed what, when, and why.
     * Read-only by construction - activity_logs is append-only.
     */
    public function changeLogs(Request $request, $id): JsonResponse
    {
        $booking = Booking::withTrashed()->find($id);

        if (! $booking) {
            return response()->json(['success' => false, 'message' => 'Booking not found'], 404);
        }

        if (! $this->authorizeRecordScope($booking)) {
            return response()->json(['success' => false, 'message' => 'Forbidden'], 403);
        }

        $logs = ActivityLog::with('user:id,first_name,last_name,email,role')
            ->where('entity_type', 'booking')
            ->where('entity_id', $booking->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(min((int) $request->get('per_page', 50), 200));

        return response()->json([
            'success' => true,
            'data' => [
                'logs' => $logs->getCollection()->map(fn (ActivityLog $log) => [
                    'id' => $log->id,
                    'action' => $log->action,
                    'category' => $log->category,
                    'description' => $log->description,
                    'reason' => $log->reason,
                    'employee_name' => $log->employee_name,
                    'employee_role' => $log->actor_role ?? $log->user?->role,
                    'changed_at' => $log->created_at?->toIso8601String(),
                    'changes' => $log->metadata['changes'] ?? null,
                    'changed_fields' => $log->metadata['updated_fields'] ?? null,
                    'ip_address' => $log->ip_address,
                ])->values(),
                'pagination' => [
                    'current_page' => $logs->currentPage(),
                    'last_page' => $logs->lastPage(),
                    'per_page' => $logs->perPage(),
                    'total' => $logs->total(),
                ],
            ],
        ]);
    }

    /**
     * The reason presets offered to staff, plus whether a reason is currently mandatory, so the
     * UI does not have to hardcode the policy.
     */
    public function changeReasonOptions(): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => [
                'presets' => self::REASON_PRESETS,
                'policy' => $this->reasonPolicy(),
                'required_for_guest_visible' => $this->reasonIsRequired(self::CHANGE_GUEST_VISIBLE),
                'required_for_internal' => $this->reasonIsRequired(self::CHANGE_INTERNAL),
            ],
        ]);
    }

    public function search(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'query' => 'required|string|max:255',
        ]);

        $query = Booking::with([
            'customer',
            'package',
            'room',
            'payments:' . \App\Models\Payment::listColumns('id,payable_id,payable_type,status,method,card_last_four,card_type,amount,currency,paid_at,created_at'),
            ...self::SPACE_RELATIONS,
        ]);

        $this->applyBookingSearch($query, $validated['query']);

        $this->applyAuthScope($query, $request);
        $searcher = $this->resolveAuthUser($request);
        if ($searcher && $searcher->company_id) {
            $query->whereIn('bookings.location_id', \App\Models\Location::where('company_id', $searcher->company_id)->select('id'));
        }

        $bookings = $query
            ->orderBy('booking_date', 'desc')
            ->orderBy('booking_time', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $bookings,
        ]);
    }

    public function bulkDelete(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'required|integer|exists:bookings,id',
        ]);

        $bookings = Booking::whereIn('id', $validated['ids'])->get();

        foreach ($bookings as $booking) {
            if ($this->denyStaffElsewhere($booking->location_id, 'booking')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Some of these bookings belong to another location, so nothing was deleted.',
                ], 403);
            }
        }

        $changeReason = $this->resolveChangeReason($request, self::CHANGE_GUEST_VISIBLE);

        $deletedCount = 0;
        $locationIds = [];

        foreach ($bookings as $booking) {
            $locationIds[] = $booking->location_id;

            try {
                $gcalService = new GoogleCalendarService($booking->location_id);
                if ($gcalService->isConnected() && $booking->google_calendar_event_id) {
                    $gcalService->deleteEvent($booking);
                }
            } catch (\Exception $e) {
                Log::warning('Google Calendar event removal failed on bulk delete', ['booking_id' => $booking->id, 'error' => $e->getMessage()]);
            }

            $this->reverseGiftCardFor($booking, \App\Models\Payment::TYPE_BOOKING, 'booking_deleted');
            $booking->delete();
            $this->releaseSpaceHeldBy((int) $booking->id);
            $deletedCount++;
        }

        ActivityLog::log(
            action: 'Bulk Bookings Deleted',
            category: 'delete',
            description: "{$deletedCount} bookings deleted in bulk operation",
            userId: auth()->id(),
            locationId: $locationIds[0] ?? null,
            entityType: 'booking',
            metadata: ['deleted_count' => $deletedCount, 'ids' => $validated['ids']],
                reason: $changeReason
            );

        return response()->json([
            'success' => true,
            'message' => "{$deletedCount} bookings deleted successfully",
            'data' => ['deleted_count' => $deletedCount],
        ]);
    }

    /**
     * One note as the UI needs it, including whether this caller may correct it and what it used
     * to say before it was last changed.
     *
     * Any employee who can open the booking can correct any note on it — shifts hand over, and the
     * person who spots a mistake is rarely the one who made it. What keeps that safe is the history
     * rather than a lock: every version is kept with the name of whoever changed it.
     */
    private function presentInternalNote(BookingInternalNote $note, ?User $actor): array
    {
        return [
            'id' => $note->id,
            'body' => $note->body,
            'category' => $note->category,
            'category_label' => $note->category
                ? (BookingInternalNote::CATEGORIES[$note->category] ?? $note->category)
                : null,
            'employee_name' => $note->author_name,
            'employee_role' => $note->author_role,
            'created_at' => $note->created_at?->toIso8601String(),
            'edited_at' => $note->edited_at?->toIso8601String(),
            'edited_by_name' => $note->editor_name,
            'can_edit' => $actor instanceof User,
            'revisions' => $note->relationLoaded('revisions')
                ? $note->revisions->map(fn (BookingInternalNoteRevision $revision) => [
                    'id' => $revision->id,
                    'body' => $revision->body,
                    'category' => $revision->category,
                    'category_label' => $revision->category
                        ? (BookingInternalNote::CATEGORIES[$revision->category] ?? $revision->category)
                        : null,
                    'edited_by_name' => $revision->editor_name,
                    'created_at' => $revision->created_at?->toIso8601String(),
                ])->values()
                : [],
        ];
    }

    /** The booking whose log is being read or written, once the caller is allowed to see it. */
    private function bookingForNotes(string $id): Booking|JsonResponse
    {
        $booking = Booking::withTrashed()->find($id);

        if (! $booking) {
            return response()->json(['success' => false, 'message' => 'Booking not found'], 404);
        }

        if (! $this->authorizeRecordScope($booking)) {
            return response()->json(['success' => false, 'message' => 'Forbidden'], 403);
        }

        return $booking;
    }

    /**
     * A booking's internal log, newest first, with the history of anything that was corrected.
     */
    public function internalNotes(Request $request, string $id): JsonResponse
    {
        $booking = $this->bookingForNotes($id);

        if ($booking instanceof JsonResponse) {
            return $booking;
        }

        $actor = $request->user();
        $actor = $actor instanceof User ? $actor : null;

        return response()->json([
            'success' => true,
            'data' => [
                'notes' => $booking->internalNotes()->with('revisions')->get()
                    ->map(fn (BookingInternalNote $note) => $this->presentInternalNote($note, $actor))
                    ->values(),
                'categories' => BookingInternalNote::CATEGORIES,
            ],
        ]);
    }

    /**
     * Add a note. New information goes in as its own entry rather than on the end of an old one,
     * so the log reads in the order things actually happened.
     */
    public function storeInternalNote(Request $request, string $id): JsonResponse
    {
        $booking = $this->bookingForNotes($id);

        if ($booking instanceof JsonResponse) {
            return $booking;
        }

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
            'category' => ['nullable', Rule::in(array_keys(BookingInternalNote::CATEGORIES))],
        ], [
            'body.required' => 'Write the note before saving it.',
        ]);

        $body = trim($validated['body']);

        if ($body === '') {
            return response()->json([
                'success' => false,
                'message' => 'Write the note before saving it.',
                'errors' => ['body' => ['Write the note before saving it.']],
            ], 422);
        }

        // the route is staff-gated, but a Customer token also satisfies auth:sanctum elsewhere in
        // this app, so never take an id on trust for a users foreign key
        $author = $request->user();
        $authorId = $author instanceof User ? $author->getKey() : null;

        $note = BookingInternalNote::create([
            'booking_id' => $booking->id,
            'user_id' => $authorId,
            'category' => $validated['category'] ?? null,
            'body' => $body,
        ]);

        ActivityLog::log(
            action: 'Booking Internal Note Added',
            category: 'update',
            description: "Internal note added to booking {$booking->reference_number}",
            userId: $authorId,
            locationId: $booking->location_id,
            entityType: 'booking',
            entityId: $booking->id,
            metadata: [
                'reference_number' => $booking->reference_number,
                'note_id' => $note->id,
                'note_category' => $note->category,
            ]
        );

        $note->setRelation('revisions', collect());

        return response()->json([
            'success' => true,
            'message' => 'Note added.',
            'data' => $this->presentInternalNote($note, $author instanceof User ? $author : null) + [
                // so a caller holding a stale booking can refresh the badge and the list text
                'internal_notes' => $booking->fresh()?->internal_notes,
            ],
        ], 201);
    }

    /**
     * Correct a note. Any employee who can open the booking may do it: the version being replaced
     * is kept with their name on it, so the log still shows what was there before and who changed
     * it. Access to the booking itself is still checked above.
     */
    public function updateInternalNote(Request $request, string $id, string $noteId): JsonResponse
    {
        $booking = $this->bookingForNotes($id);

        if ($booking instanceof JsonResponse) {
            return $booking;
        }

        $note = BookingInternalNote::where('booking_id', $booking->id)->find($noteId);

        if (! $note) {
            return response()->json(['success' => false, 'message' => 'Note not found'], 404);
        }

        $actor = $request->user();
        $actor = $actor instanceof User ? $actor : null;

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
            'category' => ['nullable', Rule::in(array_keys(BookingInternalNote::CATEGORIES))],
        ], [
            'body.required' => 'A note cannot be emptied. Write what it should say.',
        ]);

        $body = trim($validated['body']);

        if ($body === '') {
            return response()->json([
                'success' => false,
                'message' => 'A note cannot be emptied. Write what it should say.',
                'errors' => ['body' => ['A note cannot be emptied. Write what it should say.']],
            ], 422);
        }

        $previous = $note->body;

        // read by the model's updating hook, so the kept version names the right person
        $note->edited_by = $actor?->getKey();
        $note->body = $body;
        $note->category = $validated['category'] ?? null;

        if (! $note->isDirty(['body', 'category'])) {
            return response()->json([
                'success' => true,
                'message' => 'Nothing changed.',
                'data' => $this->presentInternalNote($note->load('revisions'), $actor),
            ]);
        }

        $note->save();

        ActivityLog::log(
            action: 'Booking Internal Note Edited',
            category: 'update',
            description: "Internal note corrected on booking {$booking->reference_number}",
            userId: $actor?->getKey(),
            locationId: $booking->location_id,
            entityType: 'booking',
            entityId: $booking->id,
            metadata: [
                'reference_number' => $booking->reference_number,
                'note_id' => $note->id,
                'note_category' => $note->category,
                // the words themselves stay out of activity_logs, which can never be redacted
                'previous_length' => mb_strlen((string) $previous),
                'new_length' => mb_strlen($body),
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Note updated. The previous version is kept.',
            'data' => $this->presentInternalNote($note->load('revisions'), $actor) + [
                'internal_notes' => $booking->fresh()?->internal_notes,
            ],
        ]);
    }

    /**
     * The old "replace all the internal notes with this text" endpoint.
     *
     * Kept so a browser tab left open across the change gets a sentence it can act on instead of
     * a 405. It refuses rather than writing what it was sent: that payload is the whole previous
     * text plus an edit, and storing it would put a duplicate of the entire history into the log.
     */
    public function updateInternalNotes(Request $request, string $id): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'Internal notes are a log now. Please refresh the page, then add a note or edit the one you meant.',
        ], 409);
    }

    private function sendNotificationEmail(Booking $booking, string $action = 'updated'): void
    {
        try {
            $triggerType = match ($action) {
                'updated' => EmailNotification::TRIGGER_BOOKING_UPDATED,
                'cancelled' => EmailNotification::TRIGGER_BOOKING_CANCELLED,
                default => EmailNotification::TRIGGER_BOOKING_UPDATED,
            };

            $emailService = app(EmailNotificationService::class);
            $emailService->triggerBookingNotification($booking, $triggerType);

            Log::info('Booking notification email sent via service', [
                'booking_id' => $booking->id,
                'action' => $action,
            ]);
        } catch (\Exception $e) {
            Log::error('Failed to send booking notification email', [
                'booking_id' => $booking->id,
                'action' => $action,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function destroy($id): JsonResponse
    {
        Log::info('Booking delete request received', ['id' => $id, 'ip' => request()->ip()]);

        // Deleting a booking is the least reversible change staff can make, so it records why.
        try {
            $booking = Booking::find($id);

            if (!$booking) {
                Log::warning('Booking delete failed: not found', ['id' => $id]);
                return response()->json([
                    'success' => false,
                    'message' => 'Booking not found',
                ], 404);
            }

            if (!app(\App\Services\AddOnRuleService::class)->isStaff(request()->user('sanctum'))
                && ($booking->status !== 'pending'
                    || $this->bookingWasCharged($booking)
                    || !\App\Support\CheckoutToken::presented(request(), 'booking', $booking->id))) {
                Log::warning('Public booking delete refused: only an unpaid pending booking can be rolled back', [
                    'id' => $booking->id,
                    'status' => $booking->status,
                    'ip' => request()->ip(),
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Only an unpaid pending booking can be removed this way.',
                ], 403);
            }

            $rollingBackOwnCheckout = $booking->status === 'pending'
                && ! $this->bookingWasCharged($booking)
                && \App\Support\CheckoutToken::presented(request(), 'booking', $booking->id);
            if (! $rollingBackOwnCheckout && ($denied = $this->denyStaffElsewhere($booking->location_id, 'booking'))) {
                return $denied;
            }

            // The unauthenticated checkout-rollback route also reaches this method;
            // reasonIsRequired() skips the requirement when there is no authenticated employee,
            // so rollback still works.
            $changeReason = $this->resolveChangeReason(request(), self::CHANGE_GUEST_VISIBLE);

            $deletedBy = null;
            $user = null;
            try {
                $authUser = \App\Support\StaffActor::current();
                if ($authUser instanceof User) {
                    $deletedBy = $authUser->id;
                    $user = $authUser;
                }
            } catch (\Exception $e) {
                Log::info('Auth resolution skipped on booking delete', ['error' => $e->getMessage()]);
            }

            try {
                $gcalService = new GoogleCalendarService($booking->location_id);
                if ($gcalService->isConnected() && $booking->google_calendar_event_id) {
                    $gcalService->deleteEvent($booking);
                }
            } catch (\Exception $e) {
                Log::warning('Google Calendar event removal failed on delete', ['booking_id' => $booking->id, 'error' => $e->getMessage()]);
            }

            $refNumber = $booking->reference_number;
            $locationId = $booking->location_id;
            $bookingId = $booking->id;

            $this->reverseGiftCardFor($booking, \App\Models\Payment::TYPE_BOOKING, 'booking_deleted');

            $deleted = $booking->delete();

            $verify = Booking::withTrashed()->find($bookingId);
            Log::info('Booking delete verification', [
                'id' => $bookingId,
                'delete_returned' => $deleted,
                'deleted_at' => $verify?->deleted_at,
                'trashed' => $verify?->trashed(),
            ]);

            if (!$deleted || !$verify?->trashed()) {
                Log::warning('Booking soft delete did not persist, forcing via query', ['id' => $bookingId]);
                Booking::where('id', $bookingId)->update(['deleted_at' => now()]);
            }

            $this->releaseSpaceHeldBy($bookingId);

            $deletedByName = $user ? "{$user->first_name} {$user->last_name}" : 'system/public';
            ActivityLog::log(
                action: 'Booking Deleted',
                category: 'delete',
                description: "Booking {$refNumber} deleted by {$deletedByName}",
                userId: $deletedBy,
                locationId: $locationId,
                entityType: 'booking',
                entityId: $bookingId,
                metadata: ['reference_number' => $refNumber],
                reason: $changeReason
            );

            Log::info('Booking deleted successfully', ['id' => $bookingId, 'reference_number' => $refNumber]);

            return response()->json([
                'success' => true,
                'message' => 'Booking deleted successfully',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Booking delete failed with exception', [
                'id' => $id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json([
                'success' => false,
                'message' => \App\Support\StaffActor::current() ? 'Failed to delete booking: ' . $e->getMessage() : 'This booking could not be removed right now.',
            ], 500);
        }
    }

    public function summary(Booking $booking)
    {
        if ($denied = $this->denyForeignRecord($booking, 'booking')) {
            return $denied;
        }

        $booking->load(['customer', 'package', 'location', 'room', 'attractions', 'addOns', 'payments']);

        $pdf = Pdf::loadView('exports.booking-summary', [
            'booking' => $booking,
            'customer' => $booking->customer,
            'location' => $booking->location,
            'companyName' => config('app.name', 'ZapZone'),
        ]);

        $filename = 'booking-summary-' . $booking->reference_number . '.pdf';

        return $pdf->download($filename);
    }

    public function summaryView(Booking $booking)
    {
        if ($denied = $this->denyForeignRecord($booking, 'booking')) {
            return $denied;
        }

        $booking->load(['customer', 'package', 'location', 'room', 'attractions', 'addOns', 'payments']);

        $pdf = Pdf::loadView('exports.booking-summary', [
            'booking' => $booking,
            'customer' => $booking->customer,
            'location' => $booking->location,
            'companyName' => config('app.name', 'ZapZone'),
        ]);

        return $pdf->stream('booking-summary-' . $booking->reference_number . '.pdf');
    }

    public function summariesExport(Request $request)
    {
        $query = Booking::with(['customer', 'package', 'location', 'room', 'attractions', 'addOns', 'payments', ...self::SPACE_RELATIONS]);

        $dateRange = null;
        $location = null;

        if ($request->has('booking_ids')) {
            $ids = is_array($request->booking_ids)
                ? $request->booking_ids
                : explode(',', $request->booking_ids);
            $query->whereIn('id', $ids);
        }

        if ($request->has('date')) {
            $date = $request->date;
            $query->whereDate('booking_date', $date);
            $dateRange = ['start' => $date, 'end' => $date];
        }

        if ($request->has('start_date') && $request->has('end_date')) {
            $query->whereBetween('booking_date', [$request->start_date, $request->end_date]);
            $dateRange = ['start' => $request->start_date, 'end' => $request->end_date];
        }

        if ($request->has('week')) {
            $weekParam = $request->week;

            if ($weekParam === 'current') {
                $startOfWeek = now()->startOfWeek();
                $endOfWeek = now()->endOfWeek();
            } elseif ($weekParam === 'next') {
                $startOfWeek = now()->addWeek()->startOfWeek();
                $endOfWeek = now()->addWeek()->endOfWeek();
            } else {
                $date = \Carbon\Carbon::parse($weekParam);
                $startOfWeek = $date->startOfWeek();
                $endOfWeek = $date->copy()->endOfWeek();
            }

            $query->whereBetween('booking_date', [$startOfWeek, $endOfWeek]);
            $dateRange = ['start' => $startOfWeek->format('Y-m-d'), 'end' => $endOfWeek->format('Y-m-d')];
        }

        if ($request->has('location_id')) {
            $query->where('location_id', $request->location_id);
            $location = \App\Models\Location::find($request->location_id);
        }

        $this->applyAuthScope($query, $request);
        $authUser = $this->resolveAuthUser($request);
        if ($authUser && in_array($authUser->role, ['location_manager', 'attendant'], true) && $authUser->location_id) {
            $location = $location ?? \App\Models\Location::find($authUser->location_id);
        }

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        if (!$request->has('include_cancelled')) {
            $query->where('status', '!=', 'cancelled');
        }

        $query->orderBy('booking_date', 'asc')->orderBy('booking_time', 'asc');

        $bookings = $query->get();

        if ($bookings->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'No bookings found for the specified criteria'
            ], 404);
        }

        $viewMode = $request->get('view_mode', 'full'); // 'compact' or 'full'

        $pdf = Pdf::loadView('exports.booking-summaries-report', [
            'bookings' => $bookings,
            'dateRange' => $dateRange,
            'location' => $location,
            'viewMode' => $viewMode,
            'companyName' => config('app.name', 'ZapZone'),
        ]);

        $pdf->setPaper('A4', 'portrait');

        $filename = 'party-summaries';
        if ($dateRange) {
            if ($dateRange['start'] === $dateRange['end']) {
                $filename .= '-' . $dateRange['start'];
            } else {
                $filename .= '-' . $dateRange['start'] . '-to-' . $dateRange['end'];
            }
        } else {
            $filename .= '-' . now()->format('Y-m-d');
        }
        $filename .= '.pdf';

        if ($request->get('stream', false)) {
            return $pdf->stream($filename);
        }

        return $pdf->download($filename);
    }

    public function summariesDay(Request $request, string $date)
    {
        $request->merge(['date' => $date]);
        return $this->summariesExport($request);
    }

    public function summariesWeek(Request $request, string $week = 'current')
    {
        $request->merge(['week' => $week]);
        return $this->summariesExport($request);
    }

    public function bookingDetailsReport(Request $request)
    {
        Log::info('Booking details report generation initiated', [
            'user_id' => $request->user_id ?? auth()->id(),
            'request_params' => $request->all(),
        ]);

        $validated = $request->validate([
            'package_ids' => 'required',
            'period_type' => ['required', Rule::in(['today', 'weekly', 'monthly', 'custom'])],
            'week_of_month' => 'required_if:period_type,weekly|integer|min:1|max:5',
            'month' => 'required_if:period_type,monthly,weekly|integer|min:1|max:12',
            'year' => 'required_if:period_type,monthly,weekly|integer|min:2020|max:2050',
            'start_date' => 'required_if:period_type,custom|date',
            'end_date' => 'required_if:period_type,custom|date|after_or_equal:start_date',
            'view_mode' => ['sometimes', Rule::in(['list', 'individual'])],
            'location_id' => 'sometimes|exists:locations,id',
            'status' => 'sometimes|string',
            'include_cancelled' => 'sometimes|boolean',
        ]);

        Log::info('Report parameters validated', [
            'package_ids' => $validated['package_ids'],
            'period_type' => $validated['period_type'],
            'view_mode' => $validated['view_mode'] ?? 'individual',
        ]);

        $query = Booking::with(['customer', 'package', 'location', 'location.company', 'room', 'attractions', 'addOns', 'payments', ...self::SPACE_RELATIONS]);

        $reportPackageIds = null;
        $reportWantsCustom = false;

        if ($validated['package_ids'] !== 'all') {
            $reportPackageIds = is_array($validated['package_ids'])
                ? $validated['package_ids']
                : explode(',', $validated['package_ids']);
            $reportWantsCustom = in_array('custom', $reportPackageIds, true);
            $reportPackageIds = array_values(array_diff($reportPackageIds, ['custom']));
            $query->where(function ($q) use ($reportPackageIds, $reportWantsCustom) {
                $q->whereIn('package_id', $reportPackageIds);

                if ($reportWantsCustom) {
                    $q->orWhere('is_custom_package', true);
                }
            });
        }

        $dateRange = null;
        switch ($validated['period_type']) {
            case 'today':
                $today = Carbon::today()->toDateString();
                $query->whereDate('booking_date', $today);
                $dateRange = ['start' => $today, 'end' => $today];
                break;

            case 'weekly':
                $year = $validated['year'];
                $month = $validated['month'];
                $weekOfMonth = $validated['week_of_month'];

                $firstDayOfMonth = Carbon::create($year, $month, 1);
                $startOfWeek = $firstDayOfMonth->copy()->addWeeks($weekOfMonth - 1)->startOfWeek();
                $endOfWeek = $startOfWeek->copy()->endOfWeek();

                $lastDayOfMonth = $firstDayOfMonth->copy()->endOfMonth();
                if ($endOfWeek->gt($lastDayOfMonth)) {
                    $endOfWeek = $lastDayOfMonth;
                }

                $query->whereBetween('booking_date', [
                    $startOfWeek->toDateString(),
                    $endOfWeek->toDateString()
                ]);
                $dateRange = [
                    'start' => $startOfWeek->toDateString(),
                    'end' => $endOfWeek->toDateString()
                ];
                break;

            case 'monthly':
                $year = $validated['year'];
                $month = $validated['month'];
                $startOfMonth = Carbon::create($year, $month, 1);
                $endOfMonth = $startOfMonth->copy()->endOfMonth();

                $query->whereBetween('booking_date', [
                    $startOfMonth->toDateString(),
                    $endOfMonth->toDateString()
                ]);
                $dateRange = [
                    'start' => $startOfMonth->toDateString(),
                    'end' => $endOfMonth->toDateString()
                ];
                break;

            case 'custom':
                $query->whereBetween('booking_date', [
                    $validated['start_date'],
                    $validated['end_date']
                ]);
                $dateRange = [
                    'start' => $validated['start_date'],
                    'end' => $validated['end_date']
                ];
                break;
        }

        if (isset($validated['location_id'])) {
            $query->where('location_id', $validated['location_id']);
        }

        $this->applyAuthScope($query, $request);

        if (isset($validated['status'])) {
            $statuses = is_array($validated['status'])
                ? $validated['status']
                : explode(',', $validated['status']);
            $query->whereIn('status', $statuses);
        }

        if (!($validated['include_cancelled'] ?? false)) {
            $query->where('status', '!=', 'cancelled');
        }

        $query->orderBy('booking_date', 'asc')->orderBy('booking_time', 'asc');

        Log::info('SQL Query for booking details report', [
            'sql' => $query->toSql(),
            'bindings' => $query->getBindings(),
        ]);

        $bookings = $query->get();

        Log::info('Bookings queried for report', [
            'total_bookings_found' => $bookings->count(),
            'date_range' => $dateRange,
            'period_type' => $validated['period_type'],
            'package_ids' => $validated['package_ids'],
            'user_id' => $request->user_id ?? null,
        ]);

        if ($bookings->isEmpty()) {
            Log::warning('No bookings found for report criteria', [
                'period_type' => $validated['period_type'],
                'date_range' => $dateRange,
                'package_ids' => $validated['package_ids'],
            ]);

            return response()->json([
                'success' => false,
                'message' => 'No bookings found for the specified criteria'
            ], 404);
        }

        $packageNames = 'All Packages';
        if ($reportPackageIds !== null) {
            $packages = \App\Models\Package::whereIn('id', $reportPackageIds)->pluck('name');

            if ($reportWantsCustom) {
                $packages->push('Custom Package');
            }

            $packageNames = $packages->join(', ');
        }

        $viewMode = $validated['view_mode'] ?? 'individual';

        $view = $viewMode === 'list'
            ? 'exports.booking-details-list'
            : 'exports.booking-details-individual';

        $pdf = Pdf::loadView($view, [
            'bookings' => $bookings,
            'dateRange' => $dateRange,
            'periodType' => $validated['period_type'],
            'packageNames' => $packageNames,
            'viewMode' => $viewMode,
            'companyName' => config('app.name', 'ZapZone'),
        ]);

        $pdf->setPaper('A4', 'portrait');

        $filename = 'booking-details';
        if ($validated['period_type'] === 'today') {
            $filename .= '-today-' . Carbon::today()->format('Y-m-d');
        } elseif ($validated['period_type'] === 'weekly') {
            $filename .= '-week' . $validated['week_of_month'] . '-' . $validated['year'] . '-' . str_pad($validated['month'], 2, '0', STR_PAD_LEFT);
        } elseif ($validated['period_type'] === 'monthly') {
            $filename .= '-' . $validated['year'] . '-' . str_pad($validated['month'], 2, '0', STR_PAD_LEFT);
        } else {
            $filename .= '-' . $validated['start_date'] . '-to-' . $validated['end_date'];
        }
        $filename .= '-' . $viewMode . '.pdf';

        Log::info('Booking details report generated successfully', [
            'filename' => $filename,
            'total_bookings' => $bookings->count(),
            'view_mode' => $viewMode,
            'package_names' => $packageNames,
            'date_range' => $dateRange,
            'stream' => $request->get('stream', false),
        ]);

        if ($request->get('stream', false)) {
            return $pdf->stream($filename);
        }

        return $pdf->download($filename);
    }

    private function sendBookingReminders(): void
    {
        $today = Carbon::now()->toDateString();
        $tomorrow = Carbon::tomorrow()->toDateString();

        Log::info('Checking for booking reminders', [
            'current_date' => $today,
            'tomorrow_date' => $tomorrow,
            'checking_for_bookings_on' => $tomorrow,
        ]);

        $bookingsToRemind = Booking::with(['customer', 'package', 'location', 'location.company', 'room'])
            ->where('booking_date', $tomorrow)
            ->where('reminder_sent', false)
            ->whereIn('status', ['confirmed', 'pending']) // Only remind for active bookings
            ->get();

        Log::info('Bookings found for reminder check', [
            'count' => $bookingsToRemind->count(),
            'tomorrow_date' => $tomorrow,
        ]);

        if ($bookingsToRemind->isEmpty()) {
            Log::info('No bookings require reminders at this time', [
                'tomorrow_date' => $tomorrow,
            ]);
            return;
        }

        foreach ($bookingsToRemind as $booking) {
            Log::info('Processing booking for reminder', [
                'booking_id' => $booking->id,
                'reference_number' => $booking->reference_number,
                'booking_date' => $booking->booking_date,
                'is_tomorrow' => $booking->booking_date === $tomorrow,
                'reminder_sent' => $booking->reminder_sent,
                'status' => $booking->status,
            ]);
            $recipientEmail = $booking->customer?->email ?? $booking->guest_email;

            if (!$recipientEmail) {
                Log::warning('Booking reminder skipped - no email address', [
                    'booking_id' => $booking->id,
                    'reference_number' => $booking->reference_number,
                ]);
                continue;
            }

            try {
                $emailService = app(EmailNotificationService::class);
                $emailService->triggerBookingNotification($booking, EmailNotification::TRIGGER_BOOKING_REMINDER);

                $booking->update([
                    'reminder_sent' => true,
                    'reminder_sent_at' => Carbon::now(),
                ]);

                Log::info('Booking reminder sent successfully', [
                    'booking_id' => $booking->id,
                    'reference_number' => $booking->reference_number,
                    'recipient' => $recipientEmail,
                    'booking_date' => $booking->booking_date,
                ]);

            } catch (\Exception $e) {
                Log::error('Failed to send booking reminder', [
                    'booking_id' => $booking->id,
                    'reference_number' => $booking->reference_number,
                    'recipient' => $recipientEmail,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    public function trashed(Request $request): JsonResponse
    {
        try {
            $query = Booking::onlyTrashed()->with(['customer', 'package', 'location', 'room', 'creator']);

            $this->applyAuthScope($query, $request);

            if ($request->has('location_id')) {
                $query->where('location_id', $request->location_id);
            }

            if ($request->has('search')) {
                $this->applyBookingSearch($query, (string) $request->search);
            }

            $sortBy = $request->get('sort_by', 'deleted_at');
            $sortOrder = strtolower((string) $request->get('sort_order', 'desc'));
            if (!in_array($sortOrder, ['asc', 'desc'])) {
                $sortOrder = 'desc';
            }
            if (!in_array($sortBy, ['deleted_at', 'booking_date', 'booking_time', 'total_amount', 'status', 'created_at', 'reference_number', 'participants', 'amount_paid', 'payment_status', 'payment_method', 'updated_at', 'id'])) {
                $sortBy = 'deleted_at';
            }
            $query->orderBy($sortBy, $sortOrder);

            $perPage = max(1, min((int) $request->get('per_page', 15), 100));
            $bookings = $query->paginate($perPage);

            return response()->json([
                'success' => true,
                'data' => [
                    'bookings' => $bookings->items(),
                    'pagination' => [
                        'current_page' => $bookings->currentPage(),
                        'last_page' => $bookings->lastPage(),
                        'per_page' => $bookings->perPage(),
                        'total' => $bookings->total(),
                        'from' => $bookings->firstItem(),
                        'to' => $bookings->lastItem(),
                    ],
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching trashed bookings', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch trashed bookings',
                'error' => config('app.debug') ? $e->getMessage() : 'Server error',
            ], 500);
        }
    }

    public function restore(int $id): JsonResponse
    {
        if ($this->giftCardWasReversedFor(\App\Models\Payment::TYPE_BOOKING, (int) $id)) {
            return response()->json([
                'success' => false,
                'message' => "This record's gift card was already refunded when it was cancelled. Restore is blocked - rebook it instead so the card is charged again.",
            ], 422);
        }

        $booking = Booking::onlyTrashed()->whereIn('location_id', $this->staffLocationIds(request()))->findOrFail($id);

        $changeReason = $this->resolveChangeReason(request(), self::CHANGE_GUEST_VISIBLE);
        $blockGuard = app(\App\Services\AvailabilityBlockGuard::class);
        $restoredInside = collect();

        if ($booking->status !== 'cancelled') {
            try {
                app(\App\Services\SlotCapacityGuard::class)->assertBookingFits($booking, 'booking.restore');
            } catch (\RuntimeException $e) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }

            $restoredInside = $blockGuard->forExistingBooking($booking);

            if ($refusal = $blockGuard->refusal(request(), $restoredInside, 'The selected date or time is closed. Please choose another slot.', 'Restoring this booking')) {
                return $refusal;
            }
        }

        $spaceWarning = DB::transaction(function () use ($booking) {
            $deletedAt = $booking->deleted_at;
            $booking->restore();

            return $this->retakeSpaceAfterRestore($booking, $deletedAt);
        });
        $blockGuard->recordBookedInside(request(), $restoredInside, 'booking', (int) $booking->id, $this->blockLogDetails($booking, ['restored' => true]));
        $booking->load(['customer', 'package', 'location', 'room', 'creator', 'attractions', 'addOns', ...self::SPACE_RELATIONS]);
        $this->followUpAfterRestore($booking);

        try {
            $gcalService = new GoogleCalendarService($booking->location_id);
            if ($gcalService->isConnected() && !$booking->google_calendar_event_id) {
                $gcalService->createEventFromBooking($booking);
            }
        } catch (\Exception $e) {
            Log::warning('Google Calendar event creation failed on restore', [
                'booking_id' => $booking->id,
                'error' => $e->getMessage(),
            ]);
        }

        $currentUser = auth()->user();
        ActivityLog::log(
            action: 'Booking Restored',
            category: 'update',
            description: "Booking {$booking->reference_number} restored",
            userId: auth()->id(),
            locationId: $booking->location_id,
            entityType: 'booking',
            entityId: $booking->id,
            metadata: [
                'restored_by' => [
                    'user_id' => auth()->id(),
                    'name' => $currentUser ? $currentUser->first_name . ' ' . $currentUser->last_name : null,
                    'email' => $currentUser?->email,
                ],
                'restored_at' => now()->toIso8601String(),
                'reference_number' => $booking->reference_number,
                'space_warning' => $spaceWarning,
            ],
                reason: $changeReason
            );

        return response()->json([
            'success' => true,
            'message' => $spaceWarning ?? 'Booking restored successfully',
            'space_warning' => $spaceWarning,
            'data' => $booking,
        ]);
    }

    public function forceDelete(int $id): JsonResponse
    {
        $booking = Booking::onlyTrashed()->whereIn('location_id', $this->staffLocationIds(request()))->findOrFail($id);

        $changeReason = $this->resolveChangeReason(request(), self::CHANGE_GUEST_VISIBLE);

        $referenceNumber = $booking->reference_number;
        $bookingId = $booking->id;
        $locationId = $booking->location_id;

        try {
            $gcalService = new GoogleCalendarService($booking->location_id);
            if ($gcalService->isConnected() && $booking->google_calendar_event_id) {
                $gcalService->deleteEvent($booking);
            }
        } catch (\Exception $e) {
            Log::warning('Google Calendar event removal failed on force delete', [
                'booking_id' => $booking->id,
                'error' => $e->getMessage(),
            ]);
        }

        $this->reverseGiftCardFor($booking, \App\Models\Payment::TYPE_BOOKING, 'booking_deleted');

        $booking->forceDelete();

        $currentUser = auth()->user();
        ActivityLog::log(
            action: 'Booking Permanently Deleted',
            category: 'delete',
            description: "Booking {$referenceNumber} permanently deleted",
            userId: auth()->id(),
            locationId: $locationId,
            entityType: 'booking',
            entityId: $bookingId,
            metadata: [
                'deleted_by' => [
                    'user_id' => auth()->id(),
                    'name' => $currentUser ? $currentUser->first_name . ' ' . $currentUser->last_name : null,
                    'email' => $currentUser?->email,
                ],
                'deleted_at' => now()->toIso8601String(),
                'reference_number' => $referenceNumber,
            ],
                reason: $changeReason
            );

        return response()->json([
            'success' => true,
            'message' => 'Booking permanently deleted',
        ]);
    }

    public function bulkRestore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'required|integer',
        ]);

        $changeReason = $this->resolveChangeReason($request, self::CHANGE_GUEST_VISIBLE);

        $bookings = Booking::onlyTrashed()->whereIn('id', $validated['ids'])->whereIn('location_id', $this->staffLocationIds($request))->get();
        $restoredCount = 0;
        $blocked = [];
        $spaceWarnings = [];
        $guard = app(\App\Services\SlotCapacityGuard::class);
        $blockGuard = app(\App\Services\AvailabilityBlockGuard::class);
        $insideBlocks = $bookings
            ->reject(fn (Booking $booking) => $booking->status === 'cancelled')
            ->mapWithKeys(fn (Booking $booking) => [$booking->id => $blockGuard->forExistingBooking($booking)])
            ->filter(fn ($blocks) => $blocks->isNotEmpty());

        if ($refusal = $blockGuard->refusal($request, $insideBlocks->flatten(1)->unique('id')->sortBy('id')->values(), 'The selected date or time is closed. Please choose another slot.', 'Restoring these bookings')) {
            return $refusal;
        }

        foreach ($bookings as $booking) {
            if ($this->giftCardWasReversedFor(\App\Models\Payment::TYPE_BOOKING, (int) $booking->id)) {
                $blocked[] = ['id' => $booking->id, 'reference_number' => $booking->reference_number, 'message' => "This record's gift card was already refunded when it was cancelled. Restore is blocked - rebook it instead so the card is charged again."];
                continue;
            }

            if ($booking->status !== 'cancelled') {
                try {
                    $guard->assertBookingFits($booking, 'booking.bulkRestore');
                } catch (\RuntimeException $e) {
                    $blocked[] = ['id' => $booking->id, 'reference_number' => $booking->reference_number, 'message' => $e->getMessage()];
                    continue;
                }
            }

            $spaceWarning = DB::transaction(function () use ($booking) {
                $deletedAt = $booking->deleted_at;
                $booking->restore();

                return $this->retakeSpaceAfterRestore($booking, $deletedAt);
            });

            if ($spaceWarning !== null) {
                $spaceWarnings[] = ['id' => $booking->id, 'reference_number' => $booking->reference_number, 'message' => $spaceWarning];
            }

            if ($insideBlocks->has($booking->id)) {
                $blockGuard->recordBookedInside($request, $insideBlocks->get($booking->id), 'booking', (int) $booking->id, $this->blockLogDetails($booking, ['restored' => true]));
            }
            $this->followUpAfterRestore($booking);
            $restoredCount++;

            try {
                $gcalService = new GoogleCalendarService($booking->location_id);
                if ($gcalService->isConnected() && !$booking->google_calendar_event_id) {
                    $gcalService->createEventFromBooking($booking);
                }
            } catch (\Exception $e) {
                Log::warning('Google Calendar event creation failed on bulk restore', [
                    'booking_id' => $booking->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $currentUser = auth()->user();
        ActivityLog::log(
            action: 'Bulk Bookings Restored',
            category: 'update',
            description: "{$restoredCount} bookings restored in bulk operation",
            userId: auth()->id(),
            entityType: 'booking',
            metadata: [
                'restored_by' => [
                    'user_id' => auth()->id(),
                    'name' => $currentUser ? $currentUser->first_name . ' ' . $currentUser->last_name : null,
                    'email' => $currentUser?->email,
                ],
                'restored_at' => now()->toIso8601String(),
                'restored_count' => $restoredCount,
                'booking_ids' => $validated['ids'],
                'space_warnings' => $spaceWarnings,
            ],
                reason: $changeReason
            );

        return response()->json([
            'success' => true,
            'message' => "{$restoredCount} bookings restored successfully",
            'data' => ['restored_count' => $restoredCount, 'blocked' => $blocked, 'space_warnings' => $spaceWarnings],
        ]);
    }

    public function publicForceDelete($id): JsonResponse
    {
        Log::info('Booking public force delete request', ['id' => $id, 'ip' => request()->ip()]);

        $staff = \App\Support\StaffActor::current();

        try {
            $booking = Booking::withTrashed()->find($id);

            if (!$booking) {
                return response()->json([
                    'success' => false,
                    'message' => 'Booking not found',
                ], 404);
            }

            $rollingBackOwnCheckout = ! $booking->trashed() && \App\Support\CheckoutToken::presented(request(), 'booking', $booking->id);
            if ($staff && ! $rollingBackOwnCheckout && ($denied = $this->denyStaffElsewhere($booking->location_id, 'booking'))) {
                return $denied;
            }

            if (!$booking->trashed() && $booking->status !== 'pending') {
                return response()->json([
                    'success' => false,
                    'message' => 'Only pending bookings can be force deleted',
                ], 403);
            }

            if (!$staff && !\App\Support\CheckoutToken::presented(request(), 'booking', $booking->id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Only the checkout that made this booking can remove it.',
                ], 403);
            }

            if ($this->bookingWasCharged($booking)) {
                Log::warning('Public force delete refused: the booking has payments', ['id' => $booking->id, 'ip' => request()->ip()]);

                return response()->json([
                    'success' => false,
                    'message' => 'This booking has payments, so it cannot be removed this way.',
                ], 403);
            }

            $purgingTrash = $staff && $booking->trashed();
            $changeReason = $purgingTrash ? $this->resolveChangeReason(request(), self::CHANGE_GUEST_VISIBLE) : null;

            try {
                $gcalService = new GoogleCalendarService($booking->location_id);
                if ($gcalService->isConnected() && $booking->google_calendar_event_id) {
                    $gcalService->deleteEvent($booking);
                }
            } catch (\Exception $e) {
                Log::warning('Google Calendar event removal failed on force delete', [
                    'booking_id' => $booking->id,
                    'error' => $e->getMessage(),
                ]);
            }

            $referenceNumber = $booking->reference_number;
            $bookingId = $booking->id;
            $locationId = $booking->location_id;

            try {
                $gcalService = new GoogleCalendarService($booking->location_id);
                if ($gcalService->isConnected() && $booking->google_calendar_event_id) {
                    $gcalService->deleteEvent($booking);
                }
            } catch (\Exception $e) {
                Log::warning('Google Calendar cleanup failed during public force delete', [
                    'booking_id' => $bookingId,
                    'error' => $e->getMessage(),
                ]);
            }

            $this->reverseGiftCardFor($booking, \App\Models\Payment::TYPE_BOOKING, $purgingTrash ? 'booking_deleted' : 'payment_error_cleanup');

            $booking->forceDelete();

            if ($purgingTrash) {
                ActivityLog::log(
                    action: 'Booking Permanently Deleted',
                    category: 'delete',
                    description: "Booking {$referenceNumber} permanently deleted",
                    userId: $staff->id,
                    locationId: $locationId,
                    entityType: 'booking',
                    entityId: $bookingId,
                    metadata: [
                        'deleted_by' => [
                            'user_id' => $staff->id,
                            'name' => $staff->first_name . ' ' . $staff->last_name,
                            'email' => $staff->email,
                        ],
                        'deleted_at' => now()->toIso8601String(),
                        'reference_number' => $referenceNumber,
                    ],
                    reason: $changeReason
                );
            } else {
                ActivityLog::log(
                    action: 'Booking Force Deleted (Payment Error)',
                    category: 'delete',
                    description: "Pending booking {$referenceNumber} force deleted due to payment error",
                    userId: $staff?->id,
                    locationId: $locationId,
                    entityType: 'booking',
                    entityId: $bookingId,
                    metadata: [
                        'reason' => 'payment_error_cleanup',
                        'reference_number' => $referenceNumber,
                        'deleted_at' => now()->toIso8601String(),
                    ]
                );
            }

            Log::info('Booking force deleted successfully', ['id' => $bookingId, 'reference' => $referenceNumber]);

            return response()->json([
                'success' => true,
                'message' => 'Booking permanently deleted',
            ]);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            Log::error('Booking public force delete failed', [
                'id' => $id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json([
                'success' => false,
                'message' => $staff ? 'Failed to force delete booking: ' . $e->getMessage() : 'This booking could not be removed right now.',
            ], 500);
        }
    }

    public function bulkImportCsv(Request $request): JsonResponse
    {
        $request->validate([
            'file' => 'required|file|mimes:csv,txt,xlsx,xls|max:10240', // 10MB max
            'location_id' => 'required|exists:locations,id',
            'skip_duplicates' => 'nullable|boolean',
        ]);

        $locationId = (int) $request->location_id;
        $createdBy = auth()->id();
        $skipDuplicates = $request->boolean('skip_duplicates', true);

        $scopedLocation = $this->scopedLocation($request, $locationId);
        if ($scopedLocation instanceof JsonResponse) {
            return $scopedLocation;
        }

        $blockGuard = app(\App\Services\AvailabilityBlockGuard::class);
        $insideBlocks = collect();

        try {
            $service = new \App\Services\BookingCsvImportService();
            $file = $request->file('file');

            $rows = $service->parseFile(
                $file->getRealPath(),
                $file->getClientOriginalName()
            );

            if (empty($rows)) {
                return response()->json([
                    'success' => false,
                    'message' => 'CSV file is empty or contains no data rows.',
                ], 422);
            }

            \Illuminate\Support\Facades\DB::beginTransaction();

            try {
                $result = $service->processRows($rows, $locationId, $createdBy, $skipDuplicates);

                $insideBlocks = collect($result['bookings'] ?? [])
                    ->reject(fn (Booking $booking) => $booking->status === 'cancelled')
                    ->mapWithKeys(fn (Booking $booking) => [$booking->id => $blockGuard->forExistingBooking($booking)])
                    ->filter(fn ($blocks) => $blocks->isNotEmpty());

                $refusal = $blockGuard->refusal(
                    $request,
                    $insideBlocks->flatten(1)->unique('id')->sortBy('id')->values(),
                    'Some of these bookings fall inside a blocked period.',
                    'Importing these bookings'
                );

                if ($refusal) {
                    \Illuminate\Support\Facades\DB::rollBack();

                    return $refusal;
                }

                \Illuminate\Support\Facades\DB::commit();
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\DB::rollBack();
                throw $e;
            }

            foreach ($insideBlocks as $bookingId => $blocks) {
                $imported = collect($result['bookings'])->firstWhere('id', $bookingId);
                $blockGuard->recordBookedInside($request, $blocks, 'booking', (int) $bookingId, $this->blockLogDetails($imported, ['imported' => true]));
            }

            $currentUser = auth()->user();
            ActivityLog::log(
                action: 'Bookings Bulk Import (CSV)',
                category: 'create',
                description: "Imported {$result['imported']} bookings from CSV, skipped {$result['skipped']}",
                userId: auth()->id(),
                locationId: $locationId,
                metadata: [
                    'imported_by' => [
                        'user_id' => auth()->id(),
                        'name' => $currentUser ? $currentUser->first_name . ' ' . $currentUser->last_name : null,
                        'email' => $currentUser?->email,
                    ],
                    'imported_at' => now()->toIso8601String(),
                    'import_details' => [
                        'location_id' => $locationId,
                        'total_rows' => count($rows),
                        'imported_count' => $result['imported'],
                        'skipped_count' => $result['skipped'],
                        'errors_count' => count($result['errors']),
                        'warnings' => $result['warnings'],
                    ],
                ]
            );

            return response()->json([
                'success' => true,
                'message' => "Imported {$result['imported']} bookings successfully",
                'data' => [
                    'imported' => $result['imported'],
                    'skipped' => $result['skipped'],
                    'errors' => $result['errors'],
                    'warnings' => $result['warnings'],
                    'total_rows' => count($rows),
                ],
            ]);

        } catch (\Exception $e) {
            Log::error('Booking CSV bulk import failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Import failed: ' . $e->getMessage(),
            ], 500);
        }
    }

}

