<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Contact;
use App\Models\AttractionPurchase;
use App\Models\TicketOrder;
use App\Models\Notification;
use App\Models\Payment;
use App\Services\EmailNotificationService;
use App\Services\PurchaseCompletionService;
use App\Services\PushNotificationService;
use App\Services\TicketOrderService;
use App\Services\WaiverService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Throwable;

class TicketOrderController extends Controller
{
    use \App\Http\Traits\ReversesGiftCards;
    use \App\Http\Traits\ScopesByAuthUser;
    use \App\Http\Traits\LimitsListingsToRequester;

    public function __construct(private TicketOrderService $orders)
    {
    }

    private function cartRules(): array
    {
        return [
            'items' => 'required|array|min:1|max:50',
            'items.*.type' => ['required', Rule::in(['attraction', 'event'])],
            'items.*.id' => 'required|integer|min:1',
            'items.*.quantity' => 'required|integer|min:1|max:500',
            'items.*.scheduled_date' => 'nullable|date',
            'items.*.scheduled_time' => ['nullable', 'regex:/^\d{2}:\d{2}(:\d{2})?$/'],
            'items.*.add_ons' => 'nullable|array|max:20',
            'items.*.add_ons.*.id' => 'required_with:items.*.add_ons|integer|min:1',
            'items.*.add_ons.*.quantity' => 'required_with:items.*.add_ons|integer|min:1|max:100',
        ];
    }

    public function quote(Request $request): JsonResponse
    {
        $validated = $request->validate($this->cartRules());

        $this->orders->allowBlockedPeriods(
            ! $request->boolean('respect_blocked_periods')
            && app(\App\Services\AvailabilityBlockGuard::class)->isStaff($request)
        );

        try {
            $quote = $this->orders->quote($validated['items']);
            $quote['payment_fees_apply'] = ! app(\App\Services\AddOnRuleService::class)->isStaff($request->user('sanctum'))
                && collect($quote['lines'])->contains(fn (array $line) => ! empty($line['payment_fees']));

            return response()->json(['success' => true, 'data' => $quote, 'payment_fees_apply' => $quote['payment_fees_apply']]);
        } catch (\Illuminate\Database\QueryException $e) {
            Log::error('Order quote failed on the database', ['error' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => 'We could not save this right now. Please try again.'], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            Log::error('Order quote failed', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'We could not price this order. Please try again.'], 422);
        }
    }

