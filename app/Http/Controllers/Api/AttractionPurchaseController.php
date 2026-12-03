<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Traits\RecordsPageAnalytics;
use App\Http\Traits\ScopesByAuthUser;
use App\Http\Traits\LimitsListingsToRequester;
use App\Models\AttractionPurchase;
use App\Models\AttractionPurchaseAddOn;
use App\Models\Attraction;
use App\Mail\AttractionPurchaseReceipt;
use App\Services\GmailApiService;
use App\Models\EmailNotification;
use App\Services\EmailNotificationService;
use App\Services\PurchaseCompletionService;
use App\Models\ActivityLog;
use App\Models\Contact;
use App\Models\CustomerNotification;
use App\Models\Notification;
use App\Models\User;
use App\Models\Membership;
use App\Services\DiscountService;
use App\Services\MembershipBenefitService;
use App\Services\Checkout\CheckoutPricer;
use App\Services\Checkout\CheckoutTotalGuard;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Carbon\Carbon;

class AttractionPurchaseController extends Controller
{
    use \App\Http\Traits\ReversesGiftCards;
    use ScopesByAuthUser;
    use RecordsPageAnalytics;
    use LimitsListingsToRequester;

    public function index(Request $request): JsonResponse
    {
        try {
            $query = AttractionPurchase::with(['attraction', 'customer', 'createdBy', 'addOns', 'payments:' . \App\Models\Payment::listColumns('id,payable_id,payable_type,status,method,card_last_four,card_type,amount,currency,paid_at,created_at')]);

            $authUser = $this->resolveAuthUser($request);
            if ($authUser && in_array($authUser->role, ['location_manager', 'attendant'], true) && $authUser->location_id) {
                $query->whereHas('attraction', function ($q) use ($authUser) {
                    $q->where('location_id', $authUser->location_id);
                });
            }
            if ($authUser && $authUser->company_id) {
                $query->whereHas('attraction.location', function ($q) use ($authUser) {
                    $q->where('company_id', $authUser->company_id);
                });
            }

        if ($request->filled('location_id')) {
            $query->byLocation($request->location_id);
        }

        if ($request->filled('attraction_id')) {
            $query->where('attraction_id', $request->attraction_id);
        }

        if ($request->filled('customer_id')) {
            $query->where('customer_id', $request->customer_id);
        }

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('payment_method')) {
            $query->where('payment_method', $request->payment_method);
        }

        if ($request->filled('start_date')) {
            $query->where('purchase_date', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->where('purchase_date', '<=', $request->end_date);
        }

        if ($request->filled('scheduled_from')) {
            $query->whereRaw('COALESCE(scheduled_date, purchase_date) >= ?', [$request->scheduled_from]);
        }
        if ($request->filled('scheduled_to')) {
            $query->whereRaw('COALESCE(scheduled_date, purchase_date) <= ?', [$request->scheduled_to]);
        }

        if ($request->filled('search')) {
            $terms = preg_split('/\s+/', trim((string) $request->search), -1, PREG_SPLIT_NO_EMPTY);
            foreach ($terms as $term) {
                $like = '%' . $term . '%';
                $query->where(function ($q) use ($like, $term) {
                    $q->where('guest_name', 'like', $like)
                      ->orWhere('guest_email', 'like', $like)
                      ->orWhere('guest_phone', 'like', $like)
                      ->orWhere('transaction_id', 'like', $like)
                      ->orWhere('notes', 'like', $like)
                      ->orWhereHas('customer', function ($c) use ($like) {
                          $c->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like)
                            ->orWhere('email', 'like', $like)
                            ->orWhere('phone', 'like', $like)
                            ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", [$like]);
                      })
                      ->orWhereHas('attraction', function ($a) use ($like) {
                          $a->where('name', 'like', $like);
                      });
                    if (ctype_digit($term)) {
                        $q->orWhere('id', (int) $term);
                    }
                });
            }
        }

        $sortBy = $request->get('sort_by', 'purchase_date');
        $sortOrder = strtolower((string) $request->get('sort_order', 'desc'));
        if (!in_array($sortOrder, ['asc', 'desc'], true)) {
            $sortOrder = 'desc';
        }

        if (in_array($sortBy, ['purchase_date', 'total_amount', 'quantity', 'status', 'created_at', 'amount_paid', 'scheduled_date', 'updated_at', 'id'])) {
            $query->orderBy($sortBy, $sortOrder);
        }

        $query->orderBy('attraction_purchases.id', $sortOrder);

        $perPage = min($request->get('per_page', 15), 100); // Max 100 items per page
        $purchases = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => [
                'purchases' => $purchases->items(),
                'pagination' => [
                    'current_page' => $purchases->currentPage(),
                    'last_page' => $purchases->lastPage(),
                    'per_page' => $purchases->perPage(),
                    'total' => $purchases->total(),
                    'from' => $purchases->firstItem(),
                    'to' => $purchases->lastItem(),
                ],
            ],
        ]);
        } catch (\PDOException $e) {
            Log::error('Database connection error in attraction purchases index', [
                'error' => $e->getMessage(),
                'code' => $e->getCode()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Database connection limit exceeded. Please try again in a few minutes.',
                'error' => config('app.debug') ? $e->getMessage() : 'Database error'
            ], 503);
        } catch (\Exception $e) {
            Log::error('Error fetching attraction purchases', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch attraction purchases',
                'error' => config('app.debug') ? $e->getMessage() : 'Server error'
            ], 500);
        }
    }

    public function customerPurchases(Request $request): JsonResponse
    {
        $query = AttractionPurchase::select([
                'id', 'attraction_id', 'customer_id', 'created_by',
                'guest_name', 'guest_email', 'guest_phone',
                'guest_address', 'guest_city', 'guest_state', 'guest_zip', 'guest_country',
                'ticket_order_id', 'line_position',
                'quantity', 'total_amount', 'amount_paid',
                'payment_method', 'status',
                'transaction_id', 'purchase_date', 'scheduled_date', 'scheduled_time',
                'notes', 'checked_in_at',
                'created_at', 'updated_at'
            ])
            ->with([
                'attraction:id,name,price,pricing_type,category,duration,duration_unit,image,location_id',
                'attraction.location:id,name',
                'customer:id,first_name,last_name,email,phone',
                'addOns:id,name',
                'payments:' . \App\Models\Payment::listColumns('id,payable_id,payable_type,status,method,card_last_four,card_type,amount,currency,paid_at,created_at'),
            ]);

        if ($refusal = $this->limitListingToRequester($query, $request)) {
            return $refusal;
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

        if ($request->has('customer_id')) {
            $query->where('customer_id', $request->customer_id);
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->whereHas('attraction', function ($attractionQuery) use ($search) {
                    $attractionQuery->where('name', 'like', "%{$search}%");
                })
                ->orWhereHas('attraction.location', function ($locationQuery) use ($search) {
                    $locationQuery->where('name', 'like', "%{$search}%");
                });
            });
        }

        $sortBy = $request->get('sort_by', 'purchase_date');
        $sortOrder = strtolower((string) $request->get('sort_order', 'desc'));
        if (!in_array($sortOrder, ['asc', 'desc'], true)) {
            $sortOrder = 'desc';
        }

        if (in_array($sortBy, ['purchase_date', 'total_amount', 'status', 'created_at'])) {
            $query->orderBy($sortBy, $sortOrder);
        }

        $perPage = min($request->get('per_page', 15), 100);
        $purchases = $query->paginate($perPage);
        \App\Support\BookingFee::attachOrderShares($purchases->items(), \App\Models\Payment::TYPE_ATTRACTION_PURCHASE);

        return response()->json([
            'success' => true,
            'data' => [
                'purchases' => $purchases->items(),
                'pagination' => [
                    'current_page' => $purchases->currentPage(),
                    'last_page' => $purchases->lastPage(),
                    'per_page' => $purchases->perPage(),
                    'total' => $purchases->total(),
                    'from' => $purchases->firstItem(),
                    'to' => $purchases->lastItem(),
                ],
            ],
        ]);
    }

    public function store(Request $request, DiscountService $discounts): JsonResponse
    {
        $staffCaller = app(\App\Services\AddOnRuleService::class)->isStaff($request->user('sanctum'));

        $validated = $request->validate([
            'attraction_id' => 'required|exists:attractions,id',
            'customer_id' => $staffCaller ? 'nullable|exists:customers,id' : 'nullable|integer',
            'membership_id' => 'nullable|exists:memberships,id',
            'membership_applied' => 'nullable|array',
            'membership_applied.*.membership_plan_benefit_id' => 'nullable|integer',
            'membership_applied.*.benefit_type' => 'nullable|string',
            'membership_applied.*.value_mode' => 'nullable|string',
            'membership_applied.*.value_applied' => 'nullable|numeric',

            'guest_name' => 'required_without:customer_id|string|max:255',
            'guest_email' => $staffCaller ? 'nullable|email|max:255' : 'required_without:customer_id|email|max:255',
            'guest_phone' => 'nullable|string|max:20',
            'guest_address' => 'nullable|string|max:255',
            'guest_city' => 'nullable|string|max:100',
            'guest_state' => 'nullable|string|max:50',
            'guest_zip' => 'nullable|string|max:20',
            'guest_country' => 'nullable|string|max:100',

            'quantity' => 'required|integer|min:1',
            'amount_paid' => 'nullable|numeric|min:0',
            'total_amount' => 'required|numeric|min:0',
            'applied_fees' => 'nullable|array',
            'applied_fees.*.fee_name' => 'required_with:applied_fees|string|max:255',
            'applied_fees.*.fee_amount' => 'required_with:applied_fees|numeric|min:0',
            'applied_fees.*.fee_application_type' => ['required_with:applied_fees', Rule::in(['additive', 'inclusive'])],
            'applied_fees.*.fee_support_id' => 'sometimes|nullable|integer',
            'discount_amount' => 'nullable|numeric|min:0',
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
            'promo_id' => 'nullable|exists:promos,id',
            'gift_card_id' => 'nullable|exists:gift_cards,id',
            'promo_code' => 'nullable|string',
            'gift_card_code' => 'nullable|string',
            'payment_method' => ['nullable', Rule::in(['card', 'in-store', 'paylater', 'authorize.net'])],
            'purchase_date' => 'required|date',
            'scheduled_date' => 'nullable|date',
            'scheduled_time' => 'nullable|date_format:H:i',
            'transaction_id' => 'nullable|string|max:255',
            'notes' => 'nullable|string',
            'send_email' => 'nullable|boolean', // Optional flag to control email sending

            'additional_addons' => 'nullable|array',
            'additional_addons.*.addon_id' => 'required_with:additional_addons|exists:add_ons,id',
            'additional_addons.*.quantity' => 'nullable|integer|min:1',
            'additional_addons.*.price_at_purchase' => 'nullable|numeric|min:0',
            'custom_fields' => 'nullable|array|max:50',
            'custom_fields.*.id' => 'required_with:custom_fields|integer|min:1',
            'custom_fields.*.value' => 'nullable|boolean',
            'checkout_key' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
        ]);

        $customFieldAnswers = $validated['custom_fields'] ?? null;
        unset($validated['custom_fields']);

        $checkoutKey = $validated['checkout_key'] ?? null;
        unset($validated['checkout_key']);

        $rules = app(\App\Services\AddOnRuleService::class);
        $isStaff = $rules->isStaff($request->user('sanctum'));
        $addOnLines = $rules->normalize($validated['additional_addons'] ?? [], 'addon_id', 'price_at_purchase');

        if (! $isStaff) {
            $requester = $request->user('sanctum');
            $validated['customer_id'] = $requester instanceof \App\Models\Customer ? $requester->id : null;

            if ($validated['customer_id'] === null && (empty($validated['guest_name']) || empty($validated['guest_email']))) {
                return response()->json([
                    'success' => false,
                    'message' => 'Please enter the guest name and email.',
                    'errors' => ['guest_email' => ['Please enter the guest name and email.']],
                ], 422);
            }
        }

        if (! $isStaff && in_array($validated['payment_method'] ?? null, ['in-store', 'card'], true)) {
            Log::warning('A checkout without a staff login asked to be recorded as paid at the venue; saved as pay later instead', [
                'requested_payment_method' => $validated['payment_method'],
                'attraction_id' => $validated['attraction_id'] ?? null,
                'ip' => $request->ip(),
            ]);
            $validated['payment_method'] = 'paylater';
        }

        if (! $isStaff && ($validated['payment_method'] ?? 'paylater') === 'paylater') {
            $validated['amount_paid'] = 0;
        }

        $earlierAttempt = $checkoutKey ? $this->purchaseForCheckoutKey($checkoutKey) : null;

        if ($earlierAttempt && $this->isSamePurchaseCheckout($earlierAttempt, $validated) && $this->purchaseWentThrough($earlierAttempt)) {
            Log::info('Repeat of an attraction checkout that already went through refused', [
                'existing_purchase_id' => $earlierAttempt->id,
                'checkout_key' => $checkoutKey,
            ]);

            return response()->json([
                'success' => false,
                'code' => 'ALREADY_PURCHASED',
                'message' => $isStaff
                    ? 'This purchase was already saved. Check it in Purchases before taking payment again.'
                    : 'This purchase already went through, so your card was not charged again. Please check your email for your receipt.',
                'data' => $earlierAttempt->load(['attraction', 'customer', 'createdBy', 'addOns']),
                'booking_fee' => \App\Support\BookingFee::netForPayable(\App\Models\Payment::TYPE_ATTRACTION_PURCHASE, $earlierAttempt->id),
            ], 409);
        }

        $duplicateTotal = (float) $validated['total_amount'];
        $duplicateTolerance = (float) config('checkout.total_tolerance', 0.05);
        $duplicateQuery = AttractionPurchase::where('attraction_id', $validated['attraction_id'])
            ->where('quantity', $validated['quantity'])
            ->where('status', AttractionPurchase::STATUS_PENDING)
            ->whereNull('ticket_order_id')
            ->where('payment_method', $validated['payment_method'] ?? 'paylater')
            ->whereBetween('total_amount', [$duplicateTotal - $duplicateTolerance, $duplicateTotal + $duplicateTolerance])
            ->whereDoesntHave('payments', fn ($payments) => $payments->whereIn('status', ['completed', 'refunded']));

        foreach (['scheduled_date', 'scheduled_time'] as $visitField) {
            if (!empty($validated[$visitField])) {
                $duplicateQuery->where($visitField, $validated[$visitField]);
            } else {
                $duplicateQuery->whereNull($visitField);
            }
        }

        if (!empty($validated['customer_id'])) {
            $duplicateQuery->where('customer_id', $validated['customer_id']);
        } else {
            $duplicateQuery->whereNull('customer_id')->where('guest_email', $validated['guest_email'] ?? null);
        }

        $attractionLocationId = Attraction::query()->whereKey($validated['attraction_id'])->value('location_id');
        $blockGuard = app(\App\Services\AvailabilityBlockGuard::class);
        $blockedPeriods = collect();

        if (!empty($validated['scheduled_date']) && $attractionLocationId) {
            $scheduledDate = Carbon::parse($validated['scheduled_date'])->toDateString();
            $attractionId = (int) $validated['attraction_id'];
            $blockedPeriods = $blockGuard->forAttraction(
                (int) $attractionLocationId,
                $attractionId,
                $scheduledDate,
                !empty($validated['scheduled_time']) ? substr((string) $validated['scheduled_time'], 0, 5) : null
            );
            if ($refusal = $blockGuard->refusal($request, $blockedPeriods, 'The selected date or time is closed for this attraction. Please choose another.', 'This purchase')) {
                return $refusal;
            }
        }

        $buyerIdentifiable = !empty($validated['customer_id']) || trim((string) ($validated['guest_email'] ?? '')) !== '';

        $requestCarriesCode = !empty($validated['gift_card_code']) || !empty($validated['gift_card_id'])
            || !empty($validated['promo_code']) || !empty($validated['promo_id']);

        if ($requestCarriesCode) {
            $existingPending = null;
        } elseif ($checkoutKey) {
            $existingPending = $earlierAttempt ? $duplicateQuery->whereKey($earlierAttempt->id)->first() : null;
        } else {
            $existingPending = $buyerIdentifiable ? $duplicateQuery->first() : null;
        }
        if ($existingPending) {
            $blockGuard->recordBookedInside($request, $blockedPeriods, 'attraction_purchase', (int) $existingPending->id, $this->blockLogDetails($existingPending));
            $existingPending->load($isStaff ? ['attraction', 'customer', 'createdBy', 'addOns'] : ['attraction', 'addOns']);
            if (! $isStaff) {
                $existingPending->makeHidden(['guest_name', 'guest_phone', 'guest_address', 'guest_city', 'guest_state', 'guest_zip', 'guest_country', 'customer_id', 'created_by', 'notes', 'transaction_id', 'applied_discounts', 'gift_card_id', 'promo_id', 'membership_id']);
            }
            Log::info('Duplicate attraction purchase prevented (existing pending found)', [
                'existing_purchase_id' => $existingPending->id,
                'attraction_id' => $validated['attraction_id'],
                'customer_id' => $validated['customer_id'] ?? null,
                'guest_email' => $validated['guest_email'] ?? null,
            ]);
            return response()->json([
                'success' => true,
                'message' => 'Attraction purchase already exists',
                'data' => $existingPending,
                'checkout_token' => $this->provesReplayOwner($request, $isStaff, $earlierAttempt, $existingPending)
                    ? \App\Support\CheckoutToken::for('attraction_purchase', $existingPending->id)
                    : null,
            ], 200);
        }

        if (!isset($validated['payment_method'])) {
            $validated['payment_method'] = 'paylater';
        }

        if (in_array($validated['payment_method'], ['in-store', 'card'])) {
            $validated['status'] = AttractionPurchase::STATUS_CONFIRMED;
        } else {
            $validated['status'] = AttractionPurchase::STATUS_PENDING;
        }

        if ($validated['payment_method'] === 'authorize.net') {
            $validated['amount_paid'] = 0;
        }

        $validated['created_by'] = \App\Support\StaffActor::id() ?? null;

        $attractionModel = Attraction::find($validated['attraction_id']);
        $attractionLocationId = $attractionModel?->location_id;

        if (\App\Support\OnlineBookingGate::closedFor($request->user('sanctum'), [$attractionLocationId])) {
            return \App\Support\OnlineBookingGate::refusal();
        }

        $checkoutActor = $request->user('sanctum');
        $checkoutMembership = app(MembershipBenefitService::class)->membershipForCheckout(
            $validated['membership_id'] ?? null,
            $checkoutActor,
            isset($validated['customer_id']) ? (int) $validated['customer_id'] : null,
            $attractionLocationId ? (int) $attractionLocationId : null,
            'attraction_purchase'
        );
        if (! $checkoutMembership) {
            if (app(MembershipBenefitService::class)->refusesDroppedClaim($validated)) {
                return response()->json(['success' => false, 'message' => MembershipBenefitService::DROPPED_CLAIM_MESSAGE], 422);
            }
            unset($validated['membership_id'], $validated['membership_applied']);
        }

        if ($attractionModel) {
            $expectation = app(CheckoutPricer::class)->forAttractionPurchase($validated, $attractionModel, $checkoutMembership);
            $serverExpectedTotal = (float) $expectation['expected_total'];
            $rejection = app(CheckoutTotalGuard::class)->check($expectation, (float) $validated['total_amount'], $checkoutActor, [
                'purchase_type' => 'attraction_purchase',
                'attraction_id' => $attractionModel->id,
                'location_id' => $attractionLocationId,
                'customer_id' => $validated['customer_id'] ?? null,
                'created_by' => $validated['created_by'] ?? null,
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
                ['fee_name', 'fee_amount', 'fee_application_type', 'fee_support_id'],
                ['purchase_type' => 'attraction_purchase', 'attraction_id' => $attractionModel->id, 'location_id' => $attractionLocationId]
            );

            if ($trustedFees !== ($validated['applied_fees'] ?? null)) {
                $validated['applied_fees'] = $trustedFees;
            }
        }

        if ($attractionModel) {
            $validated['unit_price'] = round((float) $attractionModel->price, 2);
        }

        try {
            $serverExpectedTotal = $serverExpectedTotal ?? null;
            $purchase = DB::transaction(function () use (&$validated, $discounts, $request, $attractionLocationId, $customFieldAnswers, $rules, $isStaff, $addOnLines, $serverExpectedTotal) {
            $capAttraction = \App\Models\Attraction::where('id', $validated['attraction_id'])->lockForUpdate()->first();

            if ($capAttraction && $capAttraction->max_tickets_per_slot !== null
                && (empty($validated['scheduled_date']) || empty($validated['scheduled_time']))) {
                throw new \RuntimeException("Please pick a visit date and time for {$capAttraction->name}.");
            }

            if ($capAttraction && $capAttraction->max_tickets_per_slot !== null
                && !empty($validated['scheduled_date']) && !empty($validated['scheduled_time'])) {
                $slotDate = Carbon::parse($validated['scheduled_date'])->toDateString();
                $remaining = $capAttraction->remainingTicketsForSlot($slotDate, (string) $validated['scheduled_time']);

                if ((int) ($validated['quantity'] ?? 1) > $remaining) {
                    throw new \RuntimeException(
                        $remaining === 0
                            ? 'That time just sold out. Please pick another time.'
                            : "Only {$remaining} ticket" . ($remaining === 1 ? '' : 's') . ' left for that time. Pick fewer tickets or another time.'
                    );
                }
            }

            $rules->assertQuantities($addOnLines, null, $isStaff, 'attraction_purchase.store');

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
                    'location_id' => $attractionLocationId,
                    'customer_id' => $validated['customer_id'] ?? null,
                    'subtotal' => (float) ($validated['total_amount'] ?? 0),
                    'items' => [['type' => 'attraction', 'id' => (int) $validated['attraction_id']]],
                    'tracking_prefix' => 'srv:attraction_purchase:' . uniqid(),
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

            if (!empty($validated['applied_discounts'])) {
                $membershipDiscount = collect($validated['applied_discounts'])
                    ->filter(fn($d) => str_starts_with($d['discount_name'] ?? '', 'Member Savings'))
                    ->sum('discount_amount');
                if ($membershipDiscount > 0) {
                    $validated['membership_discount'] = $membershipDiscount;
                }
            }

            if ($giftCardRedeemed <= 0) {
                $validated['gift_card_id'] = null;
            }

            if (($validated['payment_method'] ?? null) === 'authorize.net'
                && round((float) ($validated['total_amount'] ?? 0), 2) <= 0
                && $giftCardRedeemed > 0
                && $serverExpectedTotal !== null
                && $serverDiscountApplied >= $serverExpectedTotal - (float) config('checkout.total_tolerance', 0.05)) {
                $validated['status'] = AttractionPurchase::STATUS_CONFIRMED;
            }

            if (($validated['payment_method'] ?? null) === 'authorize.net'
                && round((float) ($validated['total_amount'] ?? 0), 2) <= 0
                && $giftCardRedeemed > 0
                && ($validated['status'] ?? null) !== AttractionPurchase::STATUS_CONFIRMED) {
                throw new \RuntimeException('The price of this order has changed. Please refresh the page and try again.');
            }

            $created = AttractionPurchase::create($validated);

            if ($giftCardRedeemed > 0 && $appliedGiftCardId) {
                $discounts->recordRedemptionForPayable((int) $appliedGiftCardId, $giftCardRedeemed, \App\Models\Payment::TYPE_ATTRACTION_PURCHASE, (int) $created->id);
            }

            if ($created->status === AttractionPurchase::STATUS_CONFIRMED
                && $created->payment_method === 'authorize.net'
                && $giftCardRedeemed > 0) {
                try {
                    app(EmailNotificationService::class)
                        ->triggerPurchaseNotification($created, EmailNotification::TRIGGER_PURCHASE_CONFIRMED);
                } catch (\Exception $e) {
                    Log::warning('Failed to send confirmation for a gift-card-covered purchase', [
                        'purchase_id' => $created->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            foreach ($addOnLines as $line) {
                AttractionPurchaseAddOn::create([
                    'attraction_purchase_id' => $created->id,
                    'add_on_id' => $line['id'],
                    'quantity' => $line['quantity'],
                    'price_at_purchase' => $line['price'] ?? 0,
                ]);
            }

            $customFields = app(\App\Services\CustomFieldService::class);
            $customFields->handle(
                $created,
                'attraction',
                (int) $validated['attraction_id'],
                $customFieldAnswers,
                $customFields->audienceFor($request->user('sanctum')),
            );

            return $created;
            });
        } catch (\Illuminate\Database\QueryException $e) {
            Log::error('Attraction purchase save failed', ['error' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => 'We could not save this right now. Please try again.'], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }


        $purchase->load(['attraction', 'customer', 'createdBy', 'addOns']);

        $this->rememberPurchaseCheckoutKey($checkoutKey, $purchase);

        $blockGuard->recordBookedInside($request, $blockedPeriods, 'attraction_purchase', (int) $purchase->id, [
            'label' => 'Attraction purchase',
            'reference' => '#' . $purchase->id,
            'scheduled_date' => $purchase->scheduled_date?->toDateString(),
            'scheduled_time' => $purchase->scheduled_time?->format('H:i'),
            'attraction_id' => $purchase->attraction_id,
            'guest_name' => $purchase->guest_name,
        ]);

        app(PurchaseCompletionService::class)->completeAttractionPurchase($purchase, $validated);

        return response()->json([
            'success' => true,
            'message' => 'Attraction purchase created successfully',
            'data' => $purchase,
            'checkout_token' => \App\Support\CheckoutToken::for('attraction_purchase', $purchase->id),
        ], 201);
    }

    private function provesReplayOwner(Request $request, bool $isStaff, ?AttractionPurchase $keyed, AttractionPurchase $replayed): bool
    {
        $requester = $request->user('sanctum');

        return $isStaff
            || ($keyed && (int) $keyed->id === (int) $replayed->id)
            || ($requester instanceof \App\Models\Customer && (int) $replayed->customer_id === (int) $requester->id);
    }

    private function purchaseForCheckoutKey(string $checkoutKey): ?AttractionPurchase
    {
        try {
            $purchaseId = Cache::get('attraction-checkout:' . $checkoutKey);
        } catch (\Throwable $e) {
            Log::warning('Checkout key lookup failed', ['error' => $e->getMessage()]);

            return null;
        }

        return $purchaseId ? AttractionPurchase::find($purchaseId) : null;
    }

    private function rememberPurchaseCheckoutKey(?string $checkoutKey, AttractionPurchase $purchase): void
    {
        if (! $checkoutKey) {
            return;
        }

        try {
            Cache::put('attraction-checkout:' . $checkoutKey, $purchase->id, now()->addDay());
        } catch (\Throwable $e) {
            Log::warning('Checkout key could not be remembered', ['purchase_id' => $purchase->id, 'error' => $e->getMessage()]);
        }
    }

    private function isSamePurchaseCheckout(AttractionPurchase $earlier, array $validated): bool
    {
        return (int) $earlier->attraction_id === (int) $validated['attraction_id']
            && (int) ($earlier->customer_id ?? 0) === (int) ($validated['customer_id'] ?? 0)
            && strcasecmp(trim((string) $earlier->guest_email), trim((string) ($validated['guest_email'] ?? ''))) === 0;
    }

    private function purchaseWentThrough(AttractionPurchase $purchase): bool
    {
        if (in_array($purchase->status, [AttractionPurchase::STATUS_CANCELLED, AttractionPurchase::STATUS_REFUNDED], true)) {
            return false;
        }

        return in_array($purchase->status, [AttractionPurchase::STATUS_CONFIRMED, AttractionPurchase::STATUS_CHECKED_IN], true)
            || \App\Models\Payment::where('payable_type', \App\Models\Payment::TYPE_ATTRACTION_PURCHASE)
                ->where('payable_id', $purchase->id)
                ->whereIn('status', ['completed', 'refunded'])
                ->exists();
    }

    private function recordMembershipRedemptions(AttractionPurchase $purchase, array $validated): void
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
                $locationId = $purchase->attraction->location_id ?? null;
                app(MembershipBenefitService::class)->recordPurchaseRedemptions(
                    $membership,
                    $purchase,
                    $validated['membership_applied'],
                    $locationId,
                    \App\Support\StaffActor::id()
                );
                return;
            }

            $qty       = max(1, (int) ($purchase->quantity ?? 1));
            $unitPrice = $qty > 0 ? (float) $purchase->total_amount / $qty : (float) $purchase->total_amount;
            $locationId = $purchase->attraction->location_id ?? null;

            $quote = app(MembershipBenefitService::class)->quote($membership, $locationId, [[
                'type'       => 'attraction',
                'id'         => $purchase->attraction_id,
                'unit_price' => $unitPrice,
                'quantity'   => $qty,
            ]]);

            if (! empty($quote['applied'])) {
                app(MembershipBenefitService::class)->recordPurchaseRedemptions(
                    $membership,
                    $purchase,
                    $quote['applied'],
                    $locationId,
                    \App\Support\StaffActor::id()
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to record membership redemptions for attraction purchase', [
                'purchase_id' => $purchase->id,
                'error'       => $e->getMessage(),
            ]);
        }
    }

    public function storeQrCode(Request $request, AttractionPurchase $attractionPurchase): JsonResponse
    {
        Log::info('Attraction purchase receipt email initiated', [
            'purchase_id' => $attractionPurchase->id,
        ]);

        $validated = $request->validate([
            'qr_code' => 'required|string', // Base64 encoded QR code image
            'send_email' => 'nullable|boolean', // Optional flag to control email sending
        ]);

        if (isset($validated['send_email']) && $validated['send_email'] === false) {
            Log::info('Email sending skipped per user request', [
                'purchase_id' => $attractionPurchase->id,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Purchase created successfully. Email sending skipped.',
            ]);
        }

        $requester = $request->user('sanctum');
        $staffSending = app(\App\Services\AddOnRuleService::class)->isStaff($requester);
        $receiptKey = 'attraction-purchase-receipt:' . $attractionPurchase->id;

        if (! $staffSending
            && (! $requester instanceof \App\Models\Customer || (int) $attractionPurchase->customer_id !== (int) $requester->id)) {
            return response()->json([
                'success' => false,
                'message' => 'Please sign in as the buyer to send this receipt.',
            ], 403);
        }

        $recipientEmail = $attractionPurchase->customer
            ? $attractionPurchase->customer->email
            : $attractionPurchase->guest_email;

        Log::info('Preparing to send attraction purchase receipt', [
            'purchase_id' => $attractionPurchase->id,
            'recipient_email' => $recipientEmail,
            'has_customer' => $attractionPurchase->customer ? true : false,
        ]);

        if (!$recipientEmail) {
            Log::warning('No recipient email for attraction purchase receipt', [
                'purchase_id' => $attractionPurchase->id,
            ]);
            return response()->json([
                'success' => false,
                'message' => 'No email address found for this purchase',
            ], 400);
        }

        if (! $staffSending
            && (! $attractionPurchase->created_at
                || $attractionPurchase->created_at->lt(now()->subDay())
                || ! Cache::add($receiptKey, true, now()->addDay()))) {
            return response()->json([
                'success' => false,
                'message' => 'This receipt was already sent. Please contact the venue if you need it again.',
            ], 422);
        }

        $emailSent = false;
        $emailError = null;

        try {
            $qrCodeBase64 = $validated['qr_code'];
            if (strpos($qrCodeBase64, 'data:image') === 0) {
                $qrCodeBase64 = substr($qrCodeBase64, strpos($qrCodeBase64, ',') + 1);
            }

            if (!$qrCodeBase64) {
                throw new \Exception("Failed to decode QR code data");
            }

            $attractionPurchase->load(['attraction.location', 'customer', 'createdBy']);

            Log::info('Preparing email for attraction purchase', [
                'purchase_id' => $attractionPurchase->id,
                'qr_code_size' => strlen($qrCodeBase64),
                'email_transport' => GmailApiService::transport(),
            ]);

            $useGmailApi = GmailApiService::enabled();

            if ($useGmailApi) {
                Log::info('Using Gmail API for attraction purchase receipt', [
                    'purchase_id' => $attractionPurchase->id,
                ]);

                $gmailService = new GmailApiService();
                $mailable = new AttractionPurchaseReceipt($attractionPurchase, $qrCodeBase64);
                $emailBody = $mailable->render();

                $attachments = [[
                    'data' => $qrCodeBase64,
                    'filename' => 'qrcode.png',
                    'mime_type' => 'image/png'
                ]];

                $gmailService->sendTransactional(
                    $recipientEmail,
                    'Your Attraction Purchase Receipt - Zap Zone',
                    $emailBody,
                    'Zap Zone',
                    $attachments
                );
            } else {
                Log::info('Using Laravel Mail (SMTP) for attraction purchase receipt', [
                    'purchase_id' => $attractionPurchase->id,
                    'mail_driver' => config('mail.default'),
                ]);

                $qrCodeImage = base64_decode($qrCodeBase64);
                $tempPath = storage_path('app/temp/qr_' . $attractionPurchase->id . '_' . time() . '.png');

                if (!file_exists(storage_path('app/temp'))) {
                    mkdir(storage_path('app/temp'), 0755, true);
                }

                file_put_contents($tempPath, $qrCodeImage);

                \Illuminate\Support\Facades\Mail::send([], [], function ($message) use ($attractionPurchase, $tempPath, $recipientEmail, $qrCodeBase64) {
                    $mailable = new AttractionPurchaseReceipt($attractionPurchase, $qrCodeBase64);
                    $emailBody = $mailable->render();

                    $message->to($recipientEmail)
                        ->subject('Your Attraction Purchase Receipt - Zap Zone')
                        ->html($emailBody)
                        ->attach($tempPath, [
                            'as' => 'qrcode.png',
                            'mime' => 'image/png',
                        ]);
                });

                if (file_exists($tempPath)) {
                    unlink($tempPath);
                }
            }

            $emailSent = true;

            Log::info('✅ Attraction purchase receipt sent successfully', [
                'email' => $recipientEmail,
                'purchase_id' => $attractionPurchase->id,
                'method' => $useGmailApi ? (\App\Services\ResendService::isConfigured() ? 'Resend' : 'Gmail API') : 'SMTP',
            ]);

        } catch (\Throwable $e) {
            $emailError = $e->getMessage();

            if (! $staffSending) {
                Cache::forget($receiptKey);
            }

            Log::error('❌ Failed to send attraction purchase receipt', [
                'email' => $recipientEmail,
                'purchase_id' => $attractionPurchase->id,
                'error' => $e->getMessage(),
                'error_class' => get_class($e),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to send receipt email',
                'error' => $staffSending ? $emailError : null,
            ], 500);
        }

        $shownEmail = $staffSending ? $recipientEmail : \App\Services\WaiverProfileService::maskEmail($recipientEmail);

        return response()->json([
            'success' => true,
            'message' => 'Receipt sent successfully to ' . $shownEmail,
            'data' => [
                'email_sent_to' => $shownEmail,
                'email_sent' => $emailSent,
                'method' => $useGmailApi ? (\App\Services\ResendService::isConfigured() ? 'Resend' : 'Gmail API') : 'SMTP',
            ],
        ]);
    }

    public function show(AttractionPurchase $attractionPurchase): JsonResponse
    {
        if ($denied = $this->denyStaffElsewhere($this->purchaseLocationId($attractionPurchase), 'purchase')) {
            return $denied;
        }

        $attractionPurchase->load(['attraction', 'customer', 'createdBy', 'addOns', 'customFieldResponses', 'payments']);

        return response()->json([
            'success' => true,
            'data' => $attractionPurchase,
        ]);
    }

    public function specialQuote(Request $request, AttractionPurchase $attractionPurchase): JsonResponse
    {
        if ($denied = $this->denyStaffElsewhere($this->purchaseLocationId($attractionPurchase), 'purchase')) {
            return $denied;
        }

        $validated = $request->validate([
            'attraction_id' => 'sometimes|integer|exists:attractions,id',
            'quantity' => 'sometimes|integer|min:1',
            'scheduled_date' => 'sometimes|nullable|date',
            'scheduled_time' => ['sometimes', 'nullable', 'regex:/^\d{1,2}:\d{2}(:\d{2})?$/'],
            'purchase_date' => 'sometimes|date',
        ]);

        if (! empty($validated['scheduled_date'])) {
            $validated['scheduled_date'] = Carbon::parse($validated['scheduled_date'])->toDateString();
        }

        $quote = app(\App\Services\Checkout\PurchaseSpecialRepricer::class)->forAttractionPurchase($attractionPurchase, $validated);

        if (! $quote) {
            return response()->json(['success' => false, 'message' => 'This purchase has no attraction to price.'], 422);
        }

        return response()->json(['success' => true, 'data' => $quote]);
    }

    public function update(Request $request, AttractionPurchase $attractionPurchase): JsonResponse
    {
        if ($denied = $this->denyStaffElsewhere($this->purchaseLocationId($attractionPurchase), 'purchase')) {
            return $denied;
        }

        $validated = $request->validate([
            'attraction_id' => 'sometimes|exists:attractions,id',
            'customer_id' => 'sometimes|nullable|exists:customers,id',
            'guest_name' => 'sometimes|string|max:255',
            'guest_email' => 'sometimes|email|max:255',
            'guest_phone' => 'sometimes|nullable|string|max:20',
            'quantity' => 'sometimes|integer|min:1',
            'amount_paid' => 'sometimes|nullable|numeric|min:0',
            'total_amount' => 'sometimes|numeric|min:0',
            'applied_fees' => 'nullable|array',
            'applied_fees.*.fee_name' => 'required_with:applied_fees|string|max:255',
            'applied_fees.*.fee_amount' => 'required_with:applied_fees|numeric|min:0',
            'applied_fees.*.fee_application_type' => ['required_with:applied_fees', Rule::in(['additive', 'inclusive'])],
            'applied_fees.*.fee_support_id' => 'sometimes|nullable|integer',
            'discount_amount' => 'sometimes|nullable|numeric|min:0',
            'applied_discounts' => 'nullable|array',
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
            'status' => ['sometimes', Rule::in(AttractionPurchase::STATUSES)],
            'purchase_date' => 'sometimes|date',
            'scheduled_date' => 'nullable|date',
            'scheduled_time' => 'nullable|date_format:H:i',
            'notes' => 'nullable|string',

            'additional_addons' => 'nullable|array',
            'additional_addons.*.addon_id' => 'required_with:additional_addons|exists:add_ons,id',
            'additional_addons.*.quantity' => 'nullable|integer|min:1',
            'additional_addons.*.price_at_purchase' => 'nullable|numeric|min:0',
        ]);

        if (isset($validated['attraction_id']) && (int) $validated['attraction_id'] !== (int) $attractionPurchase->attraction_id
            && ($denied = $this->denyStaffElsewhere(Attraction::query()->withoutGlobalScopes()->whereKey($validated['attraction_id'])->value('location_id'), 'attraction'))) {
            return $denied;
        }

        $inactiveStatuses = [AttractionPurchase::STATUS_CANCELLED, AttractionPurchase::STATUS_REFUNDED];
        $slotTouched = array_intersect(array_keys($validated), ['quantity', 'scheduled_date', 'scheduled_time', 'attraction_id']) !== []
            || (isset($validated['status']) && in_array($attractionPurchase->status, $inactiveStatuses, true) && ! in_array($validated['status'], $inactiveStatuses, true));

        $blockGuard = app(\App\Services\AvailabilityBlockGuard::class);
        $blockedPeriods = collect();

        if ($slotTouched && ! in_array($validated['status'] ?? $attractionPurchase->status, $inactiveStatuses, true)) {
            $closureAttraction = \App\Models\Attraction::find($validated['attraction_id'] ?? $attractionPurchase->attraction_id);
            $closureDate = isset($validated['scheduled_date'])
                ? Carbon::parse($validated['scheduled_date'])->toDateString()
                : $attractionPurchase->scheduled_date?->toDateString();
            $closureTime = isset($validated['scheduled_time'])
                ? substr((string) $validated['scheduled_time'], 0, 5)
                : $attractionPurchase->scheduled_time?->format('H:i');
            $movesIntoNewSlot = $closureDate !== $attractionPurchase->scheduled_date?->toDateString()
                || $closureTime !== $attractionPurchase->scheduled_time?->format('H:i')
                || (int) ($closureAttraction?->id ?? 0) !== (int) $attractionPurchase->attraction_id
                || in_array($attractionPurchase->status, [AttractionPurchase::STATUS_CANCELLED, AttractionPurchase::STATUS_REFUNDED], true);

            if ($movesIntoNewSlot && $closureAttraction && $closureAttraction->location_id && $closureDate && Carbon::parse($closureDate)->gte(Carbon::today())) {
                $blockedPeriods = $blockGuard->forAttraction(
                    (int) $closureAttraction->location_id,
                    (int) $closureAttraction->id,
                    $closureDate,
                    $closureTime
                );

                if ($refusal = $blockGuard->refusal($request, $blockedPeriods, 'The selected date or time is closed for this attraction. Please choose another.', 'This change')) {
                    return $refusal;
                }
            }

            $targetAttraction = $closureAttraction;

            if ($targetAttraction && $targetAttraction->max_tickets_per_slot !== null) {
                $slotDate = isset($validated['scheduled_date']) ? Carbon::parse($validated['scheduled_date'])->toDateString() : $attractionPurchase->scheduled_date?->toDateString();
                $slotTime = isset($validated['scheduled_time']) ? substr((string) $validated['scheduled_time'], 0, 5) : $attractionPurchase->scheduled_time?->format('H:i');

                if (!$slotDate || !$slotTime) {
                    return response()->json(['success' => false, 'message' => "Please set a visit date and time for {$targetAttraction->name}."], 422);
                }

                $takenByOthers = (int) $targetAttraction->purchases()
                    ->where('scheduled_date', $slotDate)
                    ->whereNotIn('status', ['cancelled', 'refunded'])
                    ->where('id', '!=', $attractionPurchase->id)
                    ->whereRaw("TIME_FORMAT(scheduled_time, '%H:%i') = ?", [$slotTime])
                    ->sum('quantity');
                $remaining = max(0, $targetAttraction->max_tickets_per_slot - $takenByOthers);
                $wanted = (int) ($validated['quantity'] ?? $attractionPurchase->quantity);

                if ($wanted > $remaining) {
                    return response()->json([
                        'success' => false,
                        'message' => $remaining === 0
                            ? 'That time slot is already full.'
                            : "Only {$remaining} ticket" . ($remaining === 1 ? '' : 's') . ' fit in that time slot.',
                    ], 422);
                }
            }
        }

        if ($attractionPurchase->ticket_order_id !== null) {
            $orderLineSafe = ['scheduled_date', 'scheduled_time', 'notes'];
            $blocked = collect($validated)->keys()->reject(fn ($key) => in_array($key, $orderLineSafe, true));

            if ($blocked->isNotEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'This purchase is line ' . $attractionPurchase->line_position . ' of order ' . $attractionPurchase->ticketOrder?->reference_number . '. Only the visit schedule and notes can change here — manage everything else on the order.',
                ], 422);
            }
        }

        $nextScheduledDate = array_key_exists('scheduled_date', $validated)
            ? ($validated['scheduled_date'] ? Carbon::parse($validated['scheduled_date'])->toDateString() : null)
            : $attractionPurchase->scheduled_date?->toDateString();
        $nextPurchaseDate = isset($validated['purchase_date'])
            ? Carbon::parse($validated['purchase_date'])->toDateString()
            : $attractionPurchase->purchase_date?->toDateString();
        $visitMoved = $nextScheduledDate !== $attractionPurchase->scheduled_date?->toDateString()
            || (array_key_exists('scheduled_time', $validated)
                && \App\Models\SpecialPricing::normalizeTime($validated['scheduled_time']) !== \App\Models\SpecialPricing::normalizeTime($attractionPurchase->scheduled_time))
            || (! $nextScheduledDate && $nextPurchaseDate !== $attractionPurchase->purchase_date?->toDateString());

        if ($visitMoved
            && $attractionPurchase->ticket_order_id === null
            && ! $request->has('total_amount')
            && ! $request->has('discount_amount')
            && ! $request->has('applied_discounts')
            && ! isset($validated['quantity'])
            && ! isset($validated['attraction_id'])) {
            $respecial = app(\App\Services\Checkout\PurchaseSpecialRepricer::class)->forAttractionPurchase($attractionPurchase, [
                'scheduled_date' => $nextScheduledDate,
                'scheduled_time' => array_key_exists('scheduled_time', $validated) ? $validated['scheduled_time'] : $attractionPurchase->scheduled_time?->format('H:i'),
                'purchase_date' => $nextPurchaseDate,
            ]);

            if ($respecial && $respecial['changed']) {
                $validated['applied_discounts'] = $respecial['applied_discounts'];
                $validated['discount_amount'] = $respecial['discount_amount'];
                $validated['total_amount'] = $respecial['total_amount'];
            }
        }

        if (isset($validated['attraction_id']) && (int) $validated['attraction_id'] !== (int) $attractionPurchase->attraction_id) {
            $validated['unit_price'] = round((float) Attraction::query()->whereKey($validated['attraction_id'])->value('price'), 2);
        }

        if ($request->has('total_amount')) {
            $validated['total_amount'] = (float) $request->input('total_amount');
        } elseif (isset($validated['attraction_id']) || isset($validated['quantity'])) {
            $attractionId = $validated['attraction_id'] ?? $attractionPurchase->attraction_id;
            $quantity = $validated['quantity'] ?? $attractionPurchase->quantity;

            $attraction = Attraction::findOrFail($attractionId);
            $validated['total_amount'] = $attraction->price * $quantity;
        }

        $rules = app(\App\Services\AddOnRuleService::class);
        $isStaff = $rules->isStaff($request->user('sanctum'));
        $addOnLines = isset($validated['additional_addons'])
            ? $rules->normalize(is_array($validated['additional_addons']) ? $validated['additional_addons'] : [], 'addon_id', 'price_at_purchase')
            : null;

        try {
            DB::transaction(function () use ($validated, $attractionPurchase, $rules, $isStaff, $addOnLines) {
                if ($addOnLines !== null) {
                    $rules->assertQuantities($addOnLines, null, $isStaff, 'attraction_purchase.update');
                }

                $attractionPurchase->update($validated);

                if ($addOnLines !== null) {
                    AttractionPurchaseAddOn::where('attraction_purchase_id', $attractionPurchase->id)->delete();

                    foreach ($addOnLines as $line) {
                        AttractionPurchaseAddOn::create([
                            'attraction_purchase_id' => $attractionPurchase->id,
                            'add_on_id' => $line['id'],
                            'quantity' => $line['quantity'],
                            'price_at_purchase' => $line['price'] ?? 0,
                        ]);
                    }
                }
            });
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }

        $attractionPurchase->load(['attraction', 'customer', 'createdBy', 'addOns']);

        $blockGuard->recordBookedInside($request, $blockedPeriods, 'attraction_purchase', (int) $attractionPurchase->id, [
            'label' => 'Attraction purchase',
            'reference' => '#' . $attractionPurchase->id,
            'scheduled_date' => $attractionPurchase->scheduled_date?->toDateString(),
            'scheduled_time' => $attractionPurchase->scheduled_time?->format('H:i'),
            'attraction_id' => $attractionPurchase->attraction_id,
            'guest_name' => $attractionPurchase->guest_name,
            'moved' => true,
        ]);

        $customerName = $attractionPurchase->customer ? "{$attractionPurchase->customer->first_name} {$attractionPurchase->customer->last_name}" : $attractionPurchase->guest_name;
        $currentUser = auth()->user();
        ActivityLog::log(
            action: 'Attraction Purchase Updated',
            category: 'update',
            description: "Attraction purchase updated: {$attractionPurchase->attraction->name} by {$customerName}",
            userId: auth()->id(),
            locationId: $attractionPurchase->attraction->location_id ?? null,
            entityType: 'attraction_purchase',
            entityId: $attractionPurchase->id,
            metadata: [
                'updated_by' => [
                    'user_id' => auth()->id(),
                    'name' => $currentUser ? $currentUser->first_name . ' ' . $currentUser->last_name : null,
                    'email' => $currentUser?->email,
                ],
                'updated_at' => now()->toIso8601String(),
                'updated_fields' => array_keys($validated),
                'purchase_details' => [
                    'purchase_id' => $attractionPurchase->id,
                    'attraction_id' => $attractionPurchase->attraction_id,
                    'attraction_name' => $attractionPurchase->attraction->name,
                    'quantity' => $attractionPurchase->quantity,
                    'total_amount' => $attractionPurchase->total_amount,
                ],
                'customer_details' => [
                    'customer_id' => $attractionPurchase->customer_id,
                    'name' => $customerName,
                ],
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Attraction purchase updated successfully',
            'data' => $attractionPurchase,
        ]);
    }

    public function destroy($id): JsonResponse
    {
        Log::info('Attraction purchase delete request received', ['id' => $id, 'ip' => request()->ip()]);

        try {
            $attractionPurchase = AttractionPurchase::find($id);

            if (!$attractionPurchase) {
                Log::warning('Attraction purchase delete failed: not found', ['id' => $id]);
                return response()->json([
                    'success' => false,
                    'message' => 'Attraction purchase not found',
                ], 404);
            }

            if ($attractionPurchase->ticket_order_id !== null) {
                return response()->json([
                    'success' => false,
                    'message' => 'This purchase belongs to order ' . $attractionPurchase->ticketOrder?->reference_number . ' and cannot be deleted on its own. Cancel or refund the whole order instead.',
                ], 422);
            }

            $rollingBackOwnCheckout = $attractionPurchase->status === AttractionPurchase::STATUS_PENDING
                && $attractionPurchase->checked_in_at === null
                && ! $attractionPurchase->payments()->whereIn('status', ['completed', 'refunded'])->exists()
                && \App\Support\CheckoutToken::presented(request(), 'attraction_purchase', $attractionPurchase->id);
            if (! $rollingBackOwnCheckout && ($denied = $this->denyStaffElsewhere($this->purchaseLocationId($attractionPurchase), 'purchase'))) {
                return $denied;
            }

            if (!app(\App\Services\AddOnRuleService::class)->isStaff(request()->user('sanctum'))
                && ($attractionPurchase->status !== AttractionPurchase::STATUS_PENDING
                    || $attractionPurchase->checked_in_at !== null
                    || $attractionPurchase->payments()->whereIn('status', ['completed', 'refunded'])->exists()
                    || !\App\Support\CheckoutToken::presented(request(), 'attraction_purchase', $attractionPurchase->id))) {
                Log::warning('Public attraction purchase delete refused: only an unpaid pending purchase can be rolled back', [
                    'id' => $attractionPurchase->id,
                    'status' => $attractionPurchase->status,
                    'ip' => request()->ip(),
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Only an unpaid pending purchase can be removed this way.',
                ], 403);
            }

            $userId = null;
            $user = null;
            try {
                $authUser = \App\Support\StaffActor::current();
                if ($authUser instanceof User) {
                    $userId = $authUser->id;
                    $user = $authUser;
                }
            } catch (\Exception $e) {
                Log::info('Auth resolution skipped on attraction purchase delete', ['error' => $e->getMessage()]);
            }

            $deletedByName = $user ? "{$user->first_name} {$user->last_name}" : 'system/public';
            $attractionName = $attractionPurchase->attraction->name ?? 'Unknown';
            $purchaseId = $attractionPurchase->id;
            $locationId = $attractionPurchase->attraction->location_id ?? null;

            $this->reverseGiftCardFor($attractionPurchase, \App\Models\Payment::TYPE_ATTRACTION_PURCHASE, 'purchase_deleted');

            $deleted = $attractionPurchase->delete();

            $verify = AttractionPurchase::withTrashed()->find($purchaseId);
            Log::info('Attraction purchase delete verification', [
                'id' => $purchaseId,
                'delete_returned' => $deleted,
                'deleted_at' => $verify?->deleted_at,
                'trashed' => $verify?->trashed(),
            ]);

            if (!$deleted || !$verify?->trashed()) {
                Log::warning('Attraction purchase soft delete did not persist, forcing via query', ['id' => $purchaseId]);
                AttractionPurchase::where('id', $purchaseId)->update(['deleted_at' => now()]);
            }

            ActivityLog::log(
                action: 'Attraction Purchase Deleted',
                category: 'delete',
                description: "Attraction purchase deleted: {$attractionName} by {$deletedByName}",
                userId: $userId,
                locationId: $locationId,
                entityType: 'attraction_purchase',
                entityId: $purchaseId,
                metadata: [
                    'deleted_by' => [
                        'user_id' => $userId,
                        'name' => $deletedByName,
                        'email' => $user?->email,
                    ],
                    'deleted_at' => now()->toIso8601String(),
                    'purchase_details' => [
                        'purchase_id' => $purchaseId,
                        'attraction_name' => $attractionName,
                        'location_id' => $locationId,
                    ],
                ]
            );

            Log::info('Attraction purchase deleted successfully', ['id' => $purchaseId, 'attraction' => $attractionName]);

            return response()->json([
                'success' => true,
                'message' => 'Attraction purchase deleted successfully',
            ]);
        } catch (\Exception $e) {
            Log::error('Attraction purchase delete failed with exception', [
                'id' => $id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json([
                'success' => false,
                'message' => \App\Support\StaffActor::current() ? 'Failed to delete attraction purchase: ' . $e->getMessage() : 'This purchase could not be removed right now.',
            ], 500);
        }
    }

    public function updateStatus(Request $request, AttractionPurchase $attractionPurchase): JsonResponse
    {
        if ($denied = $this->denyStaffElsewhere($this->purchaseLocationId($attractionPurchase), 'purchase')) {
            return $denied;
        }

        $validated = $request->validate([
            'status' => ['required', Rule::in(AttractionPurchase::STATUSES)],
            'amount_paid' => 'nullable|numeric|min:0',
            'payment_method' => ['nullable', Rule::in(['card', 'in-store', 'paylater', 'authorize.net'])],
        ]);

        if ($attractionPurchase->ticket_order_id !== null) {
            return response()->json([
                'success' => false,
                'message' => 'This ticket is line ' . $attractionPurchase->line_position . ' of order ' . $attractionPurchase->ticketOrder?->reference_number . '. Check in, pay, cancel or refund on the order so every ticket stays in sync.',
            ], 422);
        }

        $previousStatus = $attractionPurchase->status;

        if (isset($validated['amount_paid']) && !isset($validated['status'])) {
            $newAmountPaid = $validated['amount_paid'];
            if ($newAmountPaid >= $attractionPurchase->total_amount) {
                $validated['status'] = AttractionPurchase::STATUS_CONFIRMED;
            } else {
                $validated['status'] = AttractionPurchase::STATUS_PENDING;
            }
        }

        $inactive = [AttractionPurchase::STATUS_CANCELLED, AttractionPurchase::STATUS_REFUNDED];
        $reactivatedInside = collect();
        $blockGuard = app(\App\Services\AvailabilityBlockGuard::class);

        if (isset($validated['status']) && in_array($previousStatus, $inactive, true) && !in_array($validated['status'], $inactive, true)) {
            if ($this->giftCardWasReversedFor(\App\Models\Payment::TYPE_ATTRACTION_PURCHASE, (int) $attractionPurchase->id)) {
                return response()->json(['success' => false, 'message' => 'This record was cancelled and its gift card refunded. It cannot be reactivated - create a new one so the gift card is redeemed again.'], 422);
            }

            try {
                app(\App\Services\SlotCapacityGuard::class)->assertAttractionPurchaseFits($attractionPurchase, 'attraction_purchase.updateStatus');
            } catch (\RuntimeException $e) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }

            $reactivatedInside = $blockGuard->forExistingAttractionPurchase($attractionPurchase);

            if ($refusal = $blockGuard->refusal($request, $reactivatedInside, 'The selected date or time is closed for this attraction. Please choose another.', 'Reactivating this purchase')) {
                return $refusal;
            }
        }

        $attractionPurchase->update($validated);

        $blockGuard->recordBookedInside($request, $reactivatedInside, 'attraction_purchase', (int) $attractionPurchase->id, $this->blockLogDetails($attractionPurchase, ['reactivated' => true]));

        if (isset($validated['status'])
            && in_array($validated['status'], $inactive, true)
            && !in_array($previousStatus, $inactive, true)) {
            app(MembershipBenefitService::class)->reverseForRedeemable($attractionPurchase, 'purchase_cancelled');
            $this->reverseGiftCardFor($attractionPurchase, \App\Models\Payment::TYPE_ATTRACTION_PURCHASE, 'purchase_' . $validated['status']);
        }

        return response()->json([
            'success' => true,
            'message' => 'Attraction purchase status updated successfully',
            'data' => $attractionPurchase->fresh(['attraction', 'customer', 'createdBy', 'addOns']),
        ]);
    }

    private function blockLogDetails(AttractionPurchase $purchase, array $extra = []): array
    {
        return [
            'label' => 'Attraction purchase',
            'reference' => '#' . $purchase->id,
            'scheduled_date' => $purchase->scheduled_date?->toDateString(),
            'scheduled_time' => $purchase->scheduled_time?->format('H:i'),
            'attraction_id' => $purchase->attraction_id,
            'guest_name' => $purchase->guest_name,
        ] + $extra;
    }

    public function markAsConfirmed(AttractionPurchase $attractionPurchase): JsonResponse
    {
        if ($denied = $this->denyStaffElsewhere($this->purchaseLocationId($attractionPurchase), 'purchase')) {
            return $denied;
        }

        if ($attractionPurchase->ticket_order_id !== null) {
            return response()->json([
                'success' => false,
                'message' => 'This ticket is line ' . $attractionPurchase->line_position . ' of order ' . $attractionPurchase->ticketOrder?->reference_number . '. Manage it on the order so every ticket stays in sync.',
            ], 422);
        }

        if ($attractionPurchase->status === AttractionPurchase::STATUS_CONFIRMED) {
            return response()->json([
                'success' => false,
                'message' => 'Purchase is already confirmed',
            ], 400);
        }

        if ($attractionPurchase->status === AttractionPurchase::STATUS_CHECKED_IN) {
            return response()->json([
                'success' => false,
                'message' => 'Purchase has already been checked in',
            ], 400);
        }

        $reactivatedInside = collect();
        $blockGuard = app(\App\Services\AvailabilityBlockGuard::class);

        if (in_array($attractionPurchase->status, [AttractionPurchase::STATUS_CANCELLED, AttractionPurchase::STATUS_REFUNDED], true)) {
            try {
                app(\App\Services\SlotCapacityGuard::class)->assertAttractionPurchaseFits($attractionPurchase, 'attraction_purchase.markAsConfirmed');
            } catch (\RuntimeException $e) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }

            $reactivatedInside = $blockGuard->forExistingAttractionPurchase($attractionPurchase);

            if ($refusal = $blockGuard->refusal(request(), $reactivatedInside, 'The selected date or time is closed for this attraction. Please choose another.', 'Reactivating this purchase')) {
                return $refusal;
            }
        }

        $attractionPurchase->update(['status' => AttractionPurchase::STATUS_CONFIRMED]);
        $blockGuard->recordBookedInside(request(), $reactivatedInside, 'attraction_purchase', (int) $attractionPurchase->id, $this->blockLogDetails($attractionPurchase, ['reactivated' => true]));
        $attractionPurchase->load(['attraction', 'customer', 'createdBy', 'addOns']);

        return response()->json([
            'success' => true,
            'message' => 'Purchase marked as confirmed',
            'data' => $attractionPurchase,
        ]);
    }

    public function cancel(AttractionPurchase $attractionPurchase): JsonResponse
    {
        if ($denied = $this->denyStaffElsewhere($this->purchaseLocationId($attractionPurchase), 'purchase')) {
            return $denied;
        }

        if ($attractionPurchase->ticket_order_id !== null) {
            return response()->json([
                'success' => false,
                'message' => 'This ticket belongs to order ' . $attractionPurchase->ticketOrder?->reference_number . '. Cancel the order instead.',
            ], 422);
        }

        if ($attractionPurchase->status === AttractionPurchase::STATUS_CANCELLED) {
            return response()->json([
                'success' => false,
                'message' => 'Purchase is already cancelled',
            ], 400);
        }

        if ($attractionPurchase->status === AttractionPurchase::STATUS_CHECKED_IN) {
            return response()->json([
                'success' => false,
                'message' => 'Cannot cancel a checked-in purchase',
            ], 400);
        }

        $attractionPurchase->update(['status' => AttractionPurchase::STATUS_CANCELLED]);
        $attractionPurchase->load(['attraction', 'customer', 'createdBy', 'addOns']);

        app(MembershipBenefitService::class)->reverseForRedeemable($attractionPurchase, 'purchase_cancelled');
        $this->reverseGiftCardFor($attractionPurchase, \App\Models\Payment::TYPE_ATTRACTION_PURCHASE, 'purchase_cancelled');

        $this->recordConversion(
            'purchase_cancelled',
            $attractionPurchase,
            -1 * (float) ($attractionPurchase->total_amount ?? 0),
            ['tracking_id' => 'srv:attraction_purchase:'.$attractionPurchase->id.':cancelled']
        );

        return response()->json([
            'success' => true,
            'message' => 'Purchase cancelled successfully',
            'data' => $attractionPurchase,
        ]);
    }

    public function statistics(Request $request): JsonResponse
    {
        $query = AttractionPurchase::query()->whereIn(
            'attraction_id',
            Attraction::query()->withoutGlobalScopes()->whereIn('location_id', $this->staffLocationIds($request))->pluck('id')
        );

        if ($request->filled('start_date')) {
            $query->where('purchase_date', '>=', $request->start_date);
        }
        if ($request->filled('end_date')) {
            $query->where('purchase_date', '<=', $request->end_date);
        }
        if ($request->filled('location_id')) {
            $query->whereHas('attraction', fn ($q) => $q->where('location_id', $request->location_id));
        }

        $lineItems = (clone $query)->count();
        $orderCount = (clone $query)->whereNotNull('ticket_order_id')->distinct()->count('ticket_order_id');
        $standaloneCount = (clone $query)->whereNull('ticket_order_id')->count();

        $stats = [
            'total_purchases' => $lineItems,
            'total_line_items' => $lineItems,
            'total_transactions' => $standaloneCount + $orderCount,
            'bulk_orders' => $orderCount,
            'bulk_line_items' => $lineItems - $standaloneCount,
            'total_revenue' => (clone $query)->whereIn('status', [AttractionPurchase::STATUS_CONFIRMED, AttractionPurchase::STATUS_CHECKED_IN])->sum('total_amount'),
            'pending_purchases' => (clone $query)->where('status', AttractionPurchase::STATUS_PENDING)->count(),
            'confirmed_purchases' => (clone $query)->where('status', AttractionPurchase::STATUS_CONFIRMED)->count(),
            'checked_in_purchases' => (clone $query)->where('status', AttractionPurchase::STATUS_CHECKED_IN)->count(),
            'cancelled_purchases' => (clone $query)->where('status', AttractionPurchase::STATUS_CANCELLED)->count(),
            'refunded_purchases' => (clone $query)->where('status', AttractionPurchase::STATUS_REFUNDED)->count(),
            'total_quantity_sold' => (clone $query)->whereIn('status', [AttractionPurchase::STATUS_CONFIRMED, AttractionPurchase::STATUS_CHECKED_IN])->sum('quantity'),
            'by_payment_method' => (clone $query)
                ->selectRaw("payment_method, COUNT(*) as line_count, COUNT(DISTINCT COALESCE(CONCAT('o', ticket_order_id), CONCAT('p', id))) as count, SUM(total_amount) as revenue")
                ->whereIn('status', [AttractionPurchase::STATUS_CONFIRMED, AttractionPurchase::STATUS_CHECKED_IN])
                ->groupBy('payment_method')
                ->get(),
            'top_attractions' => (clone $query)
                ->with('attraction')
                ->selectRaw('attraction_id, COUNT(*) as purchase_count, SUM(quantity) as total_quantity, SUM(total_amount) as total_revenue')
                ->whereIn('status', [AttractionPurchase::STATUS_CONFIRMED, AttractionPurchase::STATUS_CHECKED_IN])
                ->groupBy('attraction_id')
                ->orderBy('total_revenue', 'desc')
                ->limit(10)
                ->get(),
        ];

        return response()->json([
            'success' => true,
            'data' => $stats,
        ]);
    }

    public function getByCustomer(int $customerId): JsonResponse
    {
        $purchases = AttractionPurchase::with(['attraction', 'createdBy'])
            ->where('customer_id', $customerId)
            ->whereIn('attraction_id', $this->staffAttractionIds())
            ->orderBy('purchase_date', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $purchases,
        ]);
    }

    public function getByAttraction(int $attractionId): JsonResponse
    {
        $purchases = AttractionPurchase::with(['customer', 'createdBy'])
            ->where('attraction_id', $attractionId)
            ->whereIn('attraction_id', $this->staffAttractionIds())
            ->orderBy('purchase_date', 'desc')
            ->get();

        return response()->json([
            'success' => true,
            'data' => $purchases,
        ]);
    }






















