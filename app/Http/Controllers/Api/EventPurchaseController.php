<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Traits\RecordsPageAnalytics;
use App\Http\Traits\ScopesByAuthUser;
use App\Http\Traits\LimitsListingsToRequester;
use App\Mail\EventPurchaseConfirmation;
use App\Models\ActivityLog;
use App\Models\Contact;
use App\Models\CustomerNotification;
use App\Models\EventPurchase;
use App\Models\Event;
use App\Models\EmailNotification;
use App\Models\Notification;
use App\Models\Membership;
use App\Services\DiscountService;
use App\Services\MembershipBenefitService;
use App\Services\Checkout\CheckoutPricer;
use App\Services\Checkout\CheckoutTotalGuard;
use App\Services\EmailNotificationService;
use App\Services\GmailApiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class EventPurchaseController extends Controller
{
    use \App\Http\Traits\ReversesGiftCards;
    use ScopesByAuthUser;
    use RecordsPageAnalytics;
    use LimitsListingsToRequester;

    public function index(Request $request): JsonResponse
    {
        try {
            $query = EventPurchase::with([
                'event:id,name,start_date,end_date,time_start,time_end,price',
                'customer:id,first_name,last_name,email,phone',
                'location:id,name',
                'addOns:id,name',
                'payments:' . \App\Models\Payment::listColumns('id,payable_id,payable_type,status,method,card_last_four,card_type,amount,currency,paid_at,created_at'),
            ]);

            $this->applyAuthScope($query, $request);

            // event_purchases has no direct company_id — scope through location instead
            $authUser = $this->resolveAuthUser($request);
            if ($authUser && $authUser->company_id) {
                $companyId = $authUser->company_id;
                $query->whereHas('location', function ($q) use ($companyId) {
                    $q->where('company_id', $companyId);
                });
            }

            if ($request->filled('event_id')) {
                $query->byEvent($request->event_id);
            }
            if ($request->filled('location_id')) {
                $query->byLocation($request->location_id);
            }
            if ($request->filled('status')) {
                $query->byStatus($request->status);
            }
            if ($request->filled('customer_id')) {
                $query->byCustomer($request->customer_id);
            }
            if ($request->filled('purchase_date')) {
                $query->byDate($request->purchase_date);
            }
            if ($request->filled('start_date')) {
                $query->where('purchase_date', '>=', $request->start_date);
            }
            if ($request->filled('end_date')) {
                $query->where('purchase_date', '<=', $request->end_date);
            }
            if ($request->filled('payment_method')) {
                $query->where('payment_method', $request->payment_method);
            }
            if ($request->filled('payment_status')) {
                $query->where('payment_status', $request->payment_status);
            }

            if ($request->filled('search')) {
                $terms = preg_split('/\s+/', trim((string) $request->search), -1, PREG_SPLIT_NO_EMPTY);
                foreach ($terms as $term) {
                    $like = '%' . $term . '%';
                    $query->where(function ($q) use ($like, $term) {
                        $q->where('reference_number', 'like', $like)
                          ->orWhere('guest_name', 'like', $like)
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
                          ->orWhereHas('event', function ($e) use ($like) {
                              $e->where('name', 'like', $like);
                          });
                        if (ctype_digit($term)) {
                            $q->orWhere('id', (int) $term);
                        }
                    });
                }
            }

            $sortBy = $request->get('sort_by');
            $sortOrder = strtolower((string) $request->get('sort_order', 'desc'));
            if (!in_array($sortOrder, ['asc', 'desc'], true)) {
                $sortOrder = 'desc';
            }

            if ($sortBy && in_array($sortBy, ['purchase_date', 'purchase_time', 'total_amount', 'amount_paid', 'status', 'created_at', 'updated_at', 'id'])) {
                $query->orderBy($sortBy, $sortOrder);
            } else {
                $query->orderBy('purchase_date', 'desc')
                    ->orderBy('purchase_time', 'asc');
            }

            $purchases = $query->get();

            return response()->json($purchases);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Failed to fetch event purchases', 'error' => $e->getMessage()], 500);
        }
    }

    public function store(Request $request, DiscountService $discounts): JsonResponse
    {
        try {
            $staffCaller = app(\App\Services\AddOnRuleService::class)->isStaff($request->user('sanctum'));

            $validated = $request->validate([
                'event_id' => 'required|exists:events,id',
                'customer_id' => $staffCaller ? 'nullable|exists:customers,id' : 'nullable|integer',
                'membership_id' => 'nullable|exists:memberships,id',
                'membership_applied' => 'nullable|array',
                'membership_applied.*.membership_plan_benefit_id' => 'nullable|integer',
                'membership_applied.*.benefit_type' => 'nullable|string',
                'membership_applied.*.value_mode' => 'nullable|string',
                'membership_applied.*.value_applied' => 'nullable|numeric',
                'location_id' => 'required|exists:locations,id',
                'guest_name' => 'nullable|string|max:255',
                'guest_email' => 'nullable|email|max:255',
                'guest_phone' => 'nullable|string|max:50',
                'purchase_date' => 'required|date',
                'purchase_time' => 'required|date_format:H:i',
                'quantity' => 'required|integer|min:1',
                'total_amount' => 'nullable|numeric|min:0',
                'applied_fees' => 'nullable|array',
                'applied_fees.*.fee_name' => 'required_with:applied_fees|string|max:255',
                'applied_fees.*.fee_amount' => 'required_with:applied_fees|numeric|min:0',
                'applied_fees.*.fee_application_type' => ['required_with:applied_fees', Rule::in(['additive', 'inclusive'])],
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
                'promo_id' => 'nullable|exists:promos,id',
                'gift_card_id' => 'nullable|exists:gift_cards,id',
                'promo_code' => 'nullable|string',
                'gift_card_code' => 'nullable|string',
                'amount_paid' => 'nullable|numeric|min:0',
                'discount_amount' => 'nullable|numeric|min:0',
                'payment_method' => 'nullable|in:card,in-store,paylater,authorize.net',
                'transaction_id' => 'nullable|string|max:255',
                'notes' => 'nullable|string',
                'special_requests' => 'nullable|string',
                'send_email' => 'nullable|boolean',
                'sms_consent' => 'nullable|boolean',
                'custom_fields' => 'nullable|array|max:50',
                'custom_fields.*.id' => 'required_with:custom_fields|integer|min:1',
                'custom_fields.*.value' => 'nullable|boolean',
                'add_ons' => 'nullable|array',
                'add_ons.*.add_on_id' => 'required_with:add_ons|exists:add_ons,id',
                'add_ons.*.quantity' => 'required_with:add_ons|integer|min:1',
                'add_ons.*.price_at_purchase' => 'required_with:add_ons|numeric|min:0',
                'checkout_key' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            ]);

            $checkoutKey = $validated['checkout_key'] ?? null;
            unset($validated['checkout_key']);

            $requester = $request->user('sanctum');
            $requesterIsStaff = app(\App\Services\AddOnRuleService::class)->isStaff($requester);
            if (! $requesterIsStaff) {
                $validated['customer_id'] = $requester instanceof \App\Models\Customer ? $requester->id : null;

                if ($validated['customer_id'] === null && (empty($validated['guest_name']) || empty($validated['guest_email']))) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Please enter the guest name and email.',
                        'errors' => ['guest_email' => ['Please enter the guest name and email.']],
                    ], 422);
                }
            }

            $event = Event::findOrFail($validated['event_id']);
            if (!$event->is_active) {
                return response()->json(['message' => 'This event is not currently active'], 422);
            }

            if ((int) ($validated['location_id'] ?? 0) !== (int) $event->location_id) {
                Log::warning('Event purchase location_id did not match event location; corrected to event location', [
                    'event_id' => $event->id,
                    'submitted_location_id' => $validated['location_id'] ?? null,
                    'event_location_id' => $event->location_id,
                ]);
                $validated['location_id'] = $event->location_id;
            }

            if (\App\Support\OnlineBookingGate::closedFor($request->user('sanctum'), [$event->location_id])) {
                return \App\Support\OnlineBookingGate::refusal();
            }

            if (!$event->isDateValid($validated['purchase_date'])) {
                return response()->json(['message' => 'Selected date is not available for this event'], 422);
            }

            $blockGuard = app(\App\Services\AvailabilityBlockGuard::class);
            $blockedPeriods = $blockGuard->forEvent(
                (int) $event->location_id,
                (int) $event->id,
                \Carbon\Carbon::parse($validated['purchase_date'])->toDateString(),
                $validated['purchase_time'],
                \Carbon\Carbon::parse($validated['purchase_time'])->addMinutes((int) ($event->interval_minutes ?: 60))->format('H:i')
            );
            if ($refusal = $blockGuard->refusal($request, $blockedPeriods, 'Selected time slot is not available', 'This purchase')) {
                return $refusal;
            }
            $respectDayOffs = $blockedPeriods->isEmpty();

            $availableSlots = $event->getAvailableTimeSlotsForDate($validated['purchase_date'], $respectDayOffs);
            if (!in_array($validated['purchase_time'], $availableSlots)) {
                return response()->json(['message' => 'Selected time slot is not available'], 422);
            }

            if ($event->max_tickets_per_slot !== null) {
                $remaining = $event->remainingTicketsForSlot($validated['purchase_date'], $validated['purchase_time']);

                if ((int) $validated['quantity'] > $remaining) {
                    return response()->json([
                        'success' => false,
                        'message' => $remaining === 0
                            ? 'That time just sold out. Please pick another time.'
                            : "Only {$remaining} ticket" . ($remaining === 1 ? '' : 's') . ' left for that time. Pick fewer tickets or another time.',
                    ], 422);
                }
            }

            $checkoutActor = $request->user('sanctum');
            $checkoutMembership = app(MembershipBenefitService::class)->membershipForCheckout(
                $validated['membership_id'] ?? null,
                $checkoutActor,
                isset($validated['customer_id']) ? (int) $validated['customer_id'] : null,
                (int) $event->location_id,
                'event_purchase'
            );
            if (! $checkoutMembership) {
                if (app(MembershipBenefitService::class)->refusesDroppedClaim($validated)) {
                    return response()->json(['success' => false, 'message' => MembershipBenefitService::DROPPED_CLAIM_MESSAGE], 422);
                }
                unset($validated['membership_id'], $validated['membership_applied']);
            }

            if (array_key_exists('total_amount', $validated) && $validated['total_amount'] !== null) {
                $expectation = app(CheckoutPricer::class)->forEventPurchase($validated, $event, $checkoutMembership);
                $serverExpectedTotal = (float) $expectation['expected_total'];
                $rejection = app(CheckoutTotalGuard::class)->check($expectation, (float) $validated['total_amount'], $checkoutActor, [
                    'purchase_type' => 'event_purchase',
                    'event_id' => $event->id,
                    'location_id' => $event->location_id,
                    'customer_id' => $validated['customer_id'] ?? null,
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
                    ['purchase_type' => 'event_purchase', 'event_id' => $event->id, 'location_id' => $event->location_id]
                );

                if ($trustedFees !== ($validated['applied_fees'] ?? null)) {
                    $validated['applied_fees'] = $trustedFees;
                }
            }

            $callerIsStaff = app(\App\Services\AddOnRuleService::class)->isStaff($request->user('sanctum'));

            if (! $callerIsStaff && in_array($validated['payment_method'] ?? null, ['in-store', 'card'], true)) {
                Log::warning('A checkout without a staff login asked to be recorded as paid at the venue; saved as pay later instead', [
                    'requested_payment_method' => $validated['payment_method'],
                    'event_id' => $validated['event_id'] ?? null,
                    'ip' => $request->ip(),
                ]);
                $validated['payment_method'] = 'paylater';
            }

            if (! $callerIsStaff && ($validated['payment_method'] ?? 'paylater') === 'paylater') {
                $validated['amount_paid'] = 0;
            }

            $earlierAttempt = $checkoutKey ? $this->purchaseForCheckoutKey($checkoutKey) : null;

            if ($earlierAttempt && $this->isSamePurchaseCheckout($earlierAttempt, $validated) && $this->purchaseWentThrough($earlierAttempt)) {
                Log::info('Repeat of an event checkout that already went through refused', [
                    'existing_purchase_id' => $earlierAttempt->id,
                    'checkout_key' => $checkoutKey,
                ]);

                return response()->json([
                    'success' => false,
                    'code' => 'ALREADY_PURCHASED',
                    'message' => $callerIsStaff
                        ? 'This purchase was already saved. Check it in Purchases before taking payment again.'
                        : 'This purchase already went through, so your card was not charged again. Please check your email for your tickets.',
                    'data' => $earlierAttempt->load(['event', 'customer', 'location:id,name', 'addOns']),
                    'booking_fee' => \App\Support\BookingFee::netForPayable(\App\Models\Payment::TYPE_EVENT_PURCHASE, $earlierAttempt->id),
                ], 409);
            }

            $duplicateTotal = (float) ($validated['total_amount'] ?? 0);
            $duplicateTolerance = (float) config('checkout.total_tolerance', 0.05);
            $duplicateQuery = EventPurchase::where('event_id', $validated['event_id'])
                ->where('purchase_date', $validated['purchase_date'])
                ->where('purchase_time', $validated['purchase_time'])
                ->where('quantity', $validated['quantity'])
                ->where('status', 'pending')
                ->whereNull('ticket_order_id')
                ->where('payment_method', $validated['payment_method'] ?? 'paylater')
                ->whereBetween('total_amount', [$duplicateTotal - $duplicateTolerance, $duplicateTotal + $duplicateTolerance])
                ->where(fn ($unpaid) => $unpaid->where('amount_paid', 0)->orWhereNull('amount_paid'))
                ->whereDoesntHave('payments', fn ($payments) => $payments->whereIn('status', ['completed', 'refunded']));

            if (!empty($validated['customer_id'])) {
                $duplicateQuery->where('customer_id', $validated['customer_id']);
            } else {
                $duplicateQuery->whereNull('customer_id')->where('guest_email', $validated['guest_email'] ?? null);
            }

            $requestCarriesCode = !empty($validated['gift_card_code']) || !empty($validated['gift_card_id'])
                || !empty($validated['promo_code']) || !empty($validated['promo_id']);

            $eventBuyerIdentifiable = !empty($validated['customer_id']) || trim((string) ($validated['guest_email'] ?? '')) !== '';

            if ($requestCarriesCode || !isset($validated['total_amount'])) {
                $existingPending = null;
            } elseif ($checkoutKey) {
                $existingPending = $earlierAttempt ? $duplicateQuery->whereKey($earlierAttempt->id)->first() : null;
            } else {
                $existingPending = $eventBuyerIdentifiable ? $duplicateQuery->first() : null;
            }
            if ($existingPending) {
                $existingPending->load($requesterIsStaff ? ['event', 'customer', 'location:id,name', 'addOns'] : ['event', 'location:id,name', 'addOns']);
                if (! $requesterIsStaff) {
                    $existingPending->makeHidden(['guest_name', 'guest_phone', 'guest_address', 'guest_city', 'guest_state', 'guest_zip', 'guest_country', 'customer_id', 'created_by', 'notes', 'special_requests', 'transaction_id', 'applied_discounts', 'gift_card_id', 'promo_id', 'membership_id']);
                }
                Log::info('Duplicate event purchase prevented (existing pending found)', [
                    'existing_purchase_id' => $existingPending->id,
                    'event_id' => $validated['event_id'],
                    'customer_id' => $validated['customer_id'] ?? null,
                    'guest_email' => $validated['guest_email'] ?? null,
                ]);
                $replayRequester = $request->user('sanctum');
                if ($requesterIsStaff
                    || ($earlierAttempt && (int) $earlierAttempt->id === (int) $existingPending->id)
                    || ($replayRequester instanceof \App\Models\Customer && (int) $existingPending->customer_id === (int) $replayRequester->id)) {
                    $existingPending->setAttribute('checkout_token', \App\Support\CheckoutToken::for('event_purchase', $existingPending->id));
                }

                return response()->json($existingPending, 200);
            }

            $validated['reference_number'] = 'EVT-' . strtoupper(Str::random(8));

            if (!isset($validated['payment_method'])) {
                $validated['payment_method'] = 'paylater';
            }

            $rules = app(\App\Services\AddOnRuleService::class);
            $isStaff = $rules->isStaff($request->user('sanctum'));
            $addOnLines = $rules->normalize($validated['add_ons'] ?? [], 'add_on_id', 'price_at_purchase');
            $sendEmail = $validated['send_email'] ?? true;
            $smsConsent = $validated['sms_consent'] ?? false;
            $customFieldAnswers = $validated['custom_fields'] ?? null;
            unset($validated['add_ons'], $validated['send_email'], $validated['sms_consent'], $validated['custom_fields']);
            $validated['unit_price'] = round((float) $event->price, 2);

            $serverExpectedTotal = $serverExpectedTotal ?? null;
            $purchase = DB::transaction(function () use (&$validated, $discounts, $request, $customFieldAnswers, $rules, $isStaff, $addOnLines, $serverExpectedTotal, $respectDayOffs) {
                $capEvent = Event::where('id', $validated['event_id'])->lockForUpdate()->first();

                if ($capEvent && $capEvent->max_tickets_per_slot !== null) {
                    $lockedRemaining = $capEvent->remainingTicketsForSlot($validated['purchase_date'], (string) $validated['purchase_time']);

                    if ((int) $validated['quantity'] > $lockedRemaining) {
                        throw new \RuntimeException(
                            $lockedRemaining === 0
                                ? 'That time just sold out. Please pick another time.'
                                : "Only {$lockedRemaining} ticket" . ($lockedRemaining === 1 ? '' : 's') . ' left for that time. Pick fewer tickets or another time.'
                        );
                    }
                }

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
                        'items' => [['type' => 'event', 'id' => (int) $validated['event_id']]],
                        'tracking_prefix' => 'srv:event_purchase:' . ($validated['reference_number'] ?? ''),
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
                    $validated['payment_status'] = ($validated['amount_paid'] ?? 0) >= ($validated['total_amount'] ?? 0) ? 'paid' : 'partial';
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

                if ($capEvent && $capEvent->max_bookings_per_slot !== null
                    && !in_array($validated['purchase_time'], $capEvent->getAvailableTimeSlotsForDate($validated['purchase_date'], $respectDayOffs))) {
                    throw new \RuntimeException('Selected time slot is not available');
                }

                $rules->assertQuantities($addOnLines, null, $isStaff, 'event_purchase.store');

                $created = EventPurchase::create($validated);

                if ($giftCardRedeemed > 0 && $appliedGiftCardId) {
                    $discounts->recordRedemptionForPayable((int) $appliedGiftCardId, $giftCardRedeemed, \App\Models\Payment::TYPE_EVENT_PURCHASE, (int) $created->id);
                }

                foreach ($addOnLines as $line) {
                    $created->addOns()->attach($line['id'], [
                        'quantity' => $line['quantity'],
                        'price_at_purchase' => $line['price'] ?? 0,
                    ]);
                }

                $customFields = app(\App\Services\CustomFieldService::class);
                $customFields->handle(
                    $created,
                    'event',
                    (int) $validated['event_id'],
                    $customFieldAnswers,
                    $customFields->audienceFor($request->user('sanctum')),
                );

                return $created;
            });

            $purchase->load(['event.location.company', 'customer', 'location:id,name', 'addOns']);

            $this->rememberPurchaseCheckoutKey($checkoutKey, $purchase);

            $blockGuard->recordBookedInside($request, $blockedPeriods, 'event_purchase', (int) $purchase->id, [
                'label' => 'Event purchase',
                'reference' => $purchase->reference_number ?? ('#' . $purchase->id),
                'purchase_date' => $purchase->purchase_date?->toDateString(),
                'purchase_time' => substr((string) $validated['purchase_time'], 0, 5),
                'event_id' => $purchase->event_id,
                'guest_name' => $purchase->guest_name,
            ]);

            // Create a pending waiver if a template covers this event, so the
            // confirmation can include the {{waiver_link}}. Non-fatal.
            try {
                app(\App\Services\WaiverService::class)->ensureForEventPurchase($purchase);
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Failed to create waiver for event purchase', [
                    'event_purchase_id' => $purchase->id,
                    'error' => $e->getMessage(),
                ]);
            }

            $this->recordMembershipRedemptions($purchase, $validated);

            if ($purchase->customer_id && $purchase->status === 'confirmed' && (float) ($purchase->amount_paid ?? 0) > 0) {
                CustomerNotification::create([
                    'customer_id' => $purchase->customer_id,
                    'location_id' => $purchase->location_id,
                    'type' => 'payment',
                    'priority' => 'medium',
                    'title' => 'Event Purchase Confirmed',
                    'message' => "Your purchase of {$purchase->quantity} ticket(s) for {$purchase->event->name} has been confirmed. Total: $" . number_format($purchase->total_amount, 2),
                    'status' => 'unread',
                    'action_url' => "/events/purchases/{$purchase->id}",
                    'action_text' => 'View Purchase',
                    'metadata' => [
                        'purchase_id' => $purchase->id,
                        'event_id' => $purchase->event_id,
                        'quantity' => $purchase->quantity,
                        'total_amount' => $purchase->total_amount,
                    ],
                ]);
            }

            $customerName = $purchase->customer ? "{$purchase->customer->first_name} {$purchase->customer->last_name}" : $purchase->guest_name;
            if ($purchase->status === 'confirmed' && (float) ($purchase->amount_paid ?? 0) > 0) {
                $formattedDate = \Carbon\Carbon::parse($purchase->purchase_date)->format('m-d');
                $formattedTime = \Carbon\Carbon::parse($purchase->purchase_time)->format('g:i A');
                Notification::create([
                    'location_id' => $purchase->location_id,
                    'type' => 'payment',
                    'priority' => 'medium',
                    'user_id' => \App\Support\StaffActor::id(),
                    'title' => 'New Event Purchase',
                    'message' => "{$customerName} — {$purchase->quantity}x {$purchase->event->name} on {$formattedDate} at {$formattedTime} • $" . number_format($purchase->total_amount, 2),
                    'status' => 'unread',
                    'action_url' => "/events/purchases/{$purchase->id}",
                    'action_text' => 'View Purchase',
                    'metadata' => [
                        'purchase_id' => $purchase->id,
                        'event_id' => $purchase->event_id,
                        'customer_id' => $purchase->customer_id,
                        'quantity' => $purchase->quantity,
                        'total_amount' => $purchase->total_amount,
                    ],
                ]);
            }

            if (\App\Support\StaffActor::id()) {
                ActivityLog::log(
                    action: 'Event Purchase Created',
                    category: 'create',
                    description: "Event purchase: {$purchase->quantity} x {$purchase->event->name} by {$customerName}",
                    userId: \App\Support\StaffActor::id(),
                    locationId: $purchase->location_id,
                    entityType: 'event_purchase',
                    entityId: $purchase->id,
                    metadata: [
                        'created_by' => [
                            'user_id' => \App\Support\StaffActor::id(),
                            'email' => \App\Support\StaffActor::current()?->email,
                        ],
                        'created_at' => now()->toIso8601String(),
                        'purchase_details' => [
                            'purchase_id' => $purchase->id,
                            'event_id' => $purchase->event_id,
                            'event_name' => $purchase->event->name,
                            'quantity' => $purchase->quantity,
                            'total_amount' => $purchase->total_amount,
                            'amount_paid' => $purchase->amount_paid,
                            'payment_method' => $purchase->payment_method,
                            'status' => $purchase->status,
                        ],
                        'customer_details' => [
                            'customer_id' => $purchase->customer_id,
                            'name' => $customerName,
                            'email' => $purchase->customer?->email ?? $purchase->guest_email,
                            'phone' => $purchase->customer?->phone ?? $purchase->guest_phone,
                        ],
                    ]
                );
            }

            try {
                $contactEmail = $purchase->customer?->email ?? $purchase->guest_email;
                $contactName = $purchase->customer
                    ? trim($purchase->customer->first_name . ' ' . $purchase->customer->last_name)
                    : $purchase->guest_name;
                $contactPhone = $purchase->customer?->phone ?? $purchase->guest_phone;

                if ($contactEmail && $purchase->location && $purchase->location->company_id) {
                    Contact::createOrUpdateFromSource(
                        companyId: $purchase->location->company_id,
                        data: [
                            'email' => $contactEmail,
                            'name' => $contactName,
                            'phone' => $contactPhone,
                            'sms_consent' => $smsConsent,
                        ],
                        source: 'event_purchase',
                        tags: ['event_purchase', 'customer'],
                        locationId: $purchase->location_id,
                        createdBy: \App\Support\StaffActor::id()
                    );
                }
            } catch (\Exception $e) {
                Log::warning('Failed to create contact from event purchase', [
                    'purchase_id' => $purchase->id,
                    'error' => $e->getMessage(),
                ]);
            }

            if ($sendEmail && $purchase->status === 'confirmed') {
                try {
                    app(EmailNotificationService::class)
                        ->triggerEventNotification($purchase, EmailNotification::TRIGGER_EVENT_CONFIRMED);
                } catch (\Exception $e) {
                    Log::warning('Failed to send event purchase confirmation notification', [
                        'purchase_id' => $purchase->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            $this->recordConversion('event_purchase_completed', $purchase, (float) ($purchase->total_amount ?? 0));

            $purchase->setAttribute('checkout_token', \App\Support\CheckoutToken::for('event_purchase', $purchase->id));

            return response()->json($purchase, 201);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['message' => 'Validation failed', 'errors' => $e->errors()], 422);
        } catch (\Illuminate\Database\QueryException $e) {
            Log::error('Event purchase save failed', ['error' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => 'We could not save this right now. Please try again.'], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            Log::error('Event purchase creation failed', ['error' => $e->getMessage()]);
            return response()->json(['message' => 'Failed to create event purchase. Please try again.'], 500);
        }
    }

    private function purchaseForCheckoutKey(string $checkoutKey): ?EventPurchase
    {
        try {
            $purchaseId = Cache::get('event-checkout:' . $checkoutKey);
        } catch (\Throwable $e) {
            Log::warning('Checkout key lookup failed', ['error' => $e->getMessage()]);

            return null;
        }

        return $purchaseId ? EventPurchase::find($purchaseId) : null;
    }

    private function rememberPurchaseCheckoutKey(?string $checkoutKey, EventPurchase $purchase): void
    {
        if (! $checkoutKey) {
            return;
        }

        try {
            Cache::put('event-checkout:' . $checkoutKey, $purchase->id, now()->addDay());
        } catch (\Throwable $e) {
            Log::warning('Checkout key could not be remembered', ['purchase_id' => $purchase->id, 'error' => $e->getMessage()]);
        }
    }

    private function isSamePurchaseCheckout(EventPurchase $earlier, array $validated): bool
    {
        return (int) $earlier->event_id === (int) $validated['event_id']
            && (int) ($earlier->customer_id ?? 0) === (int) ($validated['customer_id'] ?? 0)
            && strcasecmp(trim((string) $earlier->guest_email), trim((string) ($validated['guest_email'] ?? ''))) === 0;
    }

    private function purchaseWentThrough(EventPurchase $purchase): bool
    {
        if (in_array((string) $purchase->status, ['cancelled', 'refunded'], true)) {
            return false;
        }

        return in_array((string) $purchase->status, ['confirmed', 'checked-in', 'completed'], true)
            || \App\Models\Payment::where('payable_type', \App\Models\Payment::TYPE_EVENT_PURCHASE)
                ->where('payable_id', $purchase->id)
                ->whereIn('status', ['completed', 'refunded'])
                ->exists();
    }

    private function recordMembershipRedemptions(EventPurchase $purchase, array $validated): void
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
                    $purchase,
                    $validated['membership_applied'],
                    $purchase->location_id,
                    \App\Support\StaffActor::id()
                );
                return;
            }

            $qty       = max(1, (int) ($purchase->quantity ?? 1));
            $unitPrice = $qty > 0 ? (float) $purchase->total_amount / $qty : (float) $purchase->total_amount;

            $quote = app(MembershipBenefitService::class)->quote($membership, $purchase->location_id, [[
                'type'       => 'event',
                'id'         => $purchase->event_id,
                'unit_price' => $unitPrice,
                'quantity'   => $qty,
            ]]);

            if (! empty($quote['applied'])) {
                app(MembershipBenefitService::class)->recordPurchaseRedemptions(
                    $membership,
                    $purchase,
                    $quote['applied'],
                    $purchase->location_id,
                    \App\Support\StaffActor::id()
                );
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to record membership redemptions for event purchase', [
                'purchase_id' => $purchase->id,
                'error'       => $e->getMessage(),
            ]);
        }
    }

    public function show(EventPurchase $eventPurchase): JsonResponse
    {
        if ($denied = $this->denyStaffElsewhere($eventPurchase->location_id, 'purchase')) {
            return $denied;
        }

        return response()->json(
            $eventPurchase->load(['event', 'customer', 'location:id,name', 'addOns', 'customFieldResponses', 'payments'])
        );
    }

    public function specialQuote(Request $request, EventPurchase $eventPurchase): JsonResponse
    {
        if ($denied = $this->denyStaffElsewhere($eventPurchase->location_id, 'purchase')) {
            return $denied;
        }

        $validated = $request->validate([
            'quantity' => 'sometimes|integer|min:1',
            'purchase_date' => 'sometimes|date',
            'purchase_time' => ['sometimes', 'nullable', 'regex:/^\d{1,2}:\d{2}(:\d{2})?$/'],
        ]);

        $quote = app(\App\Services\Checkout\PurchaseSpecialRepricer::class)->forEventPurchase($eventPurchase, $validated);

        if (! $quote) {
            return response()->json(['success' => false, 'message' => 'This purchase has no event date to price.'], 422);
        }

        return response()->json(['success' => true, 'data' => $quote]);
    }

    public function update(Request $request, EventPurchase $eventPurchase): JsonResponse
    {
        if ($denied = $this->denyForeignRecord($eventPurchase, 'purchase')) {
            return $denied;
        }

        try {
            $validated = $request->validate([
                'guest_name' => 'nullable|string|max:255',
                'guest_email' => 'nullable|email|max:255',
                'guest_phone' => 'nullable|string|max:50',
                'purchase_date' => 'sometimes|date',
                'purchase_time' => 'sometimes|date_format:H:i',
                'quantity' => 'sometimes|integer|min:1',
                'total_amount' => 'nullable|numeric|min:0',
                'applied_fees' => 'nullable|array',
                'applied_fees.*.fee_name' => 'required_with:applied_fees|string|max:255',
                'applied_fees.*.fee_amount' => 'required_with:applied_fees|numeric|min:0',
                'applied_fees.*.fee_application_type' => ['required_with:applied_fees', Rule::in(['additive', 'inclusive'])],
                'applied_fees.*.fee_support_id' => 'sometimes|nullable|integer',
                'amount_paid' => 'nullable|numeric|min:0',
                'discount_amount' => 'nullable|numeric|min:0',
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
                'payment_method' => 'nullable|in:card,in-store,paylater,authorize.net',
                'payment_status' => 'in:paid,partial,pending',
                'status' => 'in:pending,confirmed,checked-in,completed,cancelled',
                'notes' => 'nullable|string',
                'special_requests' => 'nullable|string',
                'add_ons' => 'nullable|array',
                'add_ons.*.add_on_id' => 'required_with:add_ons|exists:add_ons,id',
                'add_ons.*.quantity' => 'required_with:add_ons|integer|min:1',
                'add_ons.*.price_at_purchase' => 'required_with:add_ons|numeric|min:0',
            ]);

            $slotTouched = array_intersect(array_keys($validated), ['quantity', 'purchase_date', 'purchase_time']) !== []
                || (isset($validated['status']) && $eventPurchase->status === 'cancelled' && $validated['status'] !== 'cancelled');

            $blockGuard = app(\App\Services\AvailabilityBlockGuard::class);
            $blockedPeriods = collect();

            if ($slotTouched && ($validated['status'] ?? $eventPurchase->status) !== 'cancelled') {
                $closureEvent = Event::find($eventPurchase->event_id);
                $closureDate = isset($validated['purchase_date'])
                    ? \Carbon\Carbon::parse($validated['purchase_date'])->toDateString()
                    : $eventPurchase->purchase_date?->toDateString();
                $closureTime = isset($validated['purchase_time'])
                    ? substr((string) $validated['purchase_time'], 0, 5)
                    : $eventPurchase->purchase_time?->format('H:i');
                $movesIntoNewSlot = $closureDate !== $eventPurchase->purchase_date?->toDateString()
                    || $closureTime !== $eventPurchase->purchase_time?->format('H:i')
                    || $eventPurchase->status === 'cancelled';

                if ($movesIntoNewSlot && $closureEvent && $closureDate && \Carbon\Carbon::parse($closureDate)->gte(\Carbon\Carbon::today())) {
                    $closureTime = \App\Services\AvailabilityBlockGuard::eventSlotTime($closureEvent, $closureTime);
                    $closureInterval = (int) ($closureEvent->interval_minutes ?: 60);
                    $blockedPeriods = $blockGuard->forEvent(
                        (int) $closureEvent->location_id,
                        (int) $closureEvent->id,
                        $closureDate,
                        $closureTime,
                        $closureTime ? \Carbon\Carbon::parse($closureTime)->addMinutes($closureInterval)->format('H:i') : null
                    );

                    if ($refusal = $blockGuard->refusal($request, $blockedPeriods, 'The selected date or time is closed for this event. Please choose another.', 'This change')) {
                        return $refusal;
                    }
                }

                $targetEvent = $closureEvent;

                if ($targetEvent && $targetEvent->max_tickets_per_slot !== null) {
                    $slotDate = isset($validated['purchase_date']) ? \Carbon\Carbon::parse($validated['purchase_date'])->toDateString() : $eventPurchase->purchase_date?->toDateString();
                    $slotTime = isset($validated['purchase_time']) ? substr((string) $validated['purchase_time'], 0, 5) : $eventPurchase->purchase_time?->format('H:i');

                    if (!$slotDate || !$slotTime) {
                        return response()->json(['success' => false, 'message' => "Please set a date and time for {$targetEvent->name}."], 422);
                    }

                    $takenByOthers = (int) $targetEvent->eventPurchases()
                        ->where('purchase_date', $slotDate)
                        ->whereNotIn('status', ['cancelled'])
                        ->where('id', '!=', $eventPurchase->id)
                        ->whereRaw("TIME_FORMAT(purchase_time, '%H:%i') = ?", [$slotTime])
                        ->sum('quantity');
                    $remaining = max(0, $targetEvent->max_tickets_per_slot - $takenByOthers);
                    $wanted = (int) ($validated['quantity'] ?? $eventPurchase->quantity);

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

            if ($eventPurchase->ticket_order_id !== null) {
                $orderLineSafe = ['purchase_date', 'purchase_time', 'notes', 'special_requests'];
                $blocked = collect($validated)->keys()->reject(fn ($key) => in_array($key, $orderLineSafe, true));

                if ($blocked->isNotEmpty()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'This purchase is line ' . $eventPurchase->line_position . ' of order ' . $eventPurchase->ticketOrder?->reference_number . '. Only the visit schedule, notes and special requests can change here — manage everything else on the order.',
                    ], 422);
                }
            }

            if ($slotTouched && ($validated['status'] ?? $eventPurchase->status) !== 'cancelled') {
                $bookingCapEvent = Event::find($eventPurchase->event_id);

                if ($bookingCapEvent && $bookingCapEvent->max_bookings_per_slot !== null) {
                    $slotDate = isset($validated['purchase_date']) ? \Carbon\Carbon::parse($validated['purchase_date'])->toDateString() : $eventPurchase->purchase_date?->toDateString();
                    $slotTime = isset($validated['purchase_time']) ? substr((string) $validated['purchase_time'], 0, 5) : $eventPurchase->purchase_time?->format('H:i');

                    if ($slotDate && $slotTime) {
                        $otherBookings = (int) $bookingCapEvent->eventPurchases()
                            ->where('purchase_date', $slotDate)
                            ->whereNotIn('status', ['cancelled'])
                            ->where('id', '!=', $eventPurchase->id)
                            ->whereRaw("TIME_FORMAT(purchase_time, '%H:%i') = ?", [$slotTime])
                            ->count();

                        if ($otherBookings >= (int) $bookingCapEvent->max_bookings_per_slot) {
                            if ((string) config('booking_rules.capacity', 'log') === 'enforce') {
                                return response()->json(['success' => false, 'message' => 'That time slot already has the maximum number of bookings.'], 422);
                            }

                            Log::warning('Event update bookings-per-slot (log-only)', ['purchase_id' => $eventPurchase->id, 'event_id' => $bookingCapEvent->id, 'date' => $slotDate, 'time' => $slotTime, 'others' => $otherBookings]);
                        }
                    }
                }
            }

            $rules = app(\App\Services\AddOnRuleService::class);
            $addOnLines = array_key_exists('add_ons', $validated) && $validated['add_ons'] !== null
                ? $rules->normalize($validated['add_ons'], 'add_on_id', 'price_at_purchase')
                : null;

            if ($addOnLines !== null) {
                $rules->assertQuantities($addOnLines, null, $rules->isStaff($request->user('sanctum')), 'event_purchase.update');
            }

            $addOns = $addOnLines === null ? null : array_map(fn ($line) => [
                'add_on_id' => $line['id'],
                'quantity' => $line['quantity'],
                'price_at_purchase' => $line['price'] ?? 0,
            ], $addOnLines);
            unset($validated['add_ons']);

            $visitMoved = (isset($validated['purchase_date'])
                    && \Carbon\Carbon::parse($validated['purchase_date'])->toDateString() !== $eventPurchase->purchase_date?->toDateString())
                || (isset($validated['purchase_time'])
                    && \App\Models\SpecialPricing::normalizeTime($validated['purchase_time']) !== \App\Models\SpecialPricing::normalizeTime($eventPurchase->purchase_time));

            if ($visitMoved
                && $eventPurchase->ticket_order_id === null
                && ! $request->has('total_amount')
                && ! $request->has('discount_amount')
                && ! $request->has('applied_discounts')
                && ! isset($validated['quantity'])) {
                $respecial = app(\App\Services\Checkout\PurchaseSpecialRepricer::class)->forEventPurchase($eventPurchase, [
                    'purchase_date' => $validated['purchase_date'] ?? $eventPurchase->purchase_date?->toDateString(),
                    'purchase_time' => $validated['purchase_time'] ?? $eventPurchase->purchase_time?->format('H:i'),
                ]);

                if ($respecial && $respecial['changed']) {
                    $validated['applied_discounts'] = $respecial['applied_discounts'];
                    $validated['discount_amount'] = $respecial['discount_amount'];
                    $validated['total_amount'] = $respecial['total_amount'];
                }
            }

            if (in_array($eventPurchase->payment_status, ['refunded', 'voided'], true)
                && isset($validated['payment_status'])
                && ! in_array($validated['payment_status'], ['refunded', 'voided'], true)) {
                unset($validated['payment_status']);
            }

            $finalTotal = isset($validated['total_amount']) ? (float) $validated['total_amount'] : (float) $eventPurchase->total_amount;
            $finalPaid = isset($validated['amount_paid']) ? (float) $validated['amount_paid'] : (float) $eventPurchase->amount_paid;
            $moneyMoved = abs($finalTotal - (float) $eventPurchase->total_amount) > 0.005
                || abs($finalPaid - (float) $eventPurchase->amount_paid) > 0.005;

            if ($moneyMoved && (! isset($validated['payment_status']) || $validated['payment_status'] === $eventPurchase->payment_status)) {
                $validated['payment_status'] = app(\App\Services\Checkout\BookingRepricer::class)->derive(
                    $finalPaid,
                    $finalTotal,
                    $eventPurchase->payment_status
                );
            }

            $originalDate = optional($eventPurchase->purchase_date)->format('Y-m-d');
            $originalTime = $eventPurchase->purchase_time;
            $originalStatus = $eventPurchase->status;
            $previousBooker = \App\Services\VisitFollowUpService::bookerIdentity($eventPurchase);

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

            $eventPurchase->update($validated);

            $newDate = optional($eventPurchase->fresh()->purchase_date)->format('Y-m-d');
            $dateChanged = (array_key_exists('purchase_date', $validated) && $newDate !== $originalDate)
                || (array_key_exists('purchase_time', $validated) && (string) $eventPurchase->purchase_time !== (string) $originalTime);
            $nowCancelled = ($validated['status'] ?? null) === 'cancelled' && $originalStatus !== 'cancelled';

            try {
                $service = app(EmailNotificationService::class);
                if ($nowCancelled) {
                    $service->triggerEventNotification($eventPurchase, EmailNotification::TRIGGER_EVENT_CANCELLED);
                } elseif ($dateChanged) {
                    $service->triggerEventNotification($eventPurchase, EmailNotification::TRIGGER_EVENT_RESCHEDULED);
                }
            } catch (\Exception $e) {
                Log::warning('Failed to send event update notification', [
                    'purchase_id' => $eventPurchase->id,
                    'error' => $e->getMessage(),
                ]);
            }

            if ($addOns !== null) {
                $syncData = [];
                foreach ($addOns as $addOn) {
                    $syncData[$addOn['add_on_id']] = [
                        'quantity' => $addOn['quantity'],
                        'price_at_purchase' => $addOn['price_at_purchase'],
                    ];
                }
                $eventPurchase->addOns()->sync($syncData);
            }

            $saved = $eventPurchase->fresh();

            $blockGuard->recordBookedInside($request, $blockedPeriods, 'event_purchase', (int) $eventPurchase->id, [
                'label' => 'Event purchase',
                'reference' => $saved?->reference_number ?? ('#' . $eventPurchase->id),
                'purchase_date' => $saved?->purchase_date?->toDateString(),
                'purchase_time' => $saved?->purchase_time?->format('H:i'),
                'event_id' => $eventPurchase->event_id,
                'guest_name' => $saved?->guest_name,
                'moved' => true,
            ]);

            $followUp = $this->followUpAfterStatusChange($saved, $originalStatus, $request, $saved !== null && \App\Services\VisitFollowUpService::bookerIdentity($saved) !== $previousBooker);

            return response()->json(array_filter([
                'success' => true,
                'message' => 'Event purchase updated successfully',
                'data' => $eventPurchase->fresh()->load(['event:id,name', 'customer:id,first_name,last_name,email', 'location:id,name', 'addOns']),
                'follow_up' => $followUp,
            ], fn ($value) => $value !== null));
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['message' => 'Validation failed', 'errors' => $e->errors()], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Exception $e) {
            return response()->json(['message' => 'Failed to update event purchase', 'error' => $e->getMessage()], 500);
        }
    }

    public function destroy($id): JsonResponse
    {
        Log::info('Event purchase delete request received', ['id' => $id, 'ip' => request()->ip()]);

        try {
            $eventPurchase = EventPurchase::find($id);

            if (!$eventPurchase) {
                Log::warning('Event purchase delete failed: not found', ['id' => $id]);
                return response()->json([
                    'success' => false,
                    'message' => 'Event purchase not found',
                ], 404);
            }

            if ($eventPurchase->ticket_order_id !== null) {
                return response()->json([
                    'success' => false,
                    'message' => 'This purchase belongs to order ' . $eventPurchase->ticketOrder?->reference_number . ' and cannot be deleted on its own. Cancel or refund the whole order instead.',
                ], 422);
            }

            $rollingBackOwnCheckout = $eventPurchase->status === 'pending'
                && $eventPurchase->checked_in_at === null
                && ! $eventPurchase->payments()->whereIn('status', ['completed', 'refunded'])->exists()
                && \App\Support\CheckoutToken::presented(request(), 'event_purchase', $eventPurchase->id);
            if (! $rollingBackOwnCheckout && ($denied = $this->denyStaffElsewhere($eventPurchase->location_id, 'purchase'))) {
                return $denied;
            }

            if (!app(\App\Services\AddOnRuleService::class)->isStaff(request()->user('sanctum'))
                && ($eventPurchase->status !== 'pending'
                    || $eventPurchase->checked_in_at !== null
                    || $eventPurchase->payments()->whereIn('status', ['completed', 'refunded'])->exists()
                    || !\App\Support\CheckoutToken::presented(request(), 'event_purchase', $eventPurchase->id))) {
                Log::warning('Public event purchase delete refused: only an unpaid pending purchase can be rolled back', [
                    'id' => $eventPurchase->id,
                    'status' => $eventPurchase->status,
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
                if ($authUser instanceof \App\Models\User) {
                    $userId = $authUser->id;
                    $user = $authUser;
                }
            } catch (\Exception $e) {
                Log::info('Auth resolution skipped on event purchase delete', ['error' => $e->getMessage()]);
            }

            $deletedByName = $user ? "{$user->first_name} {$user->last_name}" : 'system/public';
            $eventName = $eventPurchase->event->name ?? 'Unknown';
            $purchaseId = $eventPurchase->id;
            $locationId = $eventPurchase->event->location_id ?? null;

            $this->reverseGiftCardFor($eventPurchase, \App\Models\Payment::TYPE_EVENT_PURCHASE, 'purchase_deleted');

            $deleted = $eventPurchase->delete();

            $verify = EventPurchase::withTrashed()->find($purchaseId);
            Log::info('Event purchase delete verification', [
                'id' => $purchaseId,
                'delete_returned' => $deleted,
                'deleted_at' => $verify?->deleted_at,
                'trashed' => $verify?->trashed(),
            ]);

            if (!$deleted || !$verify?->trashed()) {
                Log::warning('Event purchase soft delete did not persist, forcing via query', ['id' => $purchaseId]);
                EventPurchase::where('id', $purchaseId)->update(['deleted_at' => now()]);
            }

            ActivityLog::log(
                action: 'Event Purchase Deleted',
                category: 'delete',
                description: "Event purchase deleted: {$eventName} by {$deletedByName}",
                userId: $userId,
                locationId: $locationId,
                entityType: 'event_purchase',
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
                        'event_name' => $eventName,
                        'location_id' => $locationId,
                    ],
                ]
            );

            Log::info('Event purchase deleted successfully', ['id' => $purchaseId, 'event' => $eventName]);

            return response()->json([
                'success' => true,
                'message' => 'Event purchase deleted successfully',
            ]);
        } catch (\Exception $e) {
            Log::error('Event purchase delete failed with exception', [
                'id' => $id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json([
                'success' => false,
                'message' => \App\Support\StaffActor::current() ? 'Failed to delete event purchase: ' . $e->getMessage() : 'This purchase could not be removed right now.',
            ], 500);
        }
    }

    public function cancel(Request $request, EventPurchase $eventPurchase): JsonResponse
    {
        if ($denied = $this->denyForeignRecord($eventPurchase, 'purchase')) {
            return $denied;
        }

        if ($eventPurchase->ticket_order_id !== null) {
            return response()->json([
                'success' => false,
                'message' => 'This ticket belongs to order ' . $eventPurchase->ticketOrder?->reference_number . '. Cancel the order instead.',
            ], 422);
        }

        $wasCancelled = $eventPurchase->status === 'cancelled';
        $previousStatus = $eventPurchase->status;

        $eventPurchase->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
        ]);

        $this->followUpAfterStatusChange($eventPurchase, $previousStatus, $request);

        if (!$wasCancelled) {
            app(MembershipBenefitService::class)->reverseForRedeemable($eventPurchase, 'purchase_cancelled');
            $this->reverseGiftCardFor($eventPurchase, \App\Models\Payment::TYPE_EVENT_PURCHASE, 'purchase_cancelled');
        }

        if (!$wasCancelled) {
            try {
                app(EmailNotificationService::class)
                    ->triggerEventNotification($eventPurchase, EmailNotification::TRIGGER_EVENT_CANCELLED);
            } catch (\Exception $e) {
                Log::warning('Failed to send event cancellation notification', [
                    'purchase_id' => $eventPurchase->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $this->recordConversion(
            'event_purchase_cancelled',
            $eventPurchase,
            -1 * (float) ($eventPurchase->total_amount ?? 0),
            ['tracking_id' => 'srv:event_purchase:'.$eventPurchase->id.':cancelled']
        );

        return response()->json($eventPurchase->fresh()->load(['event:id,name', 'addOns']));
    }

    private function blockLogDetails(EventPurchase $purchase, array $extra = []): array
    {
        return [
            'label' => 'Event purchase',
            'reference' => $purchase->reference_number ?? ('#' . $purchase->id),
            'purchase_date' => $purchase->purchase_date?->toDateString(),
            'purchase_time' => $purchase->purchase_time?->format('H:i'),
            'event_id' => $purchase->event_id,
            'guest_name' => $purchase->guest_name,
        ] + $extra;
    }

    public function updateStatus(Request $request, EventPurchase $eventPurchase): JsonResponse
    {
        if ($denied = $this->denyForeignRecord($eventPurchase, 'purchase')) {
            return $denied;
        }

        if ($eventPurchase->ticket_order_id !== null) {
            return response()->json([
                'success' => false,
                'message' => 'This ticket is line ' . $eventPurchase->line_position . ' of order ' . $eventPurchase->ticketOrder?->reference_number . '. Check in, pay, cancel or refund on the order so every ticket stays in sync.',
            ], 422);
        }

        $validated = $request->validate([
            'status' => 'required|in:pending,confirmed,checked-in,completed,cancelled',
        ]);

        $updates = ['status' => $validated['status']];

        switch ($validated['status']) {
            case 'checked-in':
                $updates['checked_in_at'] = now();
                break;
            case 'completed':
                $updates['completed_at'] = now();
                break;
            case 'cancelled':
                $updates['cancelled_at'] = now();
                break;
        }

        $originalStatus = $eventPurchase->status;
        $reactivatedInside = collect();
        $blockGuard = app(\App\Services\AvailabilityBlockGuard::class);

        if ($originalStatus === 'cancelled' && $validated['status'] !== 'cancelled') {
            if ($this->giftCardWasReversedFor(\App\Models\Payment::TYPE_EVENT_PURCHASE, (int) $eventPurchase->id)) {
                return response()->json(['success' => false, 'message' => 'This record was cancelled and its gift card refunded. It cannot be reactivated - create a new one so the gift card is redeemed again.'], 422);
            }

            try {
                app(\App\Services\SlotCapacityGuard::class)->assertEventPurchaseFits($eventPurchase, 'event_purchase.updateStatus');
            } catch (\RuntimeException $e) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }

            $reactivatedInside = $blockGuard->forExistingEventPurchase($eventPurchase);

            if ($refusal = $blockGuard->refusal($request, $reactivatedInside, 'The selected date or time is closed for this event. Please choose another.', 'Reactivating this purchase')) {
                return $refusal;
            }
        }

        $eventPurchase->update($updates);
        $blockGuard->recordBookedInside($request, $reactivatedInside, 'event_purchase', (int) $eventPurchase->id, $this->blockLogDetails($eventPurchase, ['reactivated' => true]));

        if ($validated['status'] === 'cancelled') {
            app(MembershipBenefitService::class)->reverseForRedeemable($eventPurchase, 'purchase_cancelled');
            $this->reverseGiftCardFor($eventPurchase, \App\Models\Payment::TYPE_EVENT_PURCHASE, 'purchase_cancelled');
        }

        try {
            $service = app(EmailNotificationService::class);
            if ($validated['status'] === 'cancelled' && $originalStatus !== 'cancelled') {
                $service->triggerEventNotification($eventPurchase, EmailNotification::TRIGGER_EVENT_CANCELLED);
            } elseif ($validated['status'] === 'confirmed' && $originalStatus !== 'confirmed') {
                $service->triggerEventNotification($eventPurchase, EmailNotification::TRIGGER_EVENT_CONFIRMED);
            }
        } catch (\Exception $e) {
            Log::warning('Failed to send event status notification', [
                'purchase_id' => $eventPurchase->id,
                'error' => $e->getMessage(),
            ]);
        }

        if ($validated['status'] === 'checked-in' && $originalStatus !== 'checked-in') {
            try {
                app(\App\Services\WaiverCheckInService::class)
                    ->checkInForEntity('event_purchase', (int) $eventPurchase->id, $this->resolveAuthUser($request));
            } catch (\Throwable $e) {
                Log::warning('Waiver cascade failed after event purchase check-in', [
                    'event_purchase_id' => $eventPurchase->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $followUp = $this->followUpAfterStatusChange($eventPurchase->fresh(), $originalStatus, $request);
        $fresh = $eventPurchase->fresh();

        if ($fresh && $followUp !== null) {
            $fresh->setAttribute('follow_up', $followUp);
        }

        return response()->json($fresh);
    }

    private function followUpAfterRestore(EventPurchase $purchase): void
    {
        try {
            if ($purchase->status !== 'completed' || !request()->user() instanceof \App\Models\User || $this->denyForeignRecord($purchase, 'purchase') !== null) {
                return;
            }

            app(\App\Services\VisitFollowUpService::class)->visitRestored(\App\Models\VisitFollowUp::VISIT_EVENT_PURCHASE, (int) $purchase->id, request()->user());
        } catch (\Throwable $e) {
            Log::warning('Event purchase follow-up emails could not be restored', ['event_purchase_id' => $purchase->id, 'error' => $e->getMessage()]);
        }
    }

    private function followUpAfterStatusChange(?EventPurchase $purchase, ?string $previousStatus, Request $request, bool $addressChanged = false): ?array
    {
        if (!$purchase) {
            return null;
        }

        try {
            $user = $request->user();

            if (!$user instanceof \App\Models\User || $this->denyForeignRecord($purchase, 'purchase') !== null) {
                return null;
            }

            $followUps = app(\App\Services\VisitFollowUpService::class);

            if ($purchase->status === 'completed' && $previousStatus !== 'completed') {
                return $followUps->eventPurchaseCompleted($purchase, $user);
            }

            if ($previousStatus === 'completed' && $purchase->status !== 'completed') {
                $followUps->visitReopened(\App\Models\VisitFollowUp::VISIT_EVENT_PURCHASE, (int) $purchase->id, $user);
            }

            if ($previousStatus === 'completed' && $purchase->status === 'completed') {
                return $followUps->bookerChanged($purchase, $user, $addressChanged);
            }
        } catch (\Throwable $e) {
            Log::warning('Event purchase follow-up emails could not be handled', [
                'event_purchase_id' => $purchase->id,
                'error' => $e->getMessage(),
            ]);
        }

        return null;
    }

    public function verifyByReference(Request $request, string $reference): JsonResponse
    {
        if (!$request->user() instanceof \App\Models\User) {
            return response()->json([
                'success' => false,
                'message' => 'Staff sign-in is required.',
            ], 403);
        }

        $purchase = EventPurchase::with(['event:id,name', 'location:id,name'])
            ->where('reference_number', strtoupper(trim($reference)))
            ->first();

        if (!$purchase || !$this->authorizeRecordScope($purchase)) {
            return response()->json([
                'success' => false,
                'message' => 'No event ticket found for that code.',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'id' => $purchase->id,
                'reference_number' => $purchase->reference_number,
                'status' => $purchase->status,
                'checked_in_at' => $purchase->checked_in_at?->toIso8601String(),
                'guest_name' => $purchase->guest_name,
                'guest_email' => $purchase->guest_email,
                'guest_phone' => $purchase->guest_phone,
                'quantity' => $purchase->quantity,
                'purchase_date' => optional($purchase->purchase_date)->toDateString(),
                'purchase_time' => $purchase->purchase_time
                    ? \Carbon\Carbon::parse($purchase->purchase_time)->format('H:i')
                    : null,
                'total_amount' => (float) ($purchase->total_amount ?? 0),
                'amount_paid' => (float) ($purchase->amount_paid ?? 0),
                'payment_method' => $purchase->payment_method,
                'payment_status' => $purchase->payment_status,
                'notes' => $purchase->notes,
                'event_name' => $purchase->event?->name,
                'location_id' => $purchase->location_id,
                'location_name' => $purchase->location?->name,
                'ticket_order_id' => $purchase->ticket_order_id,
            ],
        ]);
    }

    public function customerPurchases(Request $request): JsonResponse
    {
        $query = EventPurchase::select([
                'id', 'reference_number', 'event_id', 'customer_id', 'location_id',
                'ticket_order_id', 'line_position',
                'guest_name', 'guest_email', 'guest_phone',
                'purchase_date', 'purchase_time',
                'quantity', 'total_amount', 'amount_paid', 'discount_amount',
                'payment_method', 'payment_status', 'status',
                'transaction_id', 'notes', 'special_requests',
                'created_at', 'updated_at'
            ])
            ->with([
                'event:id,name,description,image,start_date,end_date,time_start,time_end,price',
                'customer:id,first_name,last_name,email,phone',
                'location:id,name',
                'addOns:id,name',
                'payments:' . \App\Models\Payment::listColumns('id,payable_id,payable_type,status,method,card_last_four,card_type,amount,currency,paid_at,created_at'),
            ]);

        if ($refusal = $this->limitListingToRequester($query, $request)) {
            return $refusal;
        }

        if ($request->has('customer_id')) {
            $query->where('customer_id', $request->customer_id);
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

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('reference_number', 'like', "%{$search}%")
                  ->orWhereHas('event', function ($eventQuery) use ($search) {
                      $eventQuery->where('name', 'like', "%{$search}%");
                  })
                  ->orWhereHas('location', function ($locationQuery) use ($search) {
                      $locationQuery->where('name', 'like', "%{$search}%");
                  });
            });
        }

        $sortBy = $request->get('sort_by', 'purchase_date');
        $sortOrder = strtolower((string) $request->get('sort_order', 'desc'));
        if (!in_array($sortOrder, ['asc', 'desc'], true)) {
            $sortOrder = 'desc';
        }

        if (in_array($sortBy, ['purchase_date', 'purchase_time', 'total_amount', 'status', 'created_at'])) {
            $query->orderBy($sortBy, $sortOrder);
        }

        $perPage = min($request->get('per_page', 15), 100);
        $purchases = $query->paginate($perPage);
        \App\Support\BookingFee::attachOrderShares($purchases->items(), \App\Models\Payment::TYPE_EVENT_PURCHASE);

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

    private function sendConfirmationEmail(EventPurchase $purchase, string $recipientEmail): void
    {
        $purchase->loadMissing(['event.location.company', 'customer', 'addOns']);

        $useGmailApi = GmailApiService::enabled();

        $mailable = new EventPurchaseConfirmation($purchase);
        $emailBody = $mailable->render();
        $subject = 'Event Purchase Confirmation - ' . $purchase->reference_number;

        if ($useGmailApi) {
            $gmailService = new GmailApiService();
            $gmailService->sendTransactional($recipientEmail, $subject, $emailBody);
        } else {
            Mail::send([], [], function ($message) use ($recipientEmail, $subject, $emailBody) {
                $message->to($recipientEmail)
                    ->subject($subject)
                    ->html($emailBody);
            });
        }

        Log::info('Event purchase confirmation email sent', [
            'purchase_id' => $purchase->id,
            'email' => $recipientEmail,
        ]);
    }

    public function publicForceDelete($id): JsonResponse
    {
        Log::info('Event purchase public force delete request', ['id' => $id, 'ip' => request()->ip()]);

        $staff = \App\Support\StaffActor::current();

        try {
            $eventPurchase = EventPurchase::withTrashed()->find($id);

            if (!$eventPurchase) {
                return response()->json([
                    'success' => false,
                    'message' => 'Event purchase not found',
                ], 404);
            }

            $rollingBackOwnCheckout = ! $eventPurchase->trashed() && \App\Support\CheckoutToken::presented(request(), 'event_purchase', $eventPurchase->id);
            if ($staff && ! $rollingBackOwnCheckout && ($denied = $this->denyStaffElsewhere($eventPurchase->location_id, 'purchase'))) {
                return $denied;
            }

            if (!$eventPurchase->trashed() && $eventPurchase->status !== 'pending') {
                return response()->json([
                    'success' => false,
                    'message' => 'Only pending event purchases can be force deleted',
                ], 403);
            }

            if (!$staff && !\App\Support\CheckoutToken::presented(request(), 'event_purchase', $eventPurchase->id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Only the checkout that made this purchase can remove it.',
                ], 403);
            }

            if ($eventPurchase->ticket_order_id !== null) {
                return response()->json([
                    'success' => false,
                    'message' => 'This purchase belongs to an order. Roll back the order instead.',
                ], 403);
            }

            if ($eventPurchase->payments()->whereIn('status', ['completed', 'refunded'])->exists()) {
                return response()->json([
                    'success' => false,
                    'message' => 'This purchase has payments, so it cannot be removed this way.',
                ], 403);
            }

            $eventName = $eventPurchase->event->name ?? 'Unknown';
            $purchaseId = $eventPurchase->id;
            $locationId = $eventPurchase->event->location_id ?? null;

            $purgingTrash = $staff && $eventPurchase->trashed();

            $this->reverseGiftCardFor($eventPurchase, \App\Models\Payment::TYPE_EVENT_PURCHASE, $purgingTrash ? 'purchase_deleted' : 'payment_error_cleanup');

            $eventPurchase->forceDelete();

            if ($purgingTrash) {
                ActivityLog::log(
                    action: 'Event Purchase Permanently Deleted',
                    category: 'delete',
                    description: "Event purchase permanently deleted: {$eventName}",
                    userId: $staff->id,
                    locationId: $locationId,
                    entityType: 'event_purchase',
                    entityId: $purchaseId,
                    metadata: [
                        'deleted_by' => [
                            'user_id' => $staff->id,
                            'name' => $staff->first_name . ' ' . $staff->last_name,
                            'email' => $staff->email,
                        ],
                        'event_name' => $eventName,
                        'deleted_at' => now()->toIso8601String(),
                    ]
                );
            } else {
                ActivityLog::log(
                    action: 'Event Purchase Force Deleted (Payment Error)',
                    category: 'delete',
                    description: "Pending event purchase force deleted: {$eventName}",
                    userId: $staff?->id,
                    locationId: $locationId,
                    entityType: 'event_purchase',
                    entityId: $purchaseId,
                    metadata: [
                        'reason' => 'payment_error_cleanup',
                        'event_name' => $eventName,
                        'deleted_at' => now()->toIso8601String(),
                    ]
                );
            }

            Log::info('Event purchase force deleted successfully', ['id' => $purchaseId, 'event' => $eventName]);

            return response()->json([
                'success' => true,
                'message' => 'Event purchase permanently deleted',
            ]);
        } catch (\Exception $e) {
            Log::error('Event purchase public force delete failed', [
                'id' => $id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json([
                'success' => false,
                'message' => $staff ? 'Failed to force delete event purchase: ' . $e->getMessage() : 'This purchase could not be removed right now.',
            ], 500);
        }
    }

    public function trashed(Request $request): JsonResponse
    {
        try {
            $query = EventPurchase::onlyTrashed()->with([
                'event:id,name,start_date,end_date,time_start,time_end,price',
                'customer:id,first_name,last_name,email,phone',
                'location:id,name',
                'addOns:id,name',
            ]);

            if ($request->filled('location_id')) {
                $query->byLocation($request->location_id);
            }

            if ($request->filled('search')) {
                $terms = preg_split('/\s+/', trim((string) $request->search), -1, PREG_SPLIT_NO_EMPTY);
                foreach ($terms as $term) {
                    $like = '%' . $term . '%';
                    $query->where(function ($q) use ($like, $term) {
                        $q->where('reference_number', 'like', $like)
                          ->orWhere('guest_name', 'like', $like)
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
                          ->orWhereHas('event', function ($e) use ($like) {
                              $e->where('name', 'like', $like);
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
            if (!in_array($sortBy, ['deleted_at', 'purchase_date', 'purchase_time', 'total_amount', 'amount_paid', 'status', 'created_at', 'updated_at', 'id'])) {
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
            Log::error('Error fetching trashed event purchases', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch trashed event purchases',
            ], 500);
        }
    }

    public function restore(int $id): JsonResponse
    {
        if ($this->giftCardWasReversedFor(\App\Models\Payment::TYPE_EVENT_PURCHASE, (int) $id)) {
            return response()->json([
                'success' => false,
                'message' => "This record's gift card was already refunded when it was cancelled. Restore is blocked - rebook it instead so the card is charged again.",
            ], 422);
        }

        $purchase = EventPurchase::onlyTrashed()->whereIn('location_id', $this->staffLocationIds(request()))->findOrFail($id);
        $blockGuard = app(\App\Services\AvailabilityBlockGuard::class);
        $restoredInside = collect();

        if ($purchase->status !== 'cancelled') {
            try {
                app(\App\Services\SlotCapacityGuard::class)->assertEventPurchaseFits($purchase, 'event_purchase.restore');
            } catch (\RuntimeException $e) {
                return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
            }

            $restoredInside = $blockGuard->forExistingEventPurchase($purchase);

            if ($refusal = $blockGuard->refusal(request(), $restoredInside, 'The selected date or time is closed for this event. Please choose another.', 'Restoring this purchase')) {
                return $refusal;
            }
        }

        $purchase->restore();
        $blockGuard->recordBookedInside(request(), $restoredInside, 'event_purchase', (int) $purchase->id, $this->blockLogDetails($purchase, ['restored' => true]));
        $this->followUpAfterRestore($purchase);
        $purchase->load(['event', 'customer', 'location:id,name', 'addOns']);

        ActivityLog::log(
            action: 'Event Purchase Restored',
            category: 'update',
            description: "Event purchase {$purchase->reference_number} restored",
            userId: auth()->id(),
            locationId: $purchase->location_id,
            entityType: 'event_purchase',
            entityId: $purchase->id,
            metadata: [
                'restored_at' => now()->toIso8601String(),
                'reference_number' => $purchase->reference_number,
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Event purchase restored successfully',
            'data' => $purchase,
        ]);
    }

    public function bulkRestore(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'required|integer',
        ]);

        $purchases = EventPurchase::onlyTrashed()->whereIn('id', $validated['ids'])->whereIn('location_id', $this->staffLocationIds($request))->get();
        $restoredCount = 0;
        $blocked = [];
        $guard = app(\App\Services\SlotCapacityGuard::class);
        $blockGuard = app(\App\Services\AvailabilityBlockGuard::class);
        $insideBlocks = $purchases
            ->reject(fn (EventPurchase $purchase) => $purchase->status === 'cancelled')
            ->mapWithKeys(fn (EventPurchase $purchase) => [$purchase->id => $blockGuard->forExistingEventPurchase($purchase)])
            ->filter(fn ($blocks) => $blocks->isNotEmpty());

        if ($refusal = $blockGuard->refusal($request, $insideBlocks->flatten(1)->unique('id')->sortBy('id')->values(), 'The selected date or time is closed for this event. Please choose another.', 'Restoring these purchases')) {
            return $refusal;
        }

        foreach ($purchases as $purchase) {
            if ($purchase->status !== 'cancelled') {
                try {
                    $guard->assertEventPurchaseFits($purchase, 'event_purchase.bulkRestore');
                } catch (\RuntimeException $e) {
                    $blocked[] = ['id' => $purchase->id, 'message' => $e->getMessage()];
                    continue;
                }
            }

            $purchase->restore();

            if ($insideBlocks->has($purchase->id)) {
                $blockGuard->recordBookedInside($request, $insideBlocks->get($purchase->id), 'event_purchase', (int) $purchase->id, $this->blockLogDetails($purchase, ['restored' => true]));
            }
            $this->followUpAfterRestore($purchase);
            $restoredCount++;
        }

        ActivityLog::log(
            action: 'Bulk Event Purchases Restored',
            category: 'update',
            description: "{$restoredCount} event purchases restored in bulk",
            userId: auth()->id(),
            entityType: 'event_purchase',
            metadata: [
                'restored_at' => now()->toIso8601String(),
                'restored_count' => $restoredCount,
                'purchase_ids' => $validated['ids'],
            ]
        );

        return response()->json([
            'success' => true,
            'message' => "{$restoredCount} event purchase(s) restored successfully",
            'blocked' => $blocked,
        ]);
    }
}