    public function store(Request $request): JsonResponse
    {
        $staffCaller = app(\App\Services\AddOnRuleService::class)->isStaff($request->user('sanctum'));

        $validated = $request->validate($this->cartRules() + [
            'customer_id' => $staffCaller ? 'nullable|integer|exists:customers,id' : 'nullable|integer',
            'membership_id' => $staffCaller ? 'nullable|integer|exists:memberships,id' : 'nullable|integer',
            'guest_name' => 'nullable|string|max:255',
            'guest_email' => 'nullable|email|max:255',
            'guest_phone' => 'nullable|string|max:50',
            'guest_address' => 'nullable|string|max:255',
            'guest_city' => 'nullable|string|max:100',
            'guest_state' => 'nullable|string|max:50',
            'guest_zip' => 'nullable|string|max:20',
            'guest_country' => 'nullable|string|max:100',
            'payment_method' => ['nullable', Rule::in(['card', 'in-store', 'paylater', 'authorize.net'])],
            'gift_card_code' => 'nullable|string|max:64',
            'sms_consent' => 'nullable|boolean',
            'custom_fields' => 'nullable|array|max:50',
            'custom_fields.*.id' => 'required_with:custom_fields|integer|min:1',
            'custom_fields.*.value' => 'nullable|boolean',
            'notes' => 'nullable|string|max:2000',
            'checkout_key' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
        ]);

        $checkoutKey = $validated['checkout_key'] ?? null;
        unset($validated['checkout_key']);

        $staff = $request->user('sanctum');
        $method = $validated['payment_method'] ?? 'authorize.net';
        $callerIsStaff = app(\App\Services\AddOnRuleService::class)->isStaff($staff);

        if (!$callerIsStaff) {
            $validated['customer_id'] = $staff instanceof \App\Models\Customer ? $staff->id : null;
            $validated['membership_id'] = null;
        }

        if (empty($validated['customer_id']) && empty($validated['guest_name']) && empty($validated['guest_email'])) {
            return response()->json([
                'success' => false,
                'message' => 'We need a name or an email to attach this order to.',
            ], 422);
        }

        if (!$callerIsStaff && $method !== 'authorize.net') {
            return response()->json([
                'success' => false,
                'message' => 'Online orders are paid by card.',
            ], 422);
        }

        $earlierOrder = $checkoutKey ? $this->orderForCheckoutKey($checkoutKey) : null;

        if ($earlierOrder && $this->isSameOrderCheckout($earlierOrder, $validated) && $this->orderWentThrough($earlierOrder)) {
            Log::info('Repeat of a cart checkout that already went through refused', [
                'existing_order_id' => $earlierOrder->id,
                'checkout_key' => $checkoutKey,
            ]);

            return response()->json([
                'success' => false,
                'code' => 'ALREADY_PURCHASED',
                'message' => $callerIsStaff
                    ? 'This order was already saved. Check it in Orders before taking payment again.'
                    : 'This order already went through, so your card was not charged again. Please check your email for your tickets.',
                'data' => $this->present($earlierOrder->load(['attractionPurchases.attraction', 'attractionPurchases.addOns', 'eventPurchases.event', 'eventPurchases.addOns', 'location'])),
                'booking_fee' => \App\Support\BookingFee::netForPayable(\App\Models\Payment::TYPE_TICKET_ORDER, $earlierOrder->id),
            ], 409);
        }

        if (\App\Support\OnlineBookingGate::closedFor($staff, \App\Support\OnlineBookingGate::cartLocationIds($validated['items']))) {
            return \App\Support\OnlineBookingGate::refusal();
        }

        $blockGuard = app(\App\Services\AvailabilityBlockGuard::class);
        $blockedPeriods = $callerIsStaff ? $this->blockedPeriodsFor($validated['items'], $blockGuard) : collect();

        if ($refusal = $blockGuard->refusal($request, $blockedPeriods, 'A time in this order is closed. Please choose another.', 'This order')) {
            return $refusal;
        }

        $this->orders->allowBlockedPeriods($blockedPeriods->isNotEmpty());

        try {
            // Resolved before the order exists so a missing required answer stops the
            // purchase instead of leaving an order that has to be cleaned up.
            $customFields = app(\App\Services\CustomFieldService::class);
            $orderFields = $customFields->applicableForMany(
                $validated['items'],
                $customFields->audienceFor($staff),
            );

            $orderAnswers = $customFields->normalizeAnswers($validated['custom_fields'] ?? null);
            $customFields->assertRequired($orderFields, $orderAnswers);

            $order = $this->orders->create($validated['items'], [
                'customer_id' => $validated['customer_id'] ?? null,
                'membership_id' => $validated['membership_id'] ?? null,
                'created_by' => $callerIsStaff ? $staff->id : null,
                'guest_name' => $validated['guest_name'] ?? null,
                'guest_email' => $validated['guest_email'] ?? null,
                'guest_phone' => $validated['guest_phone'] ?? null,
                'guest_address' => $validated['guest_address'] ?? null,
                'guest_city' => $validated['guest_city'] ?? null,
                'guest_state' => $validated['guest_state'] ?? null,
                'guest_zip' => $validated['guest_zip'] ?? null,
                'guest_country' => $validated['guest_country'] ?? null,
                'payment_method' => $method,
                'gift_card_code' => $validated['gift_card_code'] ?? null,
                'notes' => $validated['notes'] ?? null,
            ]);

            if ($orderFields->isNotEmpty()) {
                $customFields->saveFor($order, $orderFields, $orderAnswers);
            }

            $lineInput = array_key_exists('sms_consent', $validated) && $validated['sms_consent'] !== null
                ? ['sms_consent' => (bool) $validated['sms_consent']]
                : [];

            app()->terminating(function () use ($order, $lineInput) {
                try {
                    $this->notify($order->fresh(['attractionPurchases.attraction', 'eventPurchases.event', 'location', 'customer']), $lineInput);
                } catch (Throwable $e) {
                    Log::error('Order post-create notify failed', ['order_id' => $order->id, 'error' => $e->getMessage()]);
                }
            });

            $this->rememberOrderCheckoutKey($checkoutKey, $order);

            $blockGuard->recordBookedInside($request, $blockedPeriods, 'ticket_order', (int) $order->id, [
                'label' => 'Order',
                'reference' => $order->reference_number,
                'guest_name' => $order->guest_name,
                'items' => collect($validated['items'])->map(fn (array $item) => [
                    'type' => $item['type'],
                    'id' => (int) $item['id'],
                    'scheduled_date' => $item['scheduled_date'] ?? null,
                    'scheduled_time' => $item['scheduled_time'] ?? null,
                ])->all(),
            ]);

            $qrToken = $this->checkoutToken($order);

            return response()->json([
                'success' => true,
                'qr_token' => $qrToken,
                'data' => $this->present($order->load(['attractionPurchases.attraction', 'attractionPurchases.addOns', 'eventPurchases.event', 'eventPurchases.addOns', 'location'])),
            ], 201);
        } catch (\Illuminate\Database\QueryException $e) {
            Log::error('Ticket order save failed', ['error' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => 'We could not save this right now. Please try again.'], 422);
        } catch (\RuntimeException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (Throwable $e) {
            Log::error('Ticket order creation failed', [
                'error' => $e->getMessage(),
                'exception' => get_class($e),
                'at' => $e->getFile() . ':' . $e->getLine(),
            ]);

            return response()->json(['success' => false, 'message' => 'We could not create this order. Please try again.'], 422);
        }
    }

    private function blockedPeriodsFor(array $items, \App\Services\AvailabilityBlockGuard $blockGuard): \Illuminate\Support\Collection
    {
        $blocks = collect();

        foreach ($items as $item) {
            $time = ! empty($item['scheduled_time']) ? substr((string) $item['scheduled_time'], 0, 5) : null;

            if ($item['type'] === 'attraction') {
                $attraction = \App\Models\Attraction::find($item['id']);

                if ($attraction && $attraction->location_id && ! empty($item['scheduled_date']) && $time) {
                    $blocks = $blocks->merge($blockGuard->forAttraction(
                        (int) $attraction->location_id,
                        (int) $attraction->id,
                        \Carbon\Carbon::parse($item['scheduled_date'])->toDateString(),
                        $time
                    ));
                }

                continue;
            }

            $event = \App\Models\Event::find($item['id']);

            if (! $event || ! $event->location_id) {
                continue;
            }

            $date = ! empty($item['scheduled_date']) ? $item['scheduled_date'] : $event->start_date;

            if (! $date) {
                continue;
            }

            $blocks = $blocks->merge($blockGuard->forEvent(
                (int) $event->location_id,
                (int) $event->id,
                \Carbon\Carbon::parse($date)->toDateString(),
                $time,
                $time ? \Carbon\Carbon::parse($time)->addMinutes((int) ($event->interval_minutes ?: 60))->format('H:i') : null
            ));
        }

        return $blocks->unique('id')->values();
    }

    private function orderForCheckoutKey(string $checkoutKey): ?TicketOrder
    {
        try {
            $orderId = Cache::get('order-checkout:' . $checkoutKey);
        } catch (Throwable $e) {
            Log::warning('Checkout key lookup failed', ['error' => $e->getMessage()]);

            return null;
        }

        return $orderId ? TicketOrder::find($orderId) : null;
    }

    private function rememberOrderCheckoutKey(?string $checkoutKey, TicketOrder $order): void
    {
        if (! $checkoutKey) {
            return;
        }

        try {
            Cache::put('order-checkout:' . $checkoutKey, $order->id, now()->addDay());
        } catch (Throwable $e) {
            Log::warning('Checkout key could not be remembered', ['order_id' => $order->id, 'error' => $e->getMessage()]);
        }
    }

    private function isSameOrderCheckout(TicketOrder $earlier, array $validated): bool
    {
        return (int) ($earlier->customer_id ?? 0) === (int) ($validated['customer_id'] ?? 0)
            && strcasecmp(trim((string) $earlier->guest_email), trim((string) ($validated['guest_email'] ?? ''))) === 0;
    }

    private function orderWentThrough(TicketOrder $order): bool
    {
        if (in_array($order->status, [TicketOrder::STATUS_CANCELLED, TicketOrder::STATUS_REFUNDED], true)) {
            return false;
        }

        return (float) $order->amount_paid > 0
            || in_array($order->status, [TicketOrder::STATUS_CONFIRMED, TicketOrder::STATUS_CHECKED_IN], true)
            || \App\Models\Payment::where('payable_type', \App\Models\Payment::TYPE_TICKET_ORDER)
                ->where('payable_id', $order->id)
                ->whereIn('status', ['completed', 'refunded'])
                ->exists();
    }

    public function index(Request $request): JsonResponse
    {
        $query = TicketOrder::query()
            ->withoutHeavyColumns()
            ->with(['location', 'customer', 'attractionPurchases.attraction', 'attractionPurchases.addOns', 'eventPurchases.event', 'eventPurchases.addOns', 'payments:' . \App\Models\Payment::listColumns('id,payable_id,payable_type,status,method,card_last_four,card_type,amount,currency,paid_at,created_at')]);

        if ($refusal = $this->limitListingToRequester($query, $request)) {
            return $refusal;
        }

        $this->applyAuthScope($query, $request);

        if ($locationId = $request->input('location_id')) {
            $query->where('location_id', $locationId);
        }

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        if ($search = $request->input('search')) {
            $like = '%' . $search . '%';
            $query->where(function ($q) use ($like) {
                $q->where('reference_number', 'like', $like)
                    ->orWhere('guest_name', 'like', $like)
                    ->orWhere('guest_email', 'like', $like)
                    ->orWhere('guest_phone', 'like', $like)
                    ->orWhere('transaction_id', 'like', $like);
            });
        }

        if ($from = $request->input('start_date')) {
            $query->where('purchase_date', '>=', $from);
        }

        if ($to = $request->input('end_date')) {
            $query->where('purchase_date', '<=', $to);
        }

        $orders = $query->orderByDesc('id')->paginate(max(1, min(200, (int) $request->input('per_page', 25))));

        return response()->json([
            'success' => true,
            'data' => collect($orders->items())->map(fn (TicketOrder $o) => $this->present($o))->all(),
            'meta' => [
                'current_page' => $orders->currentPage(),
                'last_page' => $orders->lastPage(),
                'per_page' => $orders->perPage(),
                'total' => $orders->total(),
            ],
        ]);
    }

    public function show(Request $request, TicketOrder $ticketOrder): JsonResponse
    {
        if ($guard = $this->deniesAccess($request, $ticketOrder)) {
            return $guard;
        }

        $ticketOrder->load(['location', 'customer', 'attractionPurchases.attraction', 'attractionPurchases.addOns', 'eventPurchases.event', 'eventPurchases.addOns', 'customFieldResponses']);

        return response()->json(['success' => true, 'data' => $this->present($ticketOrder)]);
    }

    public function checkIn(Request $request, TicketOrder $ticketOrder): JsonResponse
    {
        if (!$request->user() instanceof \App\Models\User) {
            return response()->json([
                'success' => false,
                'message' => 'Staff sign-in is required to check in orders.',
            ], 403);
        }

        if ($guard = $this->deniesAccess($request, $ticketOrder)) {
            return $guard;
        }

        $validated = $request->validate([
            'line_ids' => 'nullable|array',
            'line_ids.*' => 'integer',
        ]);

        if ($ticketOrder->status === TicketOrder::STATUS_CANCELLED) {
            return response()->json(['success' => false, 'message' => 'That order was cancelled.'], 422);
        }

        if ($ticketOrder->status === TicketOrder::STATUS_REFUNDED) {
            return response()->json(['success' => false, 'message' => 'That order was refunded, so its tickets are no longer valid.'], 422);
        }

        $only = isset($validated['line_ids']) ? array_map('intval', $validated['line_ids']) : null;
        $checkedIn = 0;
        $skipped = [];
        $checkedInLines = [];

        DB::transaction(function () use ($ticketOrder, $only, &$checkedIn, &$skipped, &$checkedInLines, $request) {
            foreach ($ticketOrder->lines() as $line) {
                $model = $line['model'];

                if ($only !== null && !in_array($model->id, $only, true)) {
                    continue;
                }

                if ((float) $model->amount_paid < (float) $model->total_amount) {
                    $skipped[] = ['id' => $model->id, 'reason' => 'not fully paid'];
                    continue;
                }

                if ($model->checked_in_at !== null) {
                    $skipped[] = ['id' => $model->id, 'reason' => 'already checked in'];
                    continue;
                }

                $model->checked_in_at = now();

                if ($line['type'] === 'attraction') {
                    $model->status = AttractionPurchase::STATUS_CHECKED_IN;
                    $model->checked_in_by = $this->resolveAuthUser($request)?->id;
                } else {
                    $model->status = 'checked-in';
                }

                $model->save();
                $checkedIn++;
                $checkedInLines[] = ['type' => $line['type'], 'id' => $model->id];
            }

            $ticketOrder->refresh();

            $allIn = $ticketOrder->lines()->every(fn ($l) => $l['model']->checked_in_at !== null);

            if ($allIn) {
                $ticketOrder->status = TicketOrder::STATUS_CHECKED_IN;
                $ticketOrder->save();
            }
        });

                if ($checkedIn > 0) {
            ActivityLog::log(
                action: 'Order Check-In',
                category: 'update',
                description: "Order {$ticketOrder->reference_number}: {$checkedIn} ticket line(s) checked in",
                userId: $this->resolveAuthUser($request)?->id,
                locationId: $ticketOrder->location_id,
                entityType: 'ticket_order',
                entityId: $ticketOrder->id,
                metadata: [
                    'reference_number' => $ticketOrder->reference_number,
                    'checked_in' => $checkedIn,
                    'skipped' => $skipped,
                ]
            );
        }

        $waiversCheckedIn = 0;
        try {
            $waiversCheckedIn = app(\App\Services\WaiverCheckInService::class)
                ->checkInForTicketOrderLines($checkedInLines, $this->resolveAuthUser($request));
        } catch (\Throwable $e) {
            Log::warning('Waiver cascade failed after order check-in', [
                'ticket_order_id' => $ticketOrder->id,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'checked_in' => $checkedIn,
                'skipped' => $skipped,
                'waivers_checked_in' => $waiversCheckedIn,
                'order' => $this->present($ticketOrder->fresh(['attractionPurchases.attraction', 'eventPurchases.event'])),
            ],
        ]);
    }

    /**
     * Roll a just-created order back when the card is declined. Mirrors the existing
     * publicForceDelete path the single-item checkout already relies on, but refuses to
     * touch anything that has taken money or been checked in.
     */
    public function publicRollback(Request $request, int $id): JsonResponse
    {
        $order = TicketOrder::with(['attractionPurchases', 'eventPurchases'])->find($id);

        if (!$order) {
            return response()->json(['success' => true, 'message' => 'Already gone.']);
        }

        if ((float) $order->amount_paid > 0
            || $order->status === TicketOrder::STATUS_CHECKED_IN
            || $order->status === TicketOrder::STATUS_CONFIRMED) {
            return response()->json([
                'success' => false,
                'message' => 'That order has taken payment and cannot be rolled back.',
            ], 422);
        }

        $rollerIsStaff = app(\App\Services\AddOnRuleService::class)->isStaff($request->user('sanctum'));
        if ($rollerIsStaff && ($guard = $this->deniesAccess($request, $order))) {
            return $guard;
        }

        if (!$rollerIsStaff
            && ($order->payment_method !== 'authorize.net'
                || $order->created_at?->lt(now()->subDay())
                || !is_string($rollbackToken = $request->input('qr_token'))
                || !hash_equals($this->checkoutToken($order), $rollbackToken))) {
            return response()->json([
                'success' => false,
                'message' => 'This order can no longer be rolled back from checkout.',
            ], 422);
        }

        if (Payment::where('payable_type', Payment::TYPE_TICKET_ORDER)
            ->where('payable_id', $order->id)
            ->where('status', 'completed')
            ->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'That order has a completed payment and cannot be rolled back.',
            ], 422);
        }