public function verify(Request $request, int $id): JsonResponse
{
    try {
        $purchase = AttractionPurchase::with(['attraction', 'customer'])
            ->findOrFail($id);

        $authUser = $this->resolveAuthUser($request);
        if ($authUser && in_array($authUser->role, ['location_manager', 'attendant'], true)
            && $authUser->location_id
            && $purchase->attraction
            && (int) $purchase->attraction->location_id !== (int) $authUser->location_id) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized to view this purchase',
            ], 403);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $purchase->id,
                'attraction_id' => $purchase->attraction_id,
                'customer_id' => $purchase->customer_id,
                'guest_name' => $purchase->guest_name,
                'guest_email' => $purchase->guest_email,
                'guest_phone' => $purchase->guest_phone,
                'quantity' => $purchase->quantity,
                'total_amount' => $purchase->total_amount,
                'amount_paid' => $purchase->amount_paid,
                'discount_amount' => $purchase->discount_amount,
                'ticket_order_id' => $purchase->ticket_order_id,
                'payment_method' => $purchase->payment_method,
                'status' => $purchase->status,
                'purchase_date' => $purchase->purchase_date,
                'scheduled_date' => $purchase->scheduled_date,
                'scheduled_time' => $purchase->scheduled_time?->format('H:i'),
                'notes' => $purchase->notes,
                'created_at' => $purchase->created_at,
                'updated_at' => $purchase->updated_at,
                'attraction' => $purchase->attraction ? [
                    'id' => $purchase->attraction->id,
                    'name' => $purchase->attraction->name,
                    'price' => $purchase->attraction->price,
                    'pricing_type' => $purchase->attraction->pricing_type,
                ] : null,
                'customer' => $purchase->customer ? [
                    'id' => $purchase->customer->id,
                    'first_name' => $purchase->customer->first_name,
                    'last_name' => $purchase->customer->last_name,
                    'email' => $purchase->customer->email,
                ] : null,
            ],
        ], 200);
    } catch (ModelNotFoundException $e) {
        return response()->json([
            'success' => false,
            'message' => 'Purchase not found',
        ], 404);
    }
}