        DB::transaction(function () use ($order) {
            $this->reverseGiftCardFor($order, Payment::TYPE_TICKET_ORDER, 'checkout_rollback');

            $attractionLineIds = $order->attractionPurchases->pluck('id')->all();

            if ($attractionLineIds !== []) {
                \App\Models\Waiver::whereIn('attraction_purchase_id', $attractionLineIds)
                    ->where('status', \App\Models\Waiver::STATUS_PENDING)
                    ->delete();
            }

            $eventLineIds = $order->eventPurchases->pluck('id')->all();

            if ($eventLineIds !== [] && \App\Models\Waiver::supportsEventPurchaseId()) {
                \App\Models\Waiver::whereIn('event_purchase_id', $eventLineIds)
                    ->where('status', \App\Models\Waiver::STATUS_PENDING)
                    ->where('source', \App\Models\Waiver::SOURCE_CONFIRMATION_EMAIL)
                    ->whereNull('bulk_invite_id')
                    ->where('is_manager_assigned', false)
                    ->delete();
            }

            foreach ($order->lines() as $line) {
                $line['model']->delete();
            }

            $order->status = TicketOrder::STATUS_CANCELLED;
            $order->cancelled_at = now();
            $order->save();
            $order->delete();
        });

        return response()->json(['success' => true, 'message' => 'Order rolled back.']);
    }

    public function storeQrCode(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'qr_code' => 'required|string|max:200000',
            'qr_token' => 'nullable|string|max:64',
        ]);

        $order = TicketOrder::find($id);

        if (!$order) {
            return response()->json(['success' => false, 'message' => 'Order not found'], 404);
        }

        if (!app(\App\Services\AddOnRuleService::class)->isStaff($request->user('sanctum'))) {
            if (!hash_equals($this->checkoutToken($order), (string) ($validated['qr_token'] ?? ''))) {
                return response()->json(['success' => false, 'message' => 'This link has expired.'], 403);
            }
        }

        if ($order->qr_code !== null) {
            return response()->json(['success' => false, 'message' => 'This order already has its code.'], 422);
        }

        $qr = preg_replace('/^data:image\/[a-z]+;base64,/', '', $validated['qr_code']);
        $binary = base64_decode($qr, true);

        if ($binary === false || @getimagesizefromstring($binary) === false) {
            return response()->json(['success' => false, 'message' => 'That is not a valid image.'], 422);
        }

        $order->forceFill(['qr_code' => $qr])->save();

        return response()->json(['success' => true]);
    }

    public function cancel(Request $request, TicketOrder $ticketOrder): JsonResponse
    {
        if ($guard = $this->deniesAccess($request, $ticketOrder)) {
            return $guard;
        }

        try {
            $order = $this->orders->cancelOrder($ticketOrder);

            ActivityLog::log(
                action: 'Order Cancelled',
                category: 'update',
                description: "Order {$order->reference_number} cancelled",
                userId: $request->user()?->id,
                locationId: $order->location_id,
                entityType: 'ticket_order',
                entityId: $order->id,
                metadata: [
                    'reference_number' => $order->reference_number,
                    'item_count' => $order->item_count,
                    'ticket_count' => $order->ticket_count,
                ]
            );

            return response()->json([
                'success' => true,
                'data' => $this->present($order->load(['attractionPurchases.attraction', 'attractionPurchases.addOns', 'eventPurchases.event', 'eventPurchases.addOns', 'location'])),
            ]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    private function checkoutToken(TicketOrder $order): string
    {
        return \App\Support\CheckoutToken::forOrder($order);
    }

    private function deniesAccess(Request $request, TicketOrder $order): ?JsonResponse
    {
        $user = $request->user('sanctum');

        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        if ($user instanceof \App\Models\Customer) {
            $own = (int) $order->customer_id === (int) $user->id
                || ($user->email_verified_at !== null && $order->guest_email !== null && strcasecmp($order->guest_email, (string) $user->email) === 0);

            return $own ? null : response()->json(['success' => false, 'message' => 'Order not found'], 404);
        }

        if (!$user instanceof \App\Models\User) {
            return response()->json(['success' => false, 'message' => 'Order not found'], 404);
        }

        if ($user->company_id && $order->company_id && (int) $order->company_id !== (int) $user->company_id) {
            return response()->json(['success' => false, 'message' => 'Order not found'], 404);
        }

        if (in_array($user->role, ['location_manager', 'attendant'], true) && $user->location_id
            && (int) $order->location_id !== (int) $user->location_id) {
            return response()->json(['success' => false, 'message' => 'Order not found'], 404);
        }

        return null;
    }

    private function notify(TicketOrder $order, array $lineInput = []): void
    {
        foreach ($order->attractionPurchases as $line) {
            app(PurchaseCompletionService::class)->completeAttractionPurchase($line, $lineInput, [
                'waiver' => false,
                'customer_notification' => false,
                'staff_notification' => false,
                'email' => false,
                'conversion' => false,
            ]);
        }

        try {
            app(WaiverService::class)->ensureForTicketOrder($order);
        } catch (Throwable $e) {
            Log::warning('Order waiver creation failed', [
                'order_id' => $order->id,
                'error' => $e->getMessage(),
            ]);
        }

        foreach ($order->eventPurchases as $line) {
            try {
                $contactEmail = $order->customer?->email ?? $order->guest_email;

                if ($contactEmail && $order->location && $order->location->company_id) {
                    Contact::createOrUpdateFromSource(
                        companyId: $order->location->company_id,
                        data: [
                            'email' => $contactEmail,
                            'name' => $order->customer
                                ? trim($order->customer->first_name . ' ' . $order->customer->last_name)
                                : $order->guest_name,
                            'phone' => $order->customer?->phone ?? $order->guest_phone,
                            'sms_consent' => array_key_exists('sms_consent', $lineInput) ? (bool) $lineInput['sms_consent'] : null,
                        ],
                        source: 'ticket_order',
                        tags: ['ticket_order', 'event_purchase', 'customer'],
                        locationId: $order->location_id,
                        createdBy: $order->created_by
                    );
                }
            } catch (Throwable $e) {
                Log::warning('Order event-line contact creation failed', [
                    'order_id' => $order->id,
                    'line_id' => $line->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        ActivityLog::log(
            action: 'Order Created',
            category: 'create',
            description: "Order {$order->reference_number}: {$order->item_count} items, {$order->ticket_count} tickets for " . ($order->customer ? trim($order->customer->first_name . ' ' . $order->customer->last_name) : $order->guest_name),
            userId: $order->created_by,
            locationId: $order->location_id,
            entityType: 'ticket_order',
            entityId: $order->id,
            metadata: [
                'reference_number' => $order->reference_number,
                'item_count' => $order->item_count,
                'ticket_count' => $order->ticket_count,
                'total_amount' => $order->total_amount,
                'payment_method' => $order->payment_method,
            ]
        );

        // Card orders are notified when the charge settles (TicketOrderService::applyPayment),
        // never at creation — a declined card must not produce a receipt.
        if ($order->payment_method !== 'authorize.net') {
            if ($order->qr_code === null) {
                for ($attempt = 0; $attempt < 6; $attempt++) {
                    usleep(500000);
                    $order->refresh();

                    if ($order->qr_code !== null) {
                        break;
                    }
                }
            }

            $this->orders->sendOrderNotifications($order);
        }
    }

    private function present(TicketOrder $order): array
    {
        return [
            'id' => $order->id,
            'reference_number' => $order->reference_number,
            'status' => $order->status,
            'location_id' => $order->location_id,
            'location_name' => $order->location?->name,
            'customer_id' => $order->customer_id,
            'customer_name' => $order->customer_name,
            'customer_email' => $order->customer_email,
            'customer_phone' => $order->customer_phone,
            'purchase_date' => $order->purchase_date?->toDateString(),
            'item_count' => (int) $order->item_count,
            'ticket_count' => (int) $order->ticket_count,
            'subtotal' => (float) $order->subtotal,
            'discount_amount' => (float) $order->discount_amount,
            'fee_total' => (float) $order->fee_total,
            'total_amount' => (float) $order->total_amount,
            'amount_paid' => (float) $order->amount_paid,
            'remaining_balance' => $order->remaining_balance,
            'gift_card_id' => $order->gift_card_id,
            'applied_discounts' => $order->applied_discounts ?? [],
            'payment_method' => $order->payment_method,
            'transaction_id' => $order->transaction_id,
            'notes' => $order->notes,
            'confirmed_at' => $order->confirmed_at?->toIso8601String(),
            'created_at' => $order->created_at?->toIso8601String(),
            'payments' => $order->relationLoaded('payments')
                ? $order->payments->map(fn ($payment) => [
                    'id' => $payment->id,
                    'status' => $payment->status,
                    'method' => $payment->method,
                    'amount' => $payment->amount,
                    'booking_fee' => $payment->booking_fee,
                    'booking_fee_lines' => $payment->booking_fee_lines,
                    'card_type' => $payment->card_type,
                    'card_last_four' => $payment->card_last_four,
                    'card_label' => $payment->card_label,
                    'paid_at' => $payment->paid_at?->toIso8601String(),
                    'created_at' => $payment->created_at?->toIso8601String(),
                ])->values()
                : [],
            'lines' => $order->lines()->map(function (array $line) {
                $model = $line['model'];

                return [
                    'id' => $model->id,
                    'type' => $line['type'],
                    'position' => (int) $model->line_position,
                    'name' => $line['type'] === 'attraction'
                        ? ($model->attraction?->name ?? 'Attraction')
                        : ($model->event?->name ?? 'Event'),
                    'entity_id' => $line['type'] === 'attraction' ? $model->attraction_id : $model->event_id,
                    'quantity' => (int) $model->quantity,
                    'unit_price' => $model->unit_price !== null ? (float) $model->unit_price : null,
                    'unit_price_after_discount' => $model->unit_price_after_discount !== null ? (float) $model->unit_price_after_discount : null,
                    'total_amount' => (float) $model->total_amount,
                    'amount_paid' => (float) $model->amount_paid,
                    'discount_amount' => (float) ($model->discount_amount ?? 0),
                    'applied_discounts' => $model->applied_discounts ?? [],
                    'applied_fees' => $model->applied_fees ?? [],
                    'add_ons' => $model->relationLoaded('addOns')
                        ? $model->addOns->map(fn ($addOn) => [
                            'id' => $addOn->id,
                            'name' => $addOn->name,
                            'quantity' => (int) $addOn->pivot->quantity,
                            'price_at_purchase' => (float) $addOn->pivot->price_at_purchase,
                            'line_total' => round((float) $addOn->pivot->price_at_purchase * (int) $addOn->pivot->quantity, 2),
                        ])->values()->all()
                        : [],
                    'status' => $model->status,
                    'checked_in_at' => $model->checked_in_at?->toIso8601String(),
                    'scheduled_date' => $line['type'] === 'attraction'
                        ? $model->scheduled_date?->toDateString()
                        : $model->purchase_date?->toDateString(),
                    'scheduled_time' => $line['type'] === 'attraction'
                        ? $model->scheduled_time?->format('H:i')
                        : $model->purchase_time?->format('H:i'),
                    'reference_number' => $line['type'] === 'event' ? $model->reference_number : null,
                ];
            })->all(),
            'custom_field_responses' => $order->relationLoaded('customFieldResponses')
                ? $order->customFieldResponses->map(fn ($response) => [
                    'id' => $response->id,
                    'label' => $response->label,
                    'value' => (bool) $response->value,
                ])->values()->all()
                : [],
        ];
    }
}