public function checkIn(Request $request, int $id): JsonResponse
{
    try {
        $purchase = AttractionPurchase::with(['attraction', 'customer'])
            ->findOrFail($id);

        if (!$request->user() instanceof User) {
            return response()->json([
                'success' => false,
                'message' => 'Staff sign-in is required to check in tickets.',
            ], 403);
        }

        if ($denied = $this->denyStaffElsewhere($this->purchaseLocationId($purchase), 'ticket')) {
            return $denied;
        }

        $authUser = $this->resolveAuthUser($request);

        if ($purchase->status === AttractionPurchase::STATUS_CHECKED_IN) {
            return response()->json([
                'success' => false,
                'message' => 'This ticket has already been checked in',
                'data' => $purchase,
            ], 400);
        }

        if ($purchase->status === AttractionPurchase::STATUS_CANCELLED) {
            return response()->json([
                'success' => false,
                'message' => 'This ticket has been cancelled',
                'data' => $purchase,
            ], 400);
        }

        if ($purchase->status === AttractionPurchase::STATUS_REFUNDED) {
            return response()->json([
                'success' => false,
                'message' => 'This ticket has been refunded',
                'data' => $purchase,
            ], 400);
        }

        if ($purchase->status === AttractionPurchase::STATUS_PENDING) {
            return response()->json([
                'success' => false,
                'message' => 'This ticket has not been fully paid yet. Payment must be completed before check-in.',
                'data' => $purchase,
            ], 400);
        }

        $purchase->status = AttractionPurchase::STATUS_CHECKED_IN;
        $purchase->checked_in_at = now();
        $purchase->checked_in_by = $authUser ? $authUser->id : null;
        $purchase->save();

        if ($purchase->ticket_order_id !== null && $purchase->ticketOrder) {
            app(\App\Services\TicketOrderService::class)->syncCheckInStatus($purchase->ticketOrder);
        }

        $purchase->load(['attraction', 'customer']);

        $customerName = $purchase->customer
            ? ($purchase->customer->first_name . ' ' . $purchase->customer->last_name)
            : ($purchase->guest_name ?? 'Guest');

        $locationId = $purchase->attraction ? $purchase->attraction->location_id : null;

        ActivityLog::log(
            action: 'Attraction Purchase Checked In',
            category: 'check-in',
            description: "Attraction purchase #{$purchase->id} checked in for {$customerName}",
            userId: $authUser ? $authUser->id : null,
            locationId: $locationId,
            entityType: 'attraction_purchase',
            entityId: $purchase->id,
            metadata: [
                'purchase_id' => $purchase->id,
                'customer_name' => $customerName,
                'checked_in_at' => now()->toIso8601String(),
                'checked_in_by' => $authUser ? ($authUser->name ?? $authUser->email) : 'System',
                'attraction' => $purchase->attraction ? [
                    'id' => $purchase->attraction->id,
                    'name' => $purchase->attraction->name,
                ] : null,
                'quantity' => $purchase->quantity,
                'total_amount' => $purchase->total_amount,
            ]
        );

        $waiversCheckedIn = app(\App\Services\WaiverCheckInService::class)
            ->checkInForEntity('attraction_purchase', $purchase->id, $authUser);

        return response()->json([
            'success' => true,
            'message' => 'Ticket checked in successfully',
            'waivers_checked_in' => $waiversCheckedIn,
            'data' => [
                'id' => $purchase->id,
                'attraction_id' => $purchase->attraction_id,
                'customer_id' => $purchase->customer_id,
                'guest_name' => $purchase->guest_name,
                'guest_email' => $purchase->guest_email,
                'guest_phone' => $purchase->guest_phone,
                'quantity' => $purchase->quantity,
                'total_amount' => $purchase->total_amount,
                'payment_method' => $purchase->payment_method,
                'status' => $purchase->status, // Now 'checked-in'
                'checked_in_at' => $purchase->checked_in_at,
                'checked_in_by' => $purchase->checked_in_by,
                'purchase_date' => $purchase->purchase_date,
                'notes' => $purchase->notes,
                'created_at' => $purchase->created_at,
                'updated_at' => $purchase->updated_at,
                'attraction' => $purchase->attraction ? [
                    'id' => $purchase->attraction->id,
                    'name' => $purchase->attraction->name,
                    'price' => $purchase->attraction->price,
                    'pricing_type' => $purchase->attraction->pricing_type,
                ] : null,
                'customer' => $purchase->customer ? [
                    'id' => $purchase->customer->id,
                    'first_name' => $purchase->customer->first_name,
                    'last_name' => $purchase->customer->last_name,
                    'email' => $purchase->customer->email,
                ] : null,
            ],
        ], 200);
    } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
        return response()->json([
            'success' => false,
            'message' => 'Purchase not found',
        ], 404);
    }
}

    public function bulkDelete(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'required|integer|exists:attraction_purchases,id',
        ]);

        $purchases = AttractionPurchase::with('attraction')->whereIn('id', $validated['ids'])->get();

        foreach ($purchases as $purchase) {
            if ($this->denyStaffElsewhere($this->purchaseLocationId($purchase), 'purchase')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Some of these purchases belong to another location, so nothing was deleted.',
                ], 403);
            }
        }

        $deletedCount = 0;
        $locationIds = [];

        $skippedOrderLines = 0;

        foreach ($purchases as $purchase) {
            if ($purchase->ticket_order_id !== null) {
                $skippedOrderLines++;
                continue;
            }
            if ($purchase->attraction && $purchase->attraction->location_id) {
                $locationIds[] = $purchase->attraction->location_id;
            }
            $this->reverseGiftCardFor($purchase, \App\Models\Payment::TYPE_ATTRACTION_PURCHASE, 'purchase_deleted');
            $purchase->delete();
            $deletedCount++;
        }

        $currentUser = auth()->user();
        ActivityLog::log(
            action: 'Bulk Attraction Purchases Deleted',
            category: 'delete',
            description: "{$deletedCount} attraction purchases deleted in bulk operation",
            userId: auth()->id(),
            locationId: $locationIds[0] ?? null,
            entityType: 'attraction_purchase',
            metadata: [
                'deleted_by' => [
                    'user_id' => auth()->id(),
                    'name' => $currentUser ? $currentUser->first_name . ' ' . $currentUser->last_name : null,
                    'email' => $currentUser?->email,
                ],
                'deleted_at' => now()->toIso8601String(),
                'deleted_count' => $deletedCount,
                'purchase_ids' => $validated['ids'],
                'affected_locations' => array_unique($locationIds),
            ]
        );

        return response()->json([
            'success' => true,
            'message' => $skippedOrderLines > 0
                ? "{$deletedCount} attraction purchases deleted; {$skippedOrderLines} skipped because they belong to bulk orders"
                : "{$deletedCount} attraction purchases deleted successfully",
            'data' => ['deleted_count' => $deletedCount],
        ]);
    }

    public function trashed(Request $request): JsonResponse
    {
        try {
            $query = AttractionPurchase::onlyTrashed()->with(['attraction', 'customer', 'createdBy', 'addOns']);

            $authUser = $this->resolveAuthUser($request);
            if ($authUser && in_array($authUser->role, ['location_manager', 'attendant'], true) && $authUser->location_id) {
                $query->whereHas('attraction', function ($q) use ($authUser) {
                    $q->where('location_id', $authUser->location_id);
                });
            }

            if ($request->filled('location_id')) {
                $query->byLocation($request->location_id);
            }

            if ($request->filled('search')) {
                $terms = preg_split('/\s+/', trim((string) $request->search), -1, PREG_SPLIT_NO_EMPTY);
                foreach ($terms as $term) {
                    $like = '%' . $term . '%';
                    $query->where(function ($q) use ($like, $term) {
                        $q->where('guest_name', 'like', $like)
                          ->orWhere('guest_email', 'like', $like)
                          ->orWhere('guest_phone', 'like', $like)
                          ->orWhere('transaction_id', 'like', $like)
                          ->orWhere('notes', 'like', $like)
                          ->orWhereHas('customer', function ($c) use ($like) {
                              $c->where('first_name', 'like', $like)
                                ->orWhere('last_name', 'like', $like)
                                ->orWhere('email', 'like', $like)
                                ->orWhere('phone', 'like', $like)
                                ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", [$like]);
                          })
                          ->orWhereHas('attraction', function ($a) use ($like) {
                              $a->where('name', 'like', $like);
                          });
                        if (ctype_digit($term)) {
                            $q->orWhere('id', (int) $term);
                        }
                    });
                }
            }

            $sortBy = $request->get('sort_by', 'deleted_at');
            $sortOrder = strtolower((string) $request->get('sort_order', 'desc'));
            if (!in_array($sortOrder, ['asc', 'desc'], true)) {
                $sortOrder = 'desc';
            }
            if (!in_array($sortBy, ['deleted_at', 'purchase_date', 'total_amount', 'quantity', 'status', 'created_at', 'amount_paid', 'scheduled_date', 'updated_at', 'id'])) {
                $sortBy = 'deleted_at';
            }
            $query->orderBy($sortBy, $sortOrder);

            $perPage = min($request->get('per_page', 15), 100);
            $purchases = $query->paginate($perPage);

            return response()->json([
                'success' => true,
                'data' => [
                    'purchases' => $purchases->items(),
                    'pagination' => [
                        'current_page' => $purchases->currentPage(),
                        'last_page' => $purchases->lastPage(),
                        'per_page' => $purchases->perPage(),
                        'total' => $purchases->total(),
                        'from' => $purchases->firstItem(),
                        'to' => $purchases->lastItem(),
                    ],
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching trashed attraction purchases', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch trashed attraction purchases',
                'error' => config('app.debug') ? $e->getMessage() : 'Server error',
            ], 500);
        }
    }

    public function restore(int $id): JsonResponse
    {
        if ($this->giftCardWasReversedFor(\App\Models\Payment::TYPE_ATTRACTION_PURCHASE, (int) $id)) {
            return response()->json([
                'success' => false,
                'message' => "This record's gift card was already refunded when it was cancelled. Restore is blocked - rebook it instead so the card is charged again.",
            ], 422);
        }

        $purchase = AttractionPurchase::onlyTrashed()
            ->whereIn('attraction_id', Attraction::query()->withoutGlobalScopes()->whereIn('location_id', $this->staffLocationIds(request()))->pluck('id'))
            ->findOrFail($id);
        $blockGuard = app(\App\Services\AvailabilityBlockGuard::class);
        $restoredInside = in_array($purchase->status, [AttractionPurchase::STATUS_CANCELLED, AttractionPurchase::STATUS_REFUNDED], true)
            ? collect()
            : $blockGuard->forExistingAttractionPurchase($purchase);

        if ($refusal = $blockGuard->refusal(request(), $restoredInside, 'The selected date or time is closed for this attraction. Please choose another.', 'Restoring this purchase')) {
            return $refusal;
        }

        $purchase->restore();
        $blockGuard->recordBookedInside(request(), $restoredInside, 'attraction_purchase', (int) $purchase->id, $this->blockLogDetails($purchase, ['restored' => true]));
        $purchase->load(['attraction', 'customer', 'createdBy', 'addOns']);

        $currentUser = auth()->user();
        $customerName = $purchase->customer
            ? "{$purchase->customer->first_name} {$purchase->customer->last_name}"
            : $purchase->guest_name;

        ActivityLog::log(
            action: 'Attraction Purchase Restored',
            category: 'update',
            description: "Attraction purchase restored: {$purchase->attraction->name} by {$customerName}",
            userId: auth()->id(),
            locationId: $purchase->attraction->location_id ?? null,
            entityType: 'attraction_purchase',
            entityId: $purchase->id,
            metadata: [
                'restored_by' => [
                    'user_id' => auth()->id(),
                    'name' => $currentUser ? $currentUser->first_name . ' ' . $currentUser->last_name : null,
                    'email' => $currentUser?->email,
                ],
                'restored_at' => now()->toIso8601String(),
                'purchase_details' => [
                    'purchase_id' => $purchase->id,
                    'attraction_name' => $purchase->attraction->name,
                    'quantity' => $purchase->quantity,
                    'total_amount' => $purchase->total_amount,
                ],
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Attraction purchase restored successfully',
            'data' => $purchase,
        ]);
    }

    public function forceDelete(int $id): JsonResponse
    {
        $purchase = AttractionPurchase::onlyTrashed()
            ->whereIn('attraction_id', Attraction::query()->withoutGlobalScopes()->whereIn('location_id', $this->staffLocationIds(request()))->pluck('id'))
            ->findOrFail($id);

        $attractionName = $purchase->attraction->name ?? 'Unknown';
        $purchaseId = $purchase->id;
        $locationId = $purchase->attraction->location_id ?? null;

        $this->reverseGiftCardFor($purchase, \App\Models\Payment::TYPE_ATTRACTION_PURCHASE, 'purchase_deleted');

        $purchase->forceDelete();

        $currentUser = auth()->user();
        ActivityLog::log(
            action: 'Attraction Purchase Permanently Deleted',
            category: 'delete',
            description: "Attraction purchase permanently deleted: {$attractionName}",
            userId: auth()->id(),
            locationId: $locationId,
            entityType: 'attraction_purchase',
            entityId: $purchaseId,
            metadata: [
                'deleted_by' => [
                    'user_id' => auth()->id(),
                    'name' => $currentUser ? $currentUser->first_name . ' ' . $currentUser->last_name : null,
                    'email' => $currentUser?->email,
                ],
                'deleted_at' => now()->toIso8601String(),
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Attraction purchase permanently deleted',
        ]);
    }

    public function bulkRestore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'required|integer',
        ]);

        $purchases = AttractionPurchase::onlyTrashed()
            ->whereIn('id', $validated['ids'])
            ->whereIn('attraction_id', Attraction::query()->withoutGlobalScopes()->whereIn('location_id', $this->staffLocationIds($request))->pluck('id'))
            ->get();
        $restoredCount = 0;
        $blockGuard = app(\App\Services\AvailabilityBlockGuard::class);
        $insideBlocks = $purchases
            ->reject(fn (AttractionPurchase $purchase) => in_array($purchase->status, [AttractionPurchase::STATUS_CANCELLED, AttractionPurchase::STATUS_REFUNDED], true))
            ->mapWithKeys(fn (AttractionPurchase $purchase) => [$purchase->id => $blockGuard->forExistingAttractionPurchase($purchase)])
            ->filter(fn ($blocks) => $blocks->isNotEmpty());

        if ($refusal = $blockGuard->refusal($request, $insideBlocks->flatten(1)->unique('id')->sortBy('id')->values(), 'The selected date or time is closed for this attraction. Please choose another.', 'Restoring these purchases')) {
            return $refusal;
        }

        foreach ($purchases as $purchase) {
            $purchase->restore();
            $restoredCount++;

            if ($insideBlocks->has($purchase->id)) {
                $blockGuard->recordBookedInside($request, $insideBlocks->get($purchase->id), 'attraction_purchase', (int) $purchase->id, $this->blockLogDetails($purchase, ['restored' => true]));
            }
        }

        $currentUser = auth()->user();
        ActivityLog::log(
            action: 'Bulk Attraction Purchases Restored',
            category: 'update',
            description: "{$restoredCount} attraction purchases restored in bulk operation",
            userId: auth()->id(),
            entityType: 'attraction_purchase',
            metadata: [
                'restored_by' => [
                    'user_id' => auth()->id(),
                    'name' => $currentUser ? $currentUser->first_name . ' ' . $currentUser->last_name : null,
                    'email' => $currentUser?->email,
                ],
                'restored_at' => now()->toIso8601String(),
                'restored_count' => $restoredCount,
                'purchase_ids' => $validated['ids'],
            ]
        );

        return response()->json([
            'success' => true,
            'message' => "{$restoredCount} attraction purchases restored successfully",
            'data' => ['restored_count' => $restoredCount],
        ]);
    }

    public function publicForceDelete($id): JsonResponse
    {
        Log::info('Attraction purchase public force delete request', ['id' => $id, 'ip' => request()->ip()]);

        $staff = \App\Support\StaffActor::current();

        try {
            $attractionPurchase = AttractionPurchase::withTrashed()->find($id);

            if (!$attractionPurchase) {
                return response()->json([
                    'success' => false,
                    'message' => 'Attraction purchase not found',
                ], 404);
            }

            $rollingBackOwnCheckout = ! $attractionPurchase->trashed() && \App\Support\CheckoutToken::presented(request(), 'attraction_purchase', $attractionPurchase->id);
            if ($staff && ! $rollingBackOwnCheckout && ($denied = $this->denyStaffElsewhere($this->purchaseLocationId($attractionPurchase), 'purchase'))) {
                return $denied;
            }

            if (!$attractionPurchase->trashed() && $attractionPurchase->status !== AttractionPurchase::STATUS_PENDING) {
                return response()->json([
                    'success' => false,
                    'message' => 'Only pending attraction purchases can be force deleted',
                ], 403);
            }

            if (!$staff && !\App\Support\CheckoutToken::presented(request(), 'attraction_purchase', $attractionPurchase->id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Only the checkout that made this purchase can remove it.',
                ], 403);
            }

            if ($attractionPurchase->ticket_order_id !== null) {
                return response()->json([
                    'success' => false,
                    'message' => 'This purchase belongs to an order. Roll back the order instead.',
                ], 403);
            }

            if ($attractionPurchase->payments()->whereIn('status', ['completed', 'refunded'])->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => 'This purchase has payments, so it cannot be removed this way.',
                ], 403);
            }

            $attractionName = $attractionPurchase->attraction->name ?? 'Unknown';
            $purchaseId = $attractionPurchase->id;
            $locationId = $attractionPurchase->attraction->location_id ?? null;

            $purgingTrash = $staff && $attractionPurchase->trashed();

            $this->reverseGiftCardFor($attractionPurchase, \App\Models\Payment::TYPE_ATTRACTION_PURCHASE, $purgingTrash ? 'purchase_deleted' : 'payment_error_cleanup');

            $attractionPurchase->forceDelete();

            if ($purgingTrash) {
                ActivityLog::log(
                    action: 'Attraction Purchase Permanently Deleted',
                    category: 'delete',
                    description: "Attraction purchase permanently deleted: {$attractionName}",
                    userId: $staff->id,
                    locationId: $locationId,
                    entityType: 'attraction_purchase',
                    entityId: $purchaseId,
                    metadata: [
                        'deleted_by' => [
                            'user_id' => $staff->id,
                            'name' => $staff->first_name . ' ' . $staff->last_name,
                            'email' => $staff->email,
                        ],
                        'attraction_name' => $attractionName,
                        'deleted_at' => now()->toIso8601String(),
                    ]
                );
            } else {
                ActivityLog::log(
                    action: 'Attraction Purchase Force Deleted (Payment Error)',
                    category: 'delete',
                    description: "Pending attraction purchase force deleted: {$attractionName}",
                    userId: $staff?->id,
                    locationId: $locationId,
                    entityType: 'attraction_purchase',
                    entityId: $purchaseId,
                    metadata: [
                        'reason' => 'payment_error_cleanup',
                        'attraction_name' => $attractionName,
                        'deleted_at' => now()->toIso8601String(),
                    ]
                );
            }

            Log::info('Attraction purchase force deleted successfully', ['id' => $purchaseId, 'attraction' => $attractionName]);

            return response()->json([
                'success' => true,
                'message' => 'Attraction purchase permanently deleted',
            ]);
        } catch (\Exception $e) {
            Log::error('Attraction purchase public force delete failed', [
                'id' => $id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json([
                'success' => false,
                'message' => $staff ? 'Failed to force delete attraction purchase: ' . $e->getMessage() : 'This purchase could not be removed right now.',
            ], 500);
        }
    }

    private function staffAttractionIds(): array
    {
        return Attraction::query()->withoutGlobalScopes()->whereIn('location_id', $this->staffLocationIds(request()))->pluck('id')->all();
    }

    private function purchaseLocationId(AttractionPurchase $purchase): ?int
    {
        $locationId = Attraction::query()->withoutGlobalScopes()->whereKey($purchase->attraction_id)->value('location_id');

        return $locationId !== null ? (int) $locationId : null;
    }
}


