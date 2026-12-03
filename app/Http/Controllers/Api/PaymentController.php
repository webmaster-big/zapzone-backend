<?php

namespace App\Http\Controllers\Api;

use App\Support\BookingFee;
use App\Support\CardBrand;
use App\Http\Controllers\Controller;
use App\Http\Traits\RecordsPageAnalytics;
use App\Http\Traits\ScopesByAuthUser;
use App\Models\Payment;
use App\Models\GiftCard;
use App\Services\Payments\AuthorizeNetGateway;
use App\Services\Payments\PayableLedger;
use App\Models\TicketOrder;
use App\Services\TicketOrderService;
use App\Models\Booking;
use App\Models\PackageTimeSlot;
use App\Models\AttractionPurchase;
use App\Models\EventPurchase;
use App\Models\Location;
use App\Models\Company;
use App\Models\Package;
use App\Models\AuthorizeNetAccount;
use App\Models\ActivityLog;
use App\Models\CustomerNotification;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Http\Request;
use App\Support\SchemaSupport;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Mail;
use Barryvdh\DomPDF\Facade\Pdf;
use App\Support\DateRange;
use Carbon\Carbon;
use App\Mail\BookingCancellation;
use App\Mail\AttractionPurchaseCancellation;
use App\Mail\BookingConfirmation;
use App\Mail\AttractionPurchaseReceipt;
use App\Mail\StaffBookingNotification;
use App\Mail\EventPurchaseConfirmation;
use App\Services\GmailApiService;
use App\Services\EmailNotificationService;
use App\Models\EmailNotification;
use App\Services\GoogleCalendarService;
use net\authorize\api\contract\v1 as AnetAPI;
use net\authorize\api\controller as AnetController;
use net\authorize\api\constants\ANetEnvironment;

class PaymentController extends Controller
{
    use \App\Http\Traits\ReversesGiftCards;
    use ScopesByAuthUser;
    use RecordsPageAnalytics;

    public function index(Request $request): JsonResponse
    {
        $query = Payment::with(['customer', 'location', 'booking', 'attractionPurchase', 'eventPurchase', 'ticketOrder']);

        $this->scopePaymentsToActor($query, $request);

        if ($request->has('payable_id')) {
            $query->where('payable_id', $request->payable_id);
        }

        if ($request->has('payable_type')) {
            $query->where('payable_type', $request->payable_type);
        }

        if ($request->has('booking_id')) {
            $query->where('payable_id', $request->booking_id)
                  ->where('payable_type', Payment::TYPE_BOOKING);
        }

        if ($request->has('attraction_purchase_id')) {
            $query->where('payable_id', $request->attraction_purchase_id)
                  ->where('payable_type', Payment::TYPE_ATTRACTION_PURCHASE);
        }

        if ($request->has('event_purchase_id')) {
            $query->where('payable_id', $request->event_purchase_id)
                  ->where('payable_type', Payment::TYPE_EVENT_PURCHASE);
        }

        if ($request->has('customer_id')) {
            $query->where('customer_id', $request->customer_id);
        }

        if ($request->filled('status')) {
            $query->byStatus($request->status);
        }

        if ($request->filled('method')) {
            $query->byMethod($request->method);
        }

        if ($request->filled('location_id')) {
            $query->where('location_id', $request->location_id);
        }

        DateRange::apply($query, 'created_at', $request->start_date, $request->end_date);

        if ($request->filled('search')) {
            $terms = preg_split('/\s+/', trim((string) $request->search), -1, PREG_SPLIT_NO_EMPTY);
            foreach ($terms as $term) {
                $like = '%' . $term . '%';
                $query->where(function ($q) use ($like, $term) {
                    $q->where('transaction_id', 'like', $like)
                      ->orWhere('payment_id', 'like', $like)
                      ->orWhere('card_last_four', 'like', $like)
                      ->orWhere('notes', 'like', $like)
                      ->orWhereHas('customer', function ($c) use ($like) {
                          $c->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like)
                            ->orWhere('email', 'like', $like)
                            ->orWhere('phone', 'like', $like)
                            ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", [$like]);
                      });
                    if (ctype_digit($term)) {
                        $q->orWhere('id', (int) $term);
                    }
                    if (is_numeric($term)) {
                        $q->orWhere('amount', $term);
                    }
                });
            }
        }

        $allowedSorts = ['created_at', 'amount', 'status', 'method', 'paid_at', 'updated_at', 'id'];
        $sortBy = $request->get('sort_by', 'created_at');
        if (!in_array($sortBy, $allowedSorts, true)) {
            $sortBy = 'created_at';
        }
        $sortOrder = strtolower((string) $request->get('sort_order', 'desc'));
        if (!in_array($sortOrder, ['asc', 'desc'], true)) {
            $sortOrder = 'desc';
        }

        $perPage = $request->get('per_page', 15);
        $payments = $query->orderBy($sortBy, $sortOrder)->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => [
                'payments' => $payments->items(),
                'pagination' => [
                    'current_page' => $payments->currentPage(),
                    'last_page' => $payments->lastPage(),
                    'per_page' => $payments->perPage(),
                    'total' => $payments->total(),
                ],
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'payable_id' => 'nullable|integer',
            'payable_type' => ['nullable', Rule::in([Payment::TYPE_BOOKING, Payment::TYPE_ATTRACTION_PURCHASE, Payment::TYPE_EVENT_PURCHASE, Payment::TYPE_TICKET_ORDER])],
            'booking_id' => 'nullable|exists:bookings,id',
            'attraction_purchase_id' => 'nullable|exists:attraction_purchases,id',
            'event_purchase_id' => 'nullable|exists:event_purchases,id',
            'customer_id' => 'nullable|exists:customers,id',
            'amount' => 'required|numeric|min:0.01',
            'currency' => 'string|size:3',
            'method' => ['required', Rule::in(['card', 'cash', 'authorize.net', 'in-store'])],
            'status' => ['sometimes', Rule::in(['pending', 'completed', 'failed', 'refunded', 'voided'])],
            'notes' => 'nullable|string',
            'payment_id' => 'nullable|string|unique:payments,payment_id',
            'location_id' => 'nullable|exists:locations,id',
            'signature_image' => 'nullable|string',
            'terms_accepted' => 'nullable|boolean',
            'external_reference' => 'nullable|string|max:100',
        ]);

        $validated['external_reference'] = isset($validated['external_reference']) && trim($validated['external_reference']) !== ''
            ? trim($validated['external_reference'])
            : null;

        if (isset($validated['booking_id']) && !isset($validated['payable_id'])) {
            $validated['payable_id'] = $validated['booking_id'];
            $validated['payable_type'] = Payment::TYPE_BOOKING;
            unset($validated['booking_id']);
        }

        if (isset($validated['attraction_purchase_id']) && !isset($validated['payable_id'])) {
            $validated['payable_id'] = $validated['attraction_purchase_id'];
            $validated['payable_type'] = Payment::TYPE_ATTRACTION_PURCHASE;
            unset($validated['attraction_purchase_id']);
        }

        if (isset($validated['event_purchase_id']) && !isset($validated['payable_id'])) {
            $validated['payable_id'] = $validated['event_purchase_id'];
            $validated['payable_type'] = Payment::TYPE_EVENT_PURCHASE;
            unset($validated['event_purchase_id']);
        }

        foreach ([$this->payableLocationId($validated['payable_type'] ?? null, $validated['payable_id'] ?? null), $validated['location_id'] ?? null] as $targetLocationId) {
            if ($targetLocationId !== null && ($denied = $this->denyForeignRecord((object) ['location_id' => (int) $targetLocationId], 'booking or purchase'))) {
                return $denied;
            }
        }

        if (!empty($validated['payable_id']) && !empty($validated['payable_type'])) {
            $existingPayment = Payment::where('payable_id', $validated['payable_id'])
                ->where('payable_type', $validated['payable_type'])
                ->where('amount', $validated['amount'])
                ->where('status', 'completed')
                ->where('method', $validated['method'])
                ->where('created_at', '>=', now()->subMinutes(2))
                ->when(SchemaSupport::hasColumn('payments', 'external_reference'), fn ($query) => $validated['external_reference'] !== null
                    ? $query->where('external_reference', $validated['external_reference'])
                    : $query->whereNull('external_reference'))
                ->first();

            if ($existingPayment) {
                Log::info('Duplicate payment prevented (time-window check)', [
                    'existing_payment_id' => $existingPayment->id,
                    'payable_id' => $validated['payable_id'],
                    'payable_type' => $validated['payable_type'],
                    'amount' => $validated['amount'],
                ]);
                return response()->json([
                    'success' => true,
                    'message' => 'Payment already exists',
                    'data' => $existingPayment->load(['customer', 'location']),
                ], 200);
            }
        }

        if (!empty($validated['payable_id']) && !empty($validated['payable_type'])) {
            $lineOwner = null;
            if ($validated['payable_type'] === Payment::TYPE_ATTRACTION_PURCHASE) {
                $lineOwner = AttractionPurchase::find($validated['payable_id'])?->ticket_order_id;
            } elseif ($validated['payable_type'] === Payment::TYPE_EVENT_PURCHASE) {
                $lineOwner = EventPurchase::find($validated['payable_id'])?->ticket_order_id;
            }

            if ($lineOwner !== null) {
                $orderRef = TicketOrder::find($lineOwner)?->reference_number;

                return response()->json([
                    'success' => false,
                    'message' => "This purchase is part of order {$orderRef}. Take the payment on the order instead so every ticket settles together.",
                ], 422);
            }
        }

        if ($validated['external_reference'] !== null && !empty($validated['payable_id']) && !empty($validated['payable_type'])) {
            $sameReceipt = Payment::where('payable_type', $validated['payable_type'])
                ->where('payable_id', $validated['payable_id'])
                ->where('external_reference', $validated['external_reference'])
                ->whereIn('status', ['completed', 'pending'])
                ->first();

            if ($sameReceipt) {
                return response()->json([
                    'success' => false,
                    'message' => "Receipt {$validated['external_reference']} is already recorded on this booking or purchase (payment #{$sameReceipt->id}).",
                    'error_code' => 'DUPLICATE_RECEIPT',
                ], 409);
            }
        }

        $validated['transaction_id'] = 'TXN' . now()->format('YmdHis') . strtoupper(Str::random(6));
        $validated['recorded_by'] = \App\Support\StaffActor::id() ?? $request->user()?->id;

        if (isset($validated['signature_image']) && !empty($validated['signature_image'])) {
            $validated['signature_image'] = $this->handleSignatureUpload($validated['signature_image']);
        }

        if ($validated['status'] === 'completed') {
            $validated['paid_at'] = now();
        }

        $payment = Payment::create($validated);
        $payment->load(['customer', 'location']);

        if ($payment->payable_id && $payment->payable_type && $payment->status === 'completed') {
            if (in_array($payment->payable_type, [Payment::TYPE_BOOKING, Payment::TYPE_ATTRACTION_PURCHASE, Payment::TYPE_EVENT_PURCHASE], true)) {
                app(PayableLedger::class)->sync($payment->payable_type, (int) $payment->payable_id);
            } elseif ($payment->payable_type === Payment::TYPE_TICKET_ORDER) {
                $order = TicketOrder::find($payment->payable_id);
                if ($order) {
                    $completed = Payment::where('payable_id', $order->id)
                        ->where('payable_type', Payment::TYPE_TICKET_ORDER)
                        ->where('status', 'completed')
                        ->sum('amount');
                    $refunded = Payment::where('payable_id', $order->id)
                        ->where('payable_type', Payment::TYPE_TICKET_ORDER)
                        ->where('status', 'refunded')
                        ->sum('amount');
                    $netPaid = min(max(0, (float) $completed - (float) $refunded), (float) $order->total_amount);

                    try {
                        \Illuminate\Support\Facades\DB::transaction(function () use ($order, $netPaid) {
                            $order->update(['amount_paid' => 0]);
                            app(TicketOrderService::class)->applyPayment($order->fresh(), $netPaid);
                        });
                    } catch (\Throwable $settleError) {
                        Log::error('Order settle bookkeeping failed after recording a manual payment — review manually', [
                            'ticket_order_id' => $order->id,
                            'payment_id' => $payment->id,
                            'error' => $settleError->getMessage(),
                        ]);
                    }
                }
            }
        }

        if ($payment->customer_id && $payment->status === 'completed') {
            CustomerNotification::create([
                'customer_id' => $payment->customer_id,
                'location_id' => $payment->location_id,
                'type' => 'payment',
                'priority' => 'medium',
                'title' => 'Payment Received',
                'message' => "Your payment of $" . number_format($payment->amount, 2) . " has been processed successfully.",
                'status' => 'unread',
                'action_url' => "/payments/{$payment->id}",
                'action_text' => 'View Payment',
                'metadata' => [
                    'payment_id' => $payment->id,
                    'transaction_id' => $payment->transaction_id,
                    'amount' => $payment->amount,
                    'method' => $payment->method,
                ],
            ]);
        }

        if ($payment->location_id && $payment->status === 'completed') {
            Notification::create([
                'location_id' => $payment->location_id,
                'type' => 'payment',
                'priority' => 'medium',
                'user_id' => auth()->id(),
                'title' => 'Payment Received',
                'message' => "Payment of $" . number_format($payment->amount, 2) . " received via {$payment->method}. Transaction: {$payment->transaction_id}",
                'status' => 'unread',
                'action_url' => "/payments/{$payment->id}",
                'action_text' => 'View Payment',
                'metadata' => [
                    'payment_id' => $payment->id,
                    'transaction_id' => $payment->transaction_id,
                    'amount' => $payment->amount,
                    'method' => $payment->method,
                    'customer_id' => $payment->customer_id,
                    'payable_id' => $payment->payable_id,
                    'payable_type' => $payment->payable_type,
                ],
            ]);
        }

        $customerName = $payment->customer
            ? "{$payment->customer->first_name} {$payment->customer->last_name}"
            : 'Guest';

        ActivityLog::log(
            action: 'Payment Recorded',
            category: 'create',
            description: "Payment of $" . number_format($payment->amount, 2) . " recorded via {$payment->method} for {$customerName}",
            userId: auth()->id(),
            locationId: $payment->location_id,
            entityType: 'payment',
            entityId: $payment->id,
            metadata: [
                'transaction_id' => $payment->transaction_id,
                'recorded_by' => auth()->user() ? auth()->user()->name ?? auth()->user()->email : 'System',
                'recorded_at' => now()->toIso8601String(),
                'payment_details' => [
                    'amount' => $payment->amount,
                    'currency' => $payment->currency ?? 'USD',
                    'method' => $payment->method,
                    'status' => $payment->status,
                ],
                'customer' => [
                    'id' => $payment->customer_id,
                    'name' => $customerName,
                ],
                'payable' => [
                    'type' => $payment->payable_type,
                    'id' => $payment->payable_id,
                ],
                'location_id' => $payment->location_id,
                'notes' => $payment->notes,
            ]
        );

        if ($payment->status === 'completed') {
            try {
                $emailService = app(EmailNotificationService::class);
                $emailService->triggerPaymentNotification($payment, EmailNotification::TRIGGER_PAYMENT_RECEIVED);
            } catch (\Exception $e) {
                Log::error('Failed to send payment received email', ['error' => $e->getMessage(), 'payment_id' => $payment->id]);
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Payment created successfully',
            'data' => $payment,
        ], 201);
    }

    private function denyForeignPayment(Payment $payment)
    {
        $locationId = $payment->location_id ?? $this->payableLocationId($payment->payable_type, $payment->payable_id);

        if ($locationId === null) {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: this payment is not linked to a location.',
            ], 403);
        }

        return $this->denyForeignRecord((object) ['location_id' => (int) $locationId], 'payment');
    }

    private function payableLocationId(?string $payableType, $payableId): ?int
    {
        if (! $payableType || ! $payableId) {
            return null;
        }

        $payable = match ($payableType) {
            Payment::TYPE_BOOKING => Booking::withTrashed()->find($payableId),
            Payment::TYPE_ATTRACTION_PURCHASE => AttractionPurchase::withTrashed()->with('attraction:id,location_id')->find($payableId),
            Payment::TYPE_EVENT_PURCHASE => EventPurchase::withTrashed()->find($payableId),
            Payment::TYPE_TICKET_ORDER => TicketOrder::withTrashed()->find($payableId),
            default => null,
        };

        $locationId = $payableType === Payment::TYPE_ATTRACTION_PURCHASE ? $payable?->attraction?->location_id : $payable?->location_id;

        return $locationId !== null ? (int) $locationId : null;
    }

    private function scopePaymentsToActor($query, Request $request): void
    {
        $authUser = $this->resolveAuthUser($request);
        if ($authUser) {
            if (in_array($authUser->role, ['location_manager', 'attendant'], true) && $authUser->location_id) {
                $query->where('location_id', $authUser->location_id);
            } elseif ($authUser->company_id) {
                $query->whereHas('location', fn($q) => $q->where('company_id', $authUser->company_id));
            }
        }
    }

    public function show(Payment $payment): JsonResponse
    {
        if ($denied = $this->denyForeignPayment($payment)) {
            return $denied;
        }

        $payment->load(['customer', 'location']);

        $payableDetails = $payment->getPayableDetails();

        return response()->json([
            'success' => true,
            'data' => $payment,
            'payable' => $payableDetails,
        ]);
    }

    public function destroy(Payment $payment): JsonResponse
    {
        if ($denied = $this->denyForeignPayment($payment)) {
            return $denied;
        }

        $payment->delete();

        if ($payment->payable_id && $payment->payable_type && in_array($payment->status, ['completed', 'refunded'], true)) {
            $this->recalculatePayableAmountPaid($payment->payable_id, $payment->payable_type);
        }

        ActivityLog::create([
            'user_id' => auth()->id(),
            'action' => 'soft_deleted',
            'subject_type' => 'payment',
            'subject_id' => $payment->id,
            'description' => "Soft deleted payment #{$payment->id} (amount: {$payment->amount}, method: {$payment->method})",
            'location_id' => $payment->location_id,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Payment soft deleted successfully',
        ]);
    }

    public function restore(int $id): JsonResponse
    {
        $payment = Payment::onlyTrashed()->findOrFail($id);

        if ($denied = $this->denyForeignPayment($payment)) {
            return $denied;
        }

        $payment->restore();

        if ($payment->payable_id && $payment->payable_type && in_array($payment->status, ['completed', 'refunded'], true)) {
            $this->recalculatePayableAmountPaid($payment->payable_id, $payment->payable_type);
        }

        ActivityLog::create([
            'user_id' => auth()->id(),
            'action' => 'restored',
            'subject_type' => 'payment',
            'subject_id' => $payment->id,
            'description' => "Restored payment #{$payment->id} (amount: {$payment->amount}, method: {$payment->method})",
            'location_id' => $payment->location_id,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Payment restored successfully',
            'data' => $payment->load(['customer', 'location']),
        ]);
    }

    public function forceDelete(int $id): JsonResponse
    {
        $payment = Payment::onlyTrashed()->findOrFail($id);

        if ($denied = $this->denyForeignPayment($payment)) {
            return $denied;
        }

        ActivityLog::create([
            'user_id' => auth()->id(),
            'action' => 'force_deleted',
            'subject_type' => 'payment',
            'subject_id' => $payment->id,
            'description' => "Permanently deleted payment #{$payment->id} (amount: {$payment->amount}, method: {$payment->method})",
            'location_id' => $payment->location_id,
        ]);

        $payment->forceDelete();

        return response()->json([
            'success' => true,
            'message' => 'Payment permanently deleted',
        ]);
    }

    public function trashed(Request $request): JsonResponse
    {
        $query = Payment::onlyTrashed()->with(['customer', 'location', 'booking', 'attractionPurchase', 'eventPurchase', 'ticketOrder']);
        $this->scopePaymentsToActor($query, $request);

        if ($request->has('payable_type')) {
            $query->where('payable_type', $request->payable_type);
        }

        if ($request->has('location_id')) {
            $query->where('location_id', $request->location_id);
        }

        if ($request->has('customer_id')) {
            $query->where('customer_id', $request->customer_id);
        }

        if ($request->filled('status')) {
            $query->byStatus($request->status);
        }

        if ($request->filled('method')) {
            $query->byMethod($request->method);
        }

        DateRange::apply($query, 'created_at', $request->start_date, $request->end_date);

        if ($request->filled('search')) {
            $terms = preg_split('/\s+/', trim((string) $request->search), -1, PREG_SPLIT_NO_EMPTY);
            foreach ($terms as $term) {
                $like = '%' . $term . '%';
                $query->where(function ($q) use ($like, $term) {
                    $q->where('transaction_id', 'like', $like)
                      ->orWhere('payment_id', 'like', $like)
                      ->orWhere('card_last_four', 'like', $like)
                      ->orWhere('notes', 'like', $like)
                      ->orWhereHas('customer', function ($c) use ($like) {
                          $c->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like)
                            ->orWhere('email', 'like', $like)
                            ->orWhere('phone', 'like', $like)
                            ->orWhereRaw("CONCAT(first_name, ' ', last_name) LIKE ?", [$like]);
                      });
                    if (ctype_digit($term)) {
                        $q->orWhere('id', (int) $term);
                    }
                    if (is_numeric($term)) {
                        $q->orWhere('amount', $term);
                    }
                });
            }
        }

        $allowedSorts = ['deleted_at', 'created_at', 'amount', 'status', 'method', 'paid_at', 'updated_at', 'id'];
        $sortBy = $request->get('sort_by', 'deleted_at');
        if (!in_array($sortBy, $allowedSorts, true)) {
            $sortBy = 'deleted_at';
        }
        $sortOrder = strtolower((string) $request->get('sort_order', 'desc'));
        if (!in_array($sortOrder, ['asc', 'desc'], true)) {
            $sortOrder = 'desc';
        }

        $perPage = $request->get('per_page', 15);
        $payments = $query->orderBy($sortBy, $sortOrder)->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => [
                'payments' => $payments->items(),
                'pagination' => [
                    'current_page' => $payments->currentPage(),
                    'last_page' => $payments->lastPage(),
                    'per_page' => $payments->perPage(),
                    'total' => $payments->total(),
                ],
            ],
        ]);
    }

    private function recalculatePayableAmountPaid(int $payableId, string $payableType): void
    {
        $totalPaid = Payment::where('payable_id', $payableId)
            ->where('payable_type', $payableType)
            ->where('status', 'completed')
            ->sum('amount');

        if (in_array($payableType, [Payment::TYPE_BOOKING, Payment::TYPE_ATTRACTION_PURCHASE, Payment::TYPE_EVENT_PURCHASE], true)) {
            app(PayableLedger::class)->sync($payableType, $payableId);
        } elseif ($payableType === Payment::TYPE_TICKET_ORDER) {
            $order = TicketOrder::find($payableId);

            if ($order) {
                $refunded = Payment::where('payable_id', $payableId)
                    ->where('payable_type', $payableType)
                    ->where('status', 'refunded')
                    ->sum('amount');
                $netPaid = min(max(0, (float) $totalPaid - (float) $refunded), (float) $order->total_amount);
                $current = (float) $order->amount_paid;

                try {
                    if ($netPaid < $current) {
                        app(TicketOrderService::class)->applyRefund($order, $current - $netPaid, false, 'resync');
                    } elseif ($netPaid > $current) {
                        app(TicketOrderService::class)->applyPayment($order, $netPaid - $current);
                    }
                } catch (\Throwable $e) {
                    Log::error('Order amount recalculation failed — order left as-is, review manually', [
                        'ticket_order_id' => $payableId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }
    }

    public function updatePayable(Request $request, string $id): JsonResponse
    {
        $transactionId = $request->query('transaction_id');

        $payment = $id
            ? Payment::findOrFail($id)
            : Payment::where('transaction_id', $transactionId)->firstOrFail();

        $validated = $request->validate([
            'payable_id' => 'required|integer',
            'payable_type' => ['required', Rule::in([Payment::TYPE_BOOKING, Payment::TYPE_ATTRACTION_PURCHASE, Payment::TYPE_EVENT_PURCHASE, Payment::TYPE_TICKET_ORDER])],
        ]);

        if ($validated['payable_type'] === Payment::TYPE_BOOKING) {
            $payable = Booking::find($validated['payable_id']);
            if (!$payable) {
                return response()->json([
                    'success' => false,
                    'message' => 'Booking not found',
                ], 404);
            }
        } elseif ($validated['payable_type'] === Payment::TYPE_ATTRACTION_PURCHASE) {
            $payable = AttractionPurchase::find($validated['payable_id']);
            if (!$payable) {
                return response()->json([
                    'success' => false,
                    'message' => 'Attraction purchase not found',
                ], 404);
            }
        } elseif ($validated['payable_type'] === Payment::TYPE_TICKET_ORDER) {
            $order = TicketOrder::find($validated['payable_id']);

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'message' => 'Order not found',
                ], 404);
            }

            $payment->payable_id = $order->id;
            $payment->payable_type = Payment::TYPE_TICKET_ORDER;
            $payment->save();

            app(TicketOrderService::class)->applyPayment(
                $order,
                (float) $payment->amount,
                $payment->transaction_id,
            );

            return response()->json([
                'success' => true,
                'message' => 'Order settled',
                'data' => $order->fresh(['attractionPurchases', 'eventPurchases']),
            ]);
        } elseif ($validated['payable_type'] === Payment::TYPE_EVENT_PURCHASE) {
            $payable = EventPurchase::find($validated['payable_id']);
            if (!$payable) {
                return response()->json([
                    'success' => false,
                    'message' => 'Event purchase not found',
                ], 404);
            }
        }

        $previousPayableId = $payment->payable_id;
        $previousPayableType = $payment->payable_type;

        $payment->update($validated);

        if ($payment->status === 'completed') {
            $totalPaid = Payment::where('payable_id', $validated['payable_id'])
                ->where('payable_type', $validated['payable_type'])
                ->where('status', 'completed')
                ->sum('amount');

            $payable->update(['amount_paid' => $totalPaid]);

            if ($validated['payable_type'] === Payment::TYPE_ATTRACTION_PURCHASE) {
                if ($totalPaid >= $payable->total_amount && $payable->status === AttractionPurchase::STATUS_PENDING) {
                    $payable->update(['status' => AttractionPurchase::STATUS_CONFIRMED]);
                }
            }
        }

        if ($previousPayableId && $previousPayableType) {
            $previousTotalPaid = Payment::where('payable_id', $previousPayableId)
                ->where('payable_type', $previousPayableType)
                ->where('status', 'completed')
                ->sum('amount');

            if ($previousPayableType === Payment::TYPE_BOOKING) {
                $previousPayable = Booking::withTrashed()->find($previousPayableId);
            } elseif ($previousPayableType === Payment::TYPE_EVENT_PURCHASE) {
                $previousPayable = EventPurchase::withTrashed()->find($previousPayableId);
            } else {
                $previousPayable = AttractionPurchase::withTrashed()->find($previousPayableId);
            }

            if ($previousPayable) {
                $previousPayable->update(['amount_paid' => $previousTotalPaid]);
            }
        }

        ActivityLog::log(
            action: 'Payment Linked',
            category: 'update',
            description: "Payment #{$payment->id} (\${$payment->amount}) linked to {$validated['payable_type']} #{$validated['payable_id']}",
            userId: auth()->id(),
            locationId: $payment->location_id,
            entityType: 'payment',
            entityId: $payment->id,
            metadata: [
                'payment_id' => $payment->id,
                'payable_id' => $validated['payable_id'],
                'payable_type' => $validated['payable_type'],
                'previous_payable_id' => $previousPayableId,
                'previous_payable_type' => $previousPayableType,
                'amount' => $payment->amount,
                'linked_by' => auth()->user() ? auth()->user()->name ?? auth()->user()->email : 'System',
            ]
        );

        $payment->load(['customer', 'location']);

        return response()->json([
            'success' => true,
            'message' => 'Payment linked to ' . str_replace('_', ' ', $validated['payable_type']) . ' successfully',
            'data' => $payment,
            'payable' => $payable->fresh(),
        ]);
    }

    private function holdGiftCardValue(Payment $payment, float $amount, bool $wholeCharge = false): JsonResponse|array|null
    {
        if ($payment->payable_type !== Payment::TYPE_GIFT_CARD || ! $payment->payable_id) {
            return null;
        }

        return \Illuminate\Support\Facades\DB::transaction(function () use ($payment, $amount, $wholeCharge) {
            $card = GiftCard::whereKey($payment->payable_id)->lockForUpdate()->first();

            if (! $card) {
                return null;
            }

            $balance = round((float) $card->balance, 2);
            $amount = round($amount, 2);

            if ($balance < $amount) {
                $left = '$' . number_format($balance, 2);

                return response()->json([
                    'success' => false,
                    'message' => $wholeCharge
                        ? "This gift card has {$left} left on it, so the whole charge cannot be voided. Once the charge settles (usually within a day), refund the {$left} that is left."
                        : "This gift card has {$left} left on it, so only up to that amount can be refunded. The rest has already been spent.",
                ], 422);
            }

            $status = (string) $card->status;
            $remaining = round($balance - $amount, 2);

            $card->update([
                'balance' => $remaining,
                'status' => $remaining <= 0 && $status === 'active' ? 'redeemed' : $status,
            ]);

            return ['amount' => $amount, 'status' => $status];
        });
    }

    private function releaseGiftCardHold(Payment $payment, array $hold): void
    {
        \Illuminate\Support\Facades\DB::transaction(function () use ($payment, $hold) {
            $card = GiftCard::whereKey($payment->payable_id)->lockForUpdate()->first();

            if (! $card) {
                return;
            }

            $card->update([
                'balance' => round((float) $card->balance + (float) $hold['amount'], 2),
                'status' => $card->status === 'redeemed' && $hold['status'] !== 'redeemed' ? $hold['status'] : $card->status,
            ]);
        });
    }

    public function refund(Request $request, Payment $payment): JsonResponse
    {
        if ($denied = $this->denyForeignPayment($payment)) {
            return $denied;
        }

        $validated = $request->validate([
            'amount' => 'sometimes|numeric|min:0.01',
            'notes' => 'sometimes|nullable|string',
            'cancel' => 'sometimes|boolean',
        ]);

        if ($payment->status !== 'completed') {
            return response()->json(['success' => false, 'message' => 'Only completed payments can be refunded'], 400);
        }

        if ($payment->method !== 'authorize.net') {
            return response()->json(['success' => false, 'message' => 'Only Authorize.Net payments can be refunded through this endpoint'], 400);
        }

        $refundAmount = $validated['amount'] ?? $payment->amount;

        $totalAlreadyRefunded = Payment::where('status', 'refunded')
            ->where('notes', 'like', '%Refund from Payment #' . $payment->id . ' %')
            ->sum('amount');

        $maxRefundable = round($payment->amount - $totalAlreadyRefunded, 2);

        if ($refundAmount > $maxRefundable) {
            return response()->json([
                'success' => false,
                'message' => $maxRefundable <= 0
                    ? 'This payment has already been fully refunded'
                    : 'Refund amount cannot exceed the remaining refundable balance of $' . number_format($maxRefundable, 2),
                'data' => [
                    'original_amount' => (float) $payment->amount,
                    'total_already_refunded' => $totalAlreadyRefunded,
                    'max_refundable' => $maxRefundable,
                ],
            ], 400);
        }

        $refundFee = 0.0;

        if ((float) ($payment->booking_fee ?? 0) > 0) {
            $feeAlreadyRefunded = (float) Payment::where('status', 'refunded')
                ->where('notes', 'like', '%Refund from Payment #' . $payment->id . ' %')
                ->sum('booking_fee');

            $refundFee = BookingFee::refundShareCents(
                BookingFee::toCents($payment->amount),
                BookingFee::toCents($payment->booking_fee),
                BookingFee::toCents($totalAlreadyRefunded),
                BookingFee::toCents($feeAlreadyRefunded),
                BookingFee::toCents($refundAmount)
            ) / 100;
        }

        $cardRefundAmount = $refundFee > 0 ? round((float) $refundAmount + $refundFee, 2) : $refundAmount;

        $giftCardHold = $this->holdGiftCardValue($payment, (float) $refundAmount);

        if ($giftCardHold instanceof JsonResponse) {
            return $giftCardHold;
        }

        $giftCardSettled = false;

        try {
            $account = AuthorizeNetAccount::where('location_id', $payment->location_id)
                ->where('is_active', true)
                ->first();

            if (!$account) {
                return response()->json([
                    'success' => false,
                    'message' => 'No active Authorize.Net account found for this location',
                ], 503);
            }

            $apiLoginId = trim($account->api_login_id);
            $transactionKey = trim($account->transaction_key);
            $environment = $account->isProduction() ? ANetEnvironment::PRODUCTION : ANetEnvironment::SANDBOX;

            $merchantAuthentication = new AnetAPI\MerchantAuthenticationType();
            $merchantAuthentication->setName($apiLoginId);
            $merchantAuthentication->setTransactionKey($transactionKey);

            $lastFour = $payment->card_last_four;

            if (!$lastFour) {
                Log::info('card_last_four missing, fetching from Authorize.Net GetTransactionDetails', [
                    'payment_id' => $payment->id,
                    'transaction_id' => $payment->transaction_id,
                ]);

                try {
                    $detailsRequest = new AnetAPI\GetTransactionDetailsRequest();
                    $detailsRequest->setMerchantAuthentication($merchantAuthentication);
                    $detailsRequest->setTransId($payment->transaction_id);

                    $detailsController = new AnetController\GetTransactionDetailsController($detailsRequest);
                    $detailsResponse = $detailsController->executeWithApiResponse($environment);

                    if ($detailsResponse != null && $detailsResponse->getMessages()->getResultCode() == 'Ok') {
                        $txn = $detailsResponse->getTransaction();
                        if ($txn && $txn->getPayment() && $txn->getPayment()->getCreditCard()) {
                            $maskedCard = $txn->getPayment()->getCreditCard();
                            $lastFour = CardBrand::lastFour($maskedCard->getCardNumber());
                            $cardType = CardBrand::normalize($maskedCard->getCardType());

                            $payment->update(array_filter([
                                'card_last_four' => $lastFour,
                                'card_type' => $cardType,
                            ], fn ($v) => $v !== null));

                            Log::info('card_last_four retrieved and saved from Authorize.Net', [
                                'payment_id' => $payment->id,
                                'card_last_four' => $lastFour,
                                'card_type' => $cardType,
                            ]);
                        }
                    } else {
                        Log::warning('Failed to fetch transaction details from Authorize.Net', [
                            'payment_id' => $payment->id,
                            'transaction_id' => $payment->transaction_id,
                            'error' => $detailsResponse?->getMessages()->getMessage()[0]->getText() ?? 'No response',
                        ]);
                    }
                } catch (\Exception $e) {
                    Log::warning('Exception fetching transaction details', [
                        'payment_id' => $payment->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            if (!$lastFour) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unable to determine card details for this transaction. The card last four digits could not be retrieved from Authorize.Net. Please try voiding the payment instead, or contact support.',
                    'error_code' => 'MISSING_CARD_LAST_FOUR',
                ], 400);
            }

            $creditCard = new AnetAPI\CreditCardType();
            $creditCard->setCardNumber('XXXX' . $lastFour);
            $creditCard->setExpirationDate('XXXX');

            $paymentType = new AnetAPI\PaymentType();
            $paymentType->setCreditCard($creditCard);

            $transactionRequestType = new AnetAPI\TransactionRequestType();
            $transactionRequestType->setTransactionType('refundTransaction');
            $transactionRequestType->setAmount($cardRefundAmount);
            $transactionRequestType->setPayment($paymentType);
            $transactionRequestType->setRefTransId($payment->transaction_id);

            $apiRequest = new AnetAPI\CreateTransactionRequest();
            $apiRequest->setMerchantAuthentication($merchantAuthentication);
            $apiRequest->setTransactionRequest($transactionRequestType);

            $controller = new AnetController\CreateTransactionController($apiRequest);
            $response = app(AuthorizeNetGateway::class)->execute($controller, $environment);

            if ($response != null && $response->getMessages()->getResultCode() == 'Ok') {
                $tresponse = $response->getTransactionResponse();

                if ($tresponse != null && $tresponse->getMessages() != null) {
                    $giftCardSettled = true;
                    $refundTransactionId = $tresponse->getTransId();
                    $isFullRefund = ($refundAmount + $totalAlreadyRefunded) >= $payment->amount;

                    $refundPayment = Payment::create([
                        'payable_id' => $payment->payable_id,
                        'payable_type' => $payment->payable_type,
                        'customer_id' => $payment->customer_id,
                        'reverses_payment_id' => $payment->id,
                        'recorded_by' => \App\Support\StaffActor::id(),
                        'transaction_id' => $refundTransactionId,
                        'amount' => $refundAmount,
                        'booking_fee' => $refundFee,
                        'currency' => $payment->currency ?? 'USD',
                        'method' => 'authorize.net',
                        'status' => 'refunded',
                        'notes' => "Refund from Payment #{$payment->id} "
                            . ($validated['notes'] ?? '' ? " — {$validated['notes']}" : ''),
                        'refunded_at' => now(),
                        'payment_id' => $refundTransactionId,
                        'location_id' => $payment->location_id,
                    ]);

                    $payment->update([
                        'notes' => trim(($payment->notes ?? '') . "\nRefund of " . BookingFee::describe($refundAmount, $refundFee) . " issued → Refund Payment #{$refundPayment->id} (TXN: {$refundTransactionId})"),
                    ]);

                    $this->recordConversion(
                        'refund_issued',
                        $refundPayment,
                        -1 * (float) $refundAmount,
                        ['tracking_id' => 'srv:payment:'.$refundPayment->id.':refund']
                    );

                    Log::info('💰 Authorize.Net refund successful', [
                        'original_payment_id' => $payment->id,
                        'original_transaction_id' => $payment->transaction_id,
                        'refund_payment_id' => $refundPayment->id,
                        'refund_transaction_id' => $refundTransactionId,
                        'refund_amount' => $refundAmount,
                        'booking_fee_refunded' => $refundFee,
                        'card_refund_amount' => (float) $cardRefundAmount,
                        'original_amount' => $payment->amount,
                        'total_refunded' => $totalAlreadyRefunded + $refundAmount,
                        'is_full_refund' => $isFullRefund,
                        'location_id' => $payment->location_id,
                    ]);

                    if ($payment->customer_id) {
                        CustomerNotification::create([
                            'customer_id' => $payment->customer_id,
                            'location_id' => $payment->location_id,
                            'type' => 'payment',
                            'priority' => 'high',
                            'title' => $isFullRefund ? 'Payment Refunded' : 'Partial Refund Processed',
                            'message' => 'A refund of ' . BookingFee::describe($refundAmount, $refundFee) . ' has been processed for your payment.',
                            'status' => 'unread',
                            'action_url' => "/payments/{$refundPayment->id}",
                            'action_text' => 'View Refund',
                            'metadata' => [
                                'original_payment_id' => $payment->id,
                                'refund_payment_id' => $refundPayment->id,
                                'transaction_id' => $payment->transaction_id,
                                'refund_transaction_id' => $refundTransactionId,
                                'refund_amount' => $refundAmount,
                                'original_amount' => $payment->amount,
                                'is_full_refund' => $isFullRefund,
                                'refunded_at' => now()->toDateTimeString(),
                            ],
                        ]);
                    }

                    if ($payment->location_id) {
                        Notification::create([
                            'location_id' => $payment->location_id,
                            'type' => 'payment',
                            'priority' => 'high',
                            'user_id' => auth()->id(),
                            'title' => $isFullRefund ? 'Payment Refunded' : 'Partial Refund Processed',
                            'message' => 'Refund of ' . BookingFee::describe($refundAmount, $refundFee) . " for Payment #{$payment->id} (TXN: {$payment->transaction_id}). Refund Payment #{$refundPayment->id}",
                            'status' => 'unread',
                            'action_url' => "/payments/{$refundPayment->id}",
                            'action_text' => 'View Refund',
                            'metadata' => [
                                'original_payment_id' => $payment->id,
                                'refund_payment_id' => $refundPayment->id,
                                'transaction_id' => $payment->transaction_id,
                                'refund_transaction_id' => $refundTransactionId,
                                'refund_amount' => $refundAmount,
                                'original_amount' => $payment->amount,
                                'customer_id' => $payment->customer_id,
                                'is_full_refund' => $isFullRefund,
                                'refunded_at' => now()->toDateTimeString(),
                            ],
                        ]);
                    }

                    $customerName = $payment->customer
                        ? "{$payment->customer->first_name} {$payment->customer->last_name}"
                        : 'Guest';

                    ActivityLog::log(
                        action: $isFullRefund ? 'Payment Refunded' : 'Payment Partially Refunded',
                        category: 'create',
                        description: 'Refund of ' . BookingFee::describe($refundAmount, $refundFee) . " processed via Authorize.Net for {$customerName}. Refund Payment #{$refundPayment->id}",
                        userId: auth()->id(),
                        locationId: $payment->location_id,
                        entityType: 'payment',
                        entityId: $refundPayment->id,
                        metadata: [
                            'original_payment_id' => $payment->id,
                            'refund_payment_id' => $refundPayment->id,
                            'transaction_id' => $payment->transaction_id,
                            'refund_transaction_id' => $refundTransactionId,
                            'refunded_by' => auth()->user() ? auth()->user()->name ?? auth()->user()->email : 'System',
                            'refunded_at' => now()->toIso8601String(),
                            'payment_details' => [
                                'original_amount' => $payment->amount,
                                'refund_amount' => $refundAmount,
                                'booking_fee_refunded' => $refundFee,
                                'total_refunded' => $totalAlreadyRefunded + $refundAmount,
                                'remaining_balance' => $maxRefundable - $refundAmount,
                                'is_full_refund' => $isFullRefund,
                                'method' => $payment->method,
                            ],
                            'customer' => [
                                'id' => $payment->customer_id,
                                'name' => $customerName,
                            ],
                            'payable' => [
                                'type' => $payment->payable_type,
                                'id' => $payment->payable_id,
                            ],
                            'notes' => $validated['notes'] ?? null,
                        ]
                    );

                    $isCancelled = $validated['cancel'] ?? $isFullRefund;
                    $payable = null;

                    if ($payment->payable_type === Payment::TYPE_BOOKING && $payment->payable_id) {
                        $payable = Booking::withTrashed()->find($payment->payable_id);
                        if ($payable) {
                            if ($isCancelled) {
                                $payable->update([
                                    'status' => 'cancelled',
                                    'payment_status' => 'refunded',
                                    'cancelled_at' => now(),
                                    'amount_paid' => max(0, $payable->amount_paid - $refundAmount),
                                ]);
                                $this->releaseBookingSpace($payable);
                            } else {
                                $payable->update([
                                    'amount_paid' => max(0, $payable->amount_paid - $refundAmount),
                                    'payment_status' => ($payable->amount_paid - $refundAmount) <= 0 ? 'refunded' : 'partial',
                                ]);
                            }

                            try {
                                $gcalService = new GoogleCalendarService($payable->location_id);
                                if ($gcalService->isConnected()) {
                                    $gcalService->updateEventFromBooking($payable->fresh());
                                }
                            } catch (\Exception $e) {
                                Log::warning('Google Calendar sync failed on refund', ['booking_id' => $payable->id, 'error' => $e->getMessage()]);
                            }

                            if ($isCancelled) {
                                try {
                                    $emailService = app(EmailNotificationService::class);
                                    $emailService->triggerBookingNotification($payable, EmailNotification::TRIGGER_BOOKING_CANCELLED);
                                    Log::info('Booking cancellation email sent via service', ['booking_id' => $payable->id]);
                                } catch (\Exception $e) {
                                    Log::error('Failed to send booking cancellation email', ['error' => $e->getMessage(), 'booking_id' => $payable->id]);
                                }
                            }
                        }
                    } elseif ($payment->payable_type === Payment::TYPE_ATTRACTION_PURCHASE && $payment->payable_id) {
                        $payable = AttractionPurchase::withTrashed()->find($payment->payable_id);
                        if ($payable) {
                            if ($isCancelled) {
                                $payable->update([
                                    'status' => $isFullRefund ? AttractionPurchase::STATUS_REFUNDED : AttractionPurchase::STATUS_CANCELLED,
                                    'amount_paid' => max(0, $payable->amount_paid - $refundAmount),
                                ]);
                            } else {
                                $newAmountPaid = max(0, $payable->amount_paid - $refundAmount);
                                $payable->update([
                                    'amount_paid' => $newAmountPaid,
                                    'status' => $newAmountPaid <= 0
                                        ? AttractionPurchase::STATUS_REFUNDED
                                        : (in_array($payable->status, [AttractionPurchase::STATUS_CANCELLED, AttractionPurchase::STATUS_REFUNDED], true) ? $payable->status : AttractionPurchase::STATUS_CONFIRMED),
                                ]);
                            }

                            if ($isCancelled) {
                                try {
                                    $emailService = app(EmailNotificationService::class);
                                    $emailService->triggerPurchaseNotification($payable, EmailNotification::TRIGGER_PURCHASE_CANCELLED);
                                    Log::info('Attraction purchase cancellation email sent via service', ['purchase_id' => $payable->id]);
                                } catch (\Exception $e) {
                                    Log::error('Failed to send attraction purchase cancellation email', ['error' => $e->getMessage(), 'purchase_id' => $payable->id]);
                                }
                            }
                        }
                    } elseif ($payment->payable_type === Payment::TYPE_EVENT_PURCHASE && $payment->payable_id) {
                        $payable = EventPurchase::withTrashed()->find($payment->payable_id);
                        if ($payable) {
                            $newAmountPaid = max(0, $payable->amount_paid - $refundAmount);
                            $payable->update([
                                'amount_paid' => $newAmountPaid,
                                'payment_status' => $newAmountPaid <= 0 ? 'refunded' : 'partial',
                                'status' => $isCancelled ? 'cancelled' : $payable->status,
                                'cancelled_at' => $isCancelled ? now() : $payable->cancelled_at,
                            ]);
                        }
                    } elseif ($payment->payable_type === Payment::TYPE_TICKET_ORDER && $payment->payable_id) {
                        $payable = TicketOrder::withTrashed()->find($payment->payable_id);
                        if ($payable) {
                            $payable = app(TicketOrderService::class)->applyRefund($payable, (float) $refundAmount, (bool) $isCancelled);
                        }
                    } elseif ($payment->payable_type === Payment::TYPE_GIFT_CARD && $payment->payable_id) {
                        $payable = GiftCard::find($payment->payable_id);
                    }

                    if ($isCancelled && $payable) {
                        $this->reverseGiftCardFor($payable, $payment->payable_type, 'payment_refunded');
                        try {
                            app(\App\Services\MembershipBenefitService::class)
                                ->reverseForRedeemable($payable, 'payment_refunded');
                        } catch (\Throwable $e) {
                            Log::warning('Failed to reverse membership redemptions on refund', [
                                'payable_type' => $payment->payable_type,
                                'payable_id'   => $payment->payable_id,
                                'error'        => $e->getMessage(),
                            ]);
                        }
                    }

                    try {
                        $emailService = app(EmailNotificationService::class);
                        $emailService->triggerPaymentNotification($refundPayment, EmailNotification::TRIGGER_PAYMENT_REFUNDED);
                    } catch (\Exception $e) {
                        Log::error('Failed to send payment refunded email', ['error' => $e->getMessage(), 'payment_id' => $refundPayment->id]);
                    }

                    return response()->json([
                        'success' => true,
                        'message' => $isFullRefund ? 'Full refund processed successfully' : 'Partial refund processed successfully',
                        'data' => [
                            'original_payment' => $payment->fresh(),
                            'refund_payment' => $refundPayment->fresh(),
                        ],
                        'refund_transaction_id' => $refundTransactionId,
                        'refund_amount' => $refundAmount,
                        'booking_fee_refunded' => $refundFee,
                        'card_refund_amount' => (float) $cardRefundAmount,
                        'total_refunded' => $totalAlreadyRefunded + $refundAmount,
                        'remaining_balance' => $maxRefundable - $refundAmount,
                        'is_full_refund' => $isFullRefund,
                        'payable_cancelled' => $isCancelled,
                        'payable' => $payable?->fresh(),
                    ]);
                } else {
                    $errorMessage = 'Refund transaction failed';
                    $errorCode = null;
                    if ($tresponse && $tresponse->getErrors() != null) {
                        $errorCode = $tresponse->getErrors()[0]->getErrorCode();
                        $errorMessage = $tresponse->getErrors()[0]->getErrorText();
                    }

                    Log::warning('Authorize.Net refund transaction failed', [
                        'error' => $errorMessage,
                        'error_code' => $errorCode,
                        'transaction_id' => $payment->transaction_id,
                        'location_id' => $payment->location_id,
                    ]);

                    return response()->json([
                        'success' => false,
                        'message' => $errorMessage,
                        'error_code' => $errorCode,
                    ], 400);
                }
            } else {
                $errorMessage = 'Unknown error';
                $errorCode = null;
                $transactionErrorCode = null;
                $transactionErrorText = null;

                if ($response != null) {
                    $errorMessages = $response->getMessages()->getMessage();
                    $errorCode = $errorMessages[0]->getCode();
                    $errorMessage = $errorMessages[0]->getText();

                    $tresponse = $response->getTransactionResponse();
                    if ($tresponse && $tresponse->getErrors() != null) {
                        $transactionErrorCode = $tresponse->getErrors()[0]->getErrorCode();
                        $transactionErrorText = $tresponse->getErrors()[0]->getErrorText();
                    }
                }

                Log::error('Authorize.Net refund API error', [
                    'error' => $errorMessage,
                    'error_code' => $errorCode,
                    'transaction_error_code' => $transactionErrorCode,
                    'transaction_error_text' => $transactionErrorText,
                    'transaction_id' => $payment->transaction_id,
                    'location_id' => $payment->location_id,
                ]);

                $isUnsettledError = $errorCode === 'E00027';
                $isPartialRefund = $refundAmount < $payment->amount;

                if ($isUnsettledError && !$isPartialRefund && $totalAlreadyRefunded <= 0) {
                    Log::info('Refund failed (likely unsettled transaction), attempting void instead', [
                        'payment_id' => $payment->id,
                        'transaction_id' => $payment->transaction_id,
                    ]);

                    $voidTransactionRequestType = new AnetAPI\TransactionRequestType();
                    $voidTransactionRequestType->setTransactionType('voidTransaction');
                    $voidTransactionRequestType->setRefTransId($payment->transaction_id);

                    $voidApiRequest = new AnetAPI\CreateTransactionRequest();
                    $voidApiRequest->setMerchantAuthentication($merchantAuthentication);
                    $voidApiRequest->setTransactionRequest($voidTransactionRequestType);

                    $voidController = new AnetController\CreateTransactionController($voidApiRequest);
                    $voidResponse = app(AuthorizeNetGateway::class)->execute($voidController, $environment);

                    if ($voidResponse != null && $voidResponse->getMessages()->getResultCode() == 'Ok') {
                        $voidTresponse = $voidResponse->getTransactionResponse();
                        if ($voidTresponse != null && $voidTresponse->getMessages() != null) {
                            $giftCardSettled = true;
                            Log::info('Void fallback successful (unsettled refund → void)', [
                                'payment_id' => $payment->id,
                                'transaction_id' => $payment->transaction_id,
                            ]);

                            $payment->update([
                                'status' => 'voided',
                                'refunded_at' => now(),
                            ]);

                            $voidPayment = Payment::create([
                                'payable_id' => $payment->payable_id,
                                'payable_type' => $payment->payable_type,
                                'customer_id' => $payment->customer_id,
                                'reverses_payment_id' => $payment->id,
                                'recorded_by' => \App\Support\StaffActor::id(),
                                'transaction_id' => 'VOID-' . $payment->transaction_id,
                                'amount' => $payment->amount,
                                'booking_fee' => (float) ($payment->booking_fee ?? 0),
                                'currency' => $payment->currency ?? 'USD',
                                'method' => 'authorize.net',
                                'status' => 'voided',
                                'notes' => "Void of Payment #{$payment->id} (auto: refund failed, transaction unsettled)",
                                'refunded_at' => now(),
                                'payment_id' => 'VOID-' . ($payment->payment_id ?? $payment->transaction_id),
                                'location_id' => $payment->location_id,
                            ]);

                            $payment->update([
                                'notes' => trim(($payment->notes ?? '') . "\nTransaction voided (auto-fallback from refund) → Void Payment #{$voidPayment->id}"),
                            ]);

                            $payable = null;
                            if ($payment->payable_type === Payment::TYPE_BOOKING && $payment->payable_id) {
                                $payable = Booking::withTrashed()->find($payment->payable_id);
                                if ($payable) {
                                    $payable->update([
                                        'status' => 'cancelled',
                                        'payment_status' => 'voided',
                                        'cancelled_at' => now(),
                                        'amount_paid' => max(0, $payable->amount_paid - $payment->amount),
                                    ]);
                                    $this->releaseBookingSpace($payable);
                                }
                            } elseif ($payment->payable_type === Payment::TYPE_ATTRACTION_PURCHASE && $payment->payable_id) {
                                $payable = AttractionPurchase::withTrashed()->find($payment->payable_id);
                                if ($payable) {
                                    $payable->update([
                                        'status' => AttractionPurchase::STATUS_REFUNDED,
                                        'amount_paid' => max(0, $payable->amount_paid - $payment->amount),
                                    ]);
                                }
                            } elseif ($payment->payable_type === Payment::TYPE_EVENT_PURCHASE && $payment->payable_id) {
                                $payable = EventPurchase::withTrashed()->find($payment->payable_id);
                                if ($payable) {
                                    $payable->update([
                                        'amount_paid' => max(0, $payable->amount_paid - $payment->amount),
                                        'payment_status' => 'voided',
                                        'status' => 'cancelled',
                                        'cancelled_at' => now(),
                                    ]);
                                }
                            } elseif ($payment->payable_type === Payment::TYPE_TICKET_ORDER && $payment->payable_id) {
                                $payable = TicketOrder::withTrashed()->find($payment->payable_id);
                                if ($payable) {
                                    $payable = app(TicketOrderService::class)->applyRefund($payable, (float) $payment->amount, false, 'void');
                                }
                            } elseif ($payment->payable_type === Payment::TYPE_GIFT_CARD && $payment->payable_id) {
                                $payable = GiftCard::find($payment->payable_id);
                            }

                            if ($payable) {
                                $this->reverseGiftCardFor($payable, $payment->payable_type, 'payment_voided');
                                try {
                                    app(\App\Services\MembershipBenefitService::class)
                                        ->reverseForRedeemable($payable, 'payment_voided');
                                } catch (\Throwable $e) {
                                    Log::warning('Failed to reverse membership redemptions on void fallback', [
                                        'payable_type' => $payment->payable_type,
                                        'payable_id'   => $payment->payable_id,
                                        'error'        => $e->getMessage(),
                                    ]);
                                }
                            }

                            return response()->json([
                                'success' => true,
                                'message' => 'Transaction was unsettled — voided successfully instead of refunded',
                                'data' => [
                                    'original_payment' => $payment->fresh(),
                                    'void_payment' => $voidPayment->fresh(),
                                ],
                                'void_amount' => $payment->amount,
                                'booking_fee_voided' => (float) ($payment->booking_fee ?? 0),
                                'was_void_fallback' => true,
                                'payable_cancelled' => $payable !== null && $payable->status === 'cancelled',
                                'payable' => $payable?->fresh(),
                            ]);
                        }
                    }

                    $voidErrorMessage = 'Unknown void error';
                    $voidErrorCode = null;
                    if ($voidResponse != null) {
                        $voidMessages = $voidResponse->getMessages()->getMessage();
                        $voidErrorCode = $voidMessages[0]->getCode();
                        $voidErrorMessage = $voidMessages[0]->getText();
                        $voidTresponse = $voidResponse->getTransactionResponse();
                        if ($voidTresponse && $voidTresponse->getErrors() != null) {
                            $voidErrorCode = $voidTresponse->getErrors()[0]->getErrorCode();
                            $voidErrorMessage = $voidTresponse->getErrors()[0]->getErrorText();
                        }
                    }

                    Log::warning('Void fallback also failed', [
                        'payment_id' => $payment->id,
                        'transaction_id' => $payment->transaction_id,
                        'void_error' => $voidErrorMessage,
                        'void_error_code' => $voidErrorCode,
                    ]);
                }

                $userMessage = $errorMessage;
                if ($isUnsettledError && $isPartialRefund) {
                    $userMessage = 'This transaction has not settled yet (takes up to 24-48 hours). Partial refunds are not available for unsettled transactions. You can void the full payment instead.';
                } elseif ($isUnsettledError) {
                    $userMessage = 'This transaction has not settled yet and could not be voided automatically. Please try voiding the payment manually or wait 24-48 hours and retry the refund.';
                }

                return response()->json([
                    'success' => false,
                    'message' => $userMessage,
                    'error_code' => $errorCode,
                    'transaction_error_code' => $transactionErrorCode,
                    'is_unsettled' => $isUnsettledError,
                ], 400);
            }
        } catch (\Illuminate\Contracts\Encryption\DecryptException $e) {
            Log::error('Refund - credential decryption failed', [
                'error' => $e->getMessage(),
                'location_id' => $payment->location_id,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Payment configuration error. Please contact support.',
                'error_code' => 'DECRYPTION_FAILED',
            ], 500);
        } catch (\Exception $e) {
            Log::error('Refund processing exception', [
                'error' => $e->getMessage(),
                'transaction_id' => $payment->transaction_id,
                'location_id' => $payment->location_id,
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Refund processing failed: ' . $e->getMessage(),
            ], 500);
        } finally {
            if (is_array($giftCardHold) && ! $giftCardSettled) {
                $this->releaseGiftCardHold($payment, $giftCardHold);
            }
        }
    }

    public function manualRefund(Request $request, Payment $payment): JsonResponse
    {
        if ($denied = $this->denyForeignPayment($payment)) {
            return $denied;
        }

        $validated = $request->validate([
            'amount' => 'sometimes|numeric|min:0.01',
            'notes' => 'required|string|max:1000',
            'cancel' => 'sometimes|boolean',
        ]);

        if ($payment->status !== 'completed') {
            return response()->json(['success' => false, 'message' => 'Only completed payments can be refunded'], 400);
        }

        if ($payment->method === 'authorize.net') {
            return response()->json(['success' => false, 'message' => 'Authorize.Net payments must be refunded through the /refund endpoint'], 400);
        }

        $refundAmount = $validated['amount'] ?? $payment->amount;

        $totalAlreadyRefunded = Payment::where('status', 'refunded')
            ->where('notes', 'like', '%Refund from Payment #' . $payment->id . ' %')
            ->sum('amount');

        $maxRefundable = round($payment->amount - $totalAlreadyRefunded, 2);

        if ($refundAmount > $maxRefundable) {
            return response()->json([
                'success' => false,
                'message' => $maxRefundable <= 0
                    ? 'This payment has already been fully refunded'
                    : 'Refund amount cannot exceed the remaining refundable balance of $' . number_format($maxRefundable, 2),
                'data' => [
                    'original_amount' => (float) $payment->amount,
                    'total_already_refunded' => $totalAlreadyRefunded,
                    'max_refundable' => $maxRefundable,
                ],
            ], 400);
        }

        $giftCardHold = $this->holdGiftCardValue($payment, (float) $refundAmount);

        if ($giftCardHold instanceof JsonResponse) {
            return $giftCardHold;
        }

        $isFullRefund = ($refundAmount + $totalAlreadyRefunded) >= $payment->amount;

        try {
            $refundPayment = Payment::create([
                'payable_id' => $payment->payable_id,
                'payable_type' => $payment->payable_type,
                'customer_id' => $payment->customer_id,
                'reverses_payment_id' => $payment->id,
                'recorded_by' => \App\Support\StaffActor::id(),
                'transaction_id' => 'REFUND-' . $payment->transaction_id . '-' . strtoupper(Str::random(4)),
                'amount' => $refundAmount,
                'currency' => $payment->currency ?? 'USD',
                'method' => $payment->method,
                'status' => 'refunded',
                'notes' => "Refund from Payment #{$payment->id} (Original TXN: {$payment->transaction_id}) — {$validated['notes']}",
                'refunded_at' => now(),
                'payment_id' => null,
                'location_id' => $payment->location_id,
            ]);
        } catch (\Throwable $e) {
            if (is_array($giftCardHold)) {
                $this->releaseGiftCardHold($payment, $giftCardHold);
            }

            throw $e;
        }

        $payment->update([
            'notes' => trim(($payment->notes ?? '') . "\nManual refund of $" . number_format($refundAmount, 2) . " issued → Refund Payment #{$refundPayment->id}"),
        ]);

        $this->recordConversion(
            'refund_issued',
            $refundPayment,
            -1 * (float) $refundAmount,
            ['tracking_id' => 'srv:payment:'.$refundPayment->id.':manual_refund']
        );

        Log::info('💰 Manual refund processed', [
            'original_payment_id' => $payment->id,
            'refund_payment_id' => $refundPayment->id,
            'refund_amount' => $refundAmount,
            'original_amount' => $payment->amount,
            'total_refunded' => $totalAlreadyRefunded + $refundAmount,
            'is_full_refund' => $isFullRefund,
            'method' => $payment->method,
            'location_id' => $payment->location_id,
        ]);

        if ($payment->customer_id) {
            CustomerNotification::create([
                'customer_id' => $payment->customer_id,
                'location_id' => $payment->location_id,
                'type' => 'payment',
                'priority' => 'high',
                'title' => $isFullRefund ? 'Payment Refunded' : 'Partial Refund Processed',
                'message' => "A refund of $" . number_format($refundAmount, 2) . " has been processed for your {$payment->method} payment.",
                'status' => 'unread',
                'action_url' => "/payments/{$refundPayment->id}",
                'action_text' => 'View Refund',
                'metadata' => [
                    'original_payment_id' => $payment->id,
                    'refund_payment_id' => $refundPayment->id,
                    'refund_amount' => $refundAmount,
                    'original_amount' => $payment->amount,
                    'is_full_refund' => $isFullRefund,
                    'method' => $payment->method,
                    'refunded_at' => now()->toDateTimeString(),
                ],
            ]);
        }

        if ($payment->location_id) {
            Notification::create([
                'location_id' => $payment->location_id,
                'type' => 'payment',
                'priority' => 'high',
                'user_id' => auth()->id(),
                'title' => $isFullRefund ? 'Manual Refund Processed' : 'Manual Partial Refund Processed',
                'message' => "Manual refund of $" . number_format($refundAmount, 2) . " ({$payment->method}) for Payment #{$payment->id}. Refund Payment #{$refundPayment->id}",
                'status' => 'unread',
                'action_url' => "/payments/{$refundPayment->id}",
                'action_text' => 'View Refund',
                'metadata' => [
                    'original_payment_id' => $payment->id,
                    'refund_payment_id' => $refundPayment->id,
                    'refund_amount' => $refundAmount,
                    'original_amount' => $payment->amount,
                    'customer_id' => $payment->customer_id,
                    'is_full_refund' => $isFullRefund,
                    'method' => $payment->method,
                    'refunded_at' => now()->toDateTimeString(),
                ],
            ]);
        }

        $customerName = $payment->customer
            ? "{$payment->customer->first_name} {$payment->customer->last_name}"
            : 'Guest';

        ActivityLog::log(
            action: $isFullRefund ? 'Manual Payment Refund' : 'Manual Partial Payment Refund',
            category: 'create',
            description: "Manual refund of $" . number_format($refundAmount, 2) . " ({$payment->method}) for {$customerName}. Refund Payment #{$refundPayment->id}",
            userId: auth()->id(),
            locationId: $payment->location_id,
            entityType: 'payment',
            entityId: $refundPayment->id,
            metadata: [
                'original_payment_id' => $payment->id,
                'refund_payment_id' => $refundPayment->id,
                'transaction_id' => $payment->transaction_id,
                'refunded_by' => auth()->user() ? auth()->user()->name ?? auth()->user()->email : 'System',
                'refunded_at' => now()->toIso8601String(),
                'payment_details' => [
                    'original_amount' => $payment->amount,
                    'refund_amount' => $refundAmount,
                    'total_refunded' => $totalAlreadyRefunded + $refundAmount,
                    'remaining_balance' => $maxRefundable - $refundAmount,
                    'is_full_refund' => $isFullRefund,
                    'method' => $payment->method,
                ],
                'customer' => [
                    'id' => $payment->customer_id,
                    'name' => $customerName,
                ],
                'payable' => [
                    'type' => $payment->payable_type,
                    'id' => $payment->payable_id,
                ],
                'notes' => $validated['notes'],
            ]
        );

        $isCancelled = $validated['cancel'] ?? $isFullRefund;
        $payable = null;

        if ($payment->payable_type === Payment::TYPE_BOOKING && $payment->payable_id) {
            $payable = Booking::withTrashed()->find($payment->payable_id);
            if ($payable) {
                if ($isCancelled) {
                    $payable->update([
                        'status' => 'cancelled',
                        'payment_status' => 'refunded',
                        'cancelled_at' => now(),
                        'amount_paid' => max(0, $payable->amount_paid - $refundAmount),
                    ]);
                    $this->releaseBookingSpace($payable);
                } else {
                    $payable->update([
                        'amount_paid' => max(0, $payable->amount_paid - $refundAmount),
                        'payment_status' => ($payable->amount_paid - $refundAmount) <= 0 ? 'refunded' : 'partial',
                    ]);
                }

                try {
                    $gcalService = new GoogleCalendarService($payable->location_id);
                    if ($gcalService->isConnected()) {
                        $gcalService->updateEventFromBooking($payable->fresh());
                    }
                } catch (\Exception $e) {
                    Log::warning('Google Calendar sync failed on manual refund', ['booking_id' => $payable->id, 'error' => $e->getMessage()]);
                }

                if ($isCancelled) {
                    try {
                        $emailService = app(EmailNotificationService::class);
                        $emailService->triggerBookingNotification($payable, EmailNotification::TRIGGER_BOOKING_CANCELLED);
                        Log::info('Booking cancellation email sent via service (manual refund)', ['booking_id' => $payable->id]);
                    } catch (\Exception $e) {
                        Log::error('Failed to send booking cancellation email (manual refund)', ['error' => $e->getMessage(), 'booking_id' => $payable->id]);
                    }
                }
            }
        } elseif ($payment->payable_type === Payment::TYPE_ATTRACTION_PURCHASE && $payment->payable_id) {
            $payable = AttractionPurchase::withTrashed()->find($payment->payable_id);
            if ($payable) {
                if ($isCancelled) {
                    $payable->update([
                        'status' => $isFullRefund ? AttractionPurchase::STATUS_REFUNDED : AttractionPurchase::STATUS_CANCELLED,
                        'amount_paid' => max(0, $payable->amount_paid - $refundAmount),
                    ]);
                } else {
                    $newAmountPaid = max(0, $payable->amount_paid - $refundAmount);
                    $payable->update([
                        'amount_paid' => $newAmountPaid,
                        'status' => $newAmountPaid <= 0
                            ? AttractionPurchase::STATUS_REFUNDED
                            : (in_array($payable->status, [AttractionPurchase::STATUS_CANCELLED, AttractionPurchase::STATUS_REFUNDED], true) ? $payable->status : AttractionPurchase::STATUS_CONFIRMED),
                    ]);
                }

                if ($isCancelled) {
                    try {
                        $emailService = app(EmailNotificationService::class);
                        $emailService->triggerPurchaseNotification($payable, EmailNotification::TRIGGER_PURCHASE_CANCELLED);
                        Log::info('Attraction purchase cancellation email sent via service (manual refund)', ['purchase_id' => $payable->id]);
                    } catch (\Exception $e) {
                        Log::error('Failed to send attraction purchase cancellation email (manual refund)', ['error' => $e->getMessage(), 'purchase_id' => $payable->id]);
                    }
                }
            }
        } elseif ($payment->payable_type === Payment::TYPE_EVENT_PURCHASE && $payment->payable_id) {
            $payable = EventPurchase::withTrashed()->find($payment->payable_id);
            if ($payable) {
                $newAmountPaid = max(0, $payable->amount_paid - $refundAmount);
                $payable->update([
                    'amount_paid' => $newAmountPaid,
                    'payment_status' => $newAmountPaid <= 0 ? 'refunded' : 'partial',
                    'status' => $isCancelled ? 'cancelled' : $payable->status,
                    'cancelled_at' => $isCancelled ? now() : $payable->cancelled_at,
                ]);
            }
        } elseif ($payment->payable_type === Payment::TYPE_TICKET_ORDER && $payment->payable_id) {
            $payable = TicketOrder::withTrashed()->find($payment->payable_id);
            if ($payable) {
                $payable = app(TicketOrderService::class)->applyRefund($payable, (float) $refundAmount, (bool) $isCancelled);
            }
        } elseif ($payment->payable_type === Payment::TYPE_GIFT_CARD && $payment->payable_id) {
            $payable = GiftCard::find($payment->payable_id);
        }

        if ($isCancelled && $payable) {
            $this->reverseGiftCardFor($payable->fresh() ?? $payable, $payment->payable_type, 'manual_refund_cancelled');

            try {
                app(\App\Services\MembershipBenefitService::class)
                    ->reverseForRedeemable($payable, 'manual_refund_cancelled');
            } catch (\Throwable $e) {
                Log::warning('Failed to reverse membership redemptions on manual refund', [
                    'payable_type' => $payment->payable_type,
                    'payable_id'   => $payment->payable_id,
                    'error'        => $e->getMessage(),
                ]);
            }
        }

        try {
            $emailService = app(EmailNotificationService::class);
            $emailService->triggerPaymentNotification($refundPayment, EmailNotification::TRIGGER_PAYMENT_REFUNDED);
        } catch (\Exception $e) {
            Log::error('Failed to send payment refunded email (manual refund)', ['error' => $e->getMessage(), 'payment_id' => $refundPayment->id]);
        }

        return response()->json([
            'success' => true,
            'message' => $isFullRefund ? 'Full manual refund processed successfully' : 'Partial manual refund processed successfully',
            'data' => [
                'original_payment' => $payment->fresh(),
                'refund_payment' => $refundPayment->fresh(),
            ],
            'refund_amount' => $refundAmount,
            'total_refunded' => $totalAlreadyRefunded + $refundAmount,
            'remaining_balance' => $maxRefundable - $refundAmount,
            'is_full_refund' => $isFullRefund,
            'payable_cancelled' => $isCancelled,
            'payable' => $payable?->fresh(),
        ]);
    }

    public function voidTransaction(Payment $payment): JsonResponse
    {
        if ($denied = $this->denyForeignPayment($payment)) {
            return $denied;
        }

        if (!in_array($payment->status, ['completed', 'pending'])) {
            return response()->json(['success' => false, 'message' => 'Only completed or pending payments can be voided'], 400);
        }

        if ($payment->method !== 'authorize.net') {
            return response()->json(['success' => false, 'message' => 'Only Authorize.Net payments can be voided through this endpoint'], 400);
        }

        $giftCardHold = $this->holdGiftCardValue($payment, (float) $payment->amount, true);

        if ($giftCardHold instanceof JsonResponse) {
            return $giftCardHold;
        }

        $giftCardSettled = false;

        try {
            $account = AuthorizeNetAccount::where('location_id', $payment->location_id)
                ->where('is_active', true)
                ->first();

            if (!$account) {
                return response()->json([
                    'success' => false,
                    'message' => 'No active Authorize.Net account found for this location',
                ], 503);
            }

            $apiLoginId = trim($account->api_login_id);
            $transactionKey = trim($account->transaction_key);
            $environment = $account->isProduction() ? ANetEnvironment::PRODUCTION : ANetEnvironment::SANDBOX;

            $merchantAuthentication = new AnetAPI\MerchantAuthenticationType();
            $merchantAuthentication->setName($apiLoginId);
            $merchantAuthentication->setTransactionKey($transactionKey);

            $transactionRequestType = new AnetAPI\TransactionRequestType();
            $transactionRequestType->setTransactionType('voidTransaction');
            $transactionRequestType->setRefTransId($payment->transaction_id);

            $apiRequest = new AnetAPI\CreateTransactionRequest();
            $apiRequest->setMerchantAuthentication($merchantAuthentication);
            $apiRequest->setTransactionRequest($transactionRequestType);

            $controller = new AnetController\CreateTransactionController($apiRequest);
            $response = app(AuthorizeNetGateway::class)->execute($controller, $environment);

            if ($response != null && $response->getMessages()->getResultCode() == 'Ok') {
                $tresponse = $response->getTransactionResponse();

                if ($tresponse != null && $tresponse->getMessages() != null) {
                    $giftCardSettled = true;
                    $previousStatus = $payment->status;
                    $voidAmount = $payment->amount;
                    $voidFee = (float) ($payment->booking_fee ?? 0);

                    $payment->update([
                        'status' => 'voided',
                        'refunded_at' => now(),
                    ]);

                    $voidPayment = Payment::create([
                        'payable_id' => $payment->payable_id,
                        'payable_type' => $payment->payable_type,
                        'customer_id' => $payment->customer_id,
                        'reverses_payment_id' => $payment->id,
                        'recorded_by' => \App\Support\StaffActor::id(),
                        'transaction_id' => 'VOID-' . $payment->transaction_id,
                        'amount' => $voidAmount,
                        'booking_fee' => $voidFee,
                        'currency' => $payment->currency ?? 'USD',
                        'method' => 'authorize.net',
                        'status' => 'voided',
                        'notes' => "Void of Payment #{$payment->id} (Original TXN: {$payment->transaction_id})",
                        'refunded_at' => now(),
                        'payment_id' => 'VOID-' . ($payment->payment_id ?? $payment->transaction_id),
                        'location_id' => $payment->location_id,
                    ]);

                    $payment->update([
                        'notes' => trim(($payment->notes ?? '') . "\nTransaction voided → Void Payment #{$voidPayment->id}"),
                    ]);

                    Log::info('🚫 Authorize.Net void successful', [
                        'original_payment_id' => $payment->id,
                        'void_payment_id' => $voidPayment->id,
                        'transaction_id' => $payment->transaction_id,
                        'amount' => $voidAmount,
                        'location_id' => $payment->location_id,
                    ]);

                    if ($payment->customer_id) {
                        CustomerNotification::create([
                            'customer_id' => $payment->customer_id,
                            'location_id' => $payment->location_id,
                            'type' => 'payment',
                            'priority' => 'high',
                            'title' => 'Payment Voided',
                            'message' => 'Your payment of ' . BookingFee::describe($voidAmount, $voidFee) . ' has been voided.',
                            'status' => 'unread',
                            'action_url' => "/payments/{$voidPayment->id}",
                            'action_text' => 'View Details',
                            'metadata' => [
                                'original_payment_id' => $payment->id,
                                'void_payment_id' => $voidPayment->id,
                                'transaction_id' => $payment->transaction_id,
                                'amount' => $voidAmount,
                                'voided_at' => now()->toDateTimeString(),
                            ],
                        ]);
                    }

                    if ($payment->location_id) {
                        Notification::create([
                            'location_id' => $payment->location_id,
                            'type' => 'payment',
                            'priority' => 'high',
                            'user_id' => auth()->id(),
                            'title' => 'Payment Voided',
                            'message' => "Payment #{$payment->id} of " . BookingFee::describe($voidAmount, $voidFee) . " has been voided. Void Payment #{$voidPayment->id}",
                            'status' => 'unread',
                            'action_url' => "/payments/{$voidPayment->id}",
                            'action_text' => 'View Details',
                            'metadata' => [
                                'original_payment_id' => $payment->id,
                                'void_payment_id' => $voidPayment->id,
                                'transaction_id' => $payment->transaction_id,
                                'amount' => $voidAmount,
                                'customer_id' => $payment->customer_id,
                                'voided_at' => now()->toDateTimeString(),
                            ],
                        ]);
                    }

                    $customerName = $payment->customer
                        ? "{$payment->customer->first_name} {$payment->customer->last_name}"
                        : 'Guest';

                    ActivityLog::log(
                        action: 'Payment Voided',
                        category: 'create',
                        description: "Payment #{$payment->id} of " . BookingFee::describe($voidAmount, $voidFee) . " voided via Authorize.Net for {$customerName}. Void Payment #{$voidPayment->id}",
                        userId: auth()->id(),
                        locationId: $payment->location_id,
                        entityType: 'payment',
                        entityId: $voidPayment->id,
                        metadata: [
                            'original_payment_id' => $payment->id,
                            'void_payment_id' => $voidPayment->id,
                            'transaction_id' => $payment->transaction_id,
                            'voided_by' => auth()->user() ? auth()->user()->name ?? auth()->user()->email : 'System',
                            'voided_at' => now()->toIso8601String(),
                            'payment_details' => [
                                'amount' => $voidAmount,
                                'method' => $payment->method,
                                'original_status' => $previousStatus,
                                'new_status' => 'voided',
                            ],
                            'customer' => [
                                'id' => $payment->customer_id,
                                'name' => $customerName,
                            ],
                            'payable' => [
                                'type' => $payment->payable_type,
                                'id' => $payment->payable_id,
                            ],
                        ]
                    );

                    $payable = null;

                    if ($payment->payable_type === Payment::TYPE_BOOKING && $payment->payable_id) {
                        $payable = Booking::withTrashed()->find($payment->payable_id);
                        if ($payable) {
                            $payable->update([
                                'status' => 'cancelled',
                                'payment_status' => 'voided',
                                'cancelled_at' => now(),
                                'amount_paid' => max(0, $payable->amount_paid - $voidAmount),
                            ]);
                            $this->releaseBookingSpace($payable);

                            try {
                                $gcalService = new GoogleCalendarService($payable->location_id);
                                if ($gcalService->isConnected()) {
                                    $gcalService->updateEventFromBooking($payable->fresh());
                                }
                            } catch (\Exception $e) {
                                Log::warning('Google Calendar sync failed on void', ['booking_id' => $payable->id, 'error' => $e->getMessage()]);
                            }

                            try {
                                $emailService = app(EmailNotificationService::class);
                                $emailService->triggerBookingNotification($payable, EmailNotification::TRIGGER_BOOKING_CANCELLED);
                                Log::info('Booking void cancellation email sent via service', ['booking_id' => $payable->id]);
                            } catch (\Exception $e) {
                                Log::error('Failed to send booking void cancellation email', ['error' => $e->getMessage(), 'booking_id' => $payable->id]);
                            }
                        }
                    } elseif ($payment->payable_type === Payment::TYPE_ATTRACTION_PURCHASE && $payment->payable_id) {
                        $payable = AttractionPurchase::withTrashed()->find($payment->payable_id);
                        if ($payable) {
                            $newAmountPaid = max(0, $payable->amount_paid - $voidAmount);
                            $payable->update([
                                'status' => $newAmountPaid <= 0 ? AttractionPurchase::STATUS_REFUNDED : AttractionPurchase::STATUS_PENDING,
                                'amount_paid' => $newAmountPaid,
                            ]);

                            try {
                                $emailService = app(EmailNotificationService::class);
                                $emailService->triggerPurchaseNotification($payable, EmailNotification::TRIGGER_PURCHASE_CANCELLED);
                                Log::info('Attraction purchase void cancellation email sent via service', ['purchase_id' => $payable->id]);
                            } catch (\Exception $e) {
                                Log::error('Failed to send attraction purchase void cancellation email', ['error' => $e->getMessage(), 'purchase_id' => $payable->id]);
                            }
                        }
                    } elseif ($payment->payable_type === Payment::TYPE_EVENT_PURCHASE && $payment->payable_id) {
                        $payable = EventPurchase::withTrashed()->find($payment->payable_id);
                        if ($payable) {
                            $newAmountPaid = max(0, $payable->amount_paid - $voidAmount);
                            $payable->update([
                                'amount_paid' => $newAmountPaid,
                                'payment_status' => 'voided',
                                'status' => 'cancelled',
                                'cancelled_at' => now(),
                            ]);
                        }
                    } elseif ($payment->payable_type === Payment::TYPE_TICKET_ORDER && $payment->payable_id) {
                        $payable = TicketOrder::withTrashed()->find($payment->payable_id);
                        if ($payable) {
                            $payable = app(TicketOrderService::class)->applyRefund($payable, (float) $voidAmount, false, 'void');
                        }
                    } elseif ($payment->payable_type === Payment::TYPE_GIFT_CARD && $payment->payable_id) {
                        $payable = GiftCard::find($payment->payable_id);
                    }

                    if ($payable) {
                        $this->reverseGiftCardFor($payable, $payment->payable_type, 'payment_voided');
                        try {
                            app(\App\Services\MembershipBenefitService::class)
                                ->reverseForRedeemable($payable, 'payment_voided');
                        } catch (\Throwable $e) {
                            Log::warning('Failed to reverse membership redemptions on void', [
                                'payable_type' => $payment->payable_type,
                                'payable_id'   => $payment->payable_id,
                                'error'        => $e->getMessage(),
                            ]);
                        }
                    }

                    try {
                        $emailService = app(EmailNotificationService::class);
                        $emailService->triggerPaymentNotification($voidPayment, EmailNotification::TRIGGER_PAYMENT_REFUNDED);
                    } catch (\Exception $e) {
                        Log::error('Failed to send payment refunded email (void)', ['error' => $e->getMessage(), 'payment_id' => $voidPayment->id]);
                    }

                    return response()->json([
                        'success' => true,
                        'message' => 'Payment voided successfully',
                        'data' => [
                            'original_payment' => $payment->fresh(),
                            'void_payment' => $voidPayment->fresh(),
                        ],
                        'void_amount' => $voidAmount,
                        'booking_fee_voided' => $voidFee,
                        'payable_cancelled' => true,
                        'payable' => $payable?->fresh(),
                    ]);
                } else {
                    $errorMessage = 'Void transaction failed';
                    $errorCode = null;
                    if ($tresponse && $tresponse->getErrors() != null) {
                        $errorCode = $tresponse->getErrors()[0]->getErrorCode();
                        $errorMessage = $tresponse->getErrors()[0]->getErrorText();
                    }

                    Log::warning('Authorize.Net void transaction failed', [
                        'error' => $errorMessage,
                        'error_code' => $errorCode,
                        'transaction_id' => $payment->transaction_id,
                        'location_id' => $payment->location_id,
                    ]);

                    return response()->json([
                        'success' => false,
                        'message' => $errorMessage,
                        'error_code' => $errorCode,
                    ], 400);
                }
            } else {
                $errorMessage = 'Unknown error';
                $errorCode = null;
                if ($response != null) {
                    $errorMessages = $response->getMessages()->getMessage();
                    $errorCode = $errorMessages[0]->getCode();
                    $errorMessage = $errorMessages[0]->getText();
                }

                Log::error('Authorize.Net void API error', [
                    'error' => $errorMessage,
                    'error_code' => $errorCode,
                    'transaction_id' => $payment->transaction_id,
                    'location_id' => $payment->location_id,
                ]);

                return response()->json([
                    'success' => false,
                    'message' => $errorMessage,
                    'error_code' => $errorCode,
                ], 400);
            }
        } catch (\Illuminate\Contracts\Encryption\DecryptException $e) {
            Log::error('Void - credential decryption failed', [
                'error' => $e->getMessage(),
                'location_id' => $payment->location_id,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Payment configuration error. Please contact support.',
                'error_code' => 'DECRYPTION_FAILED',
            ], 500);
        } catch (\Exception $e) {
            Log::error('Void processing exception', [
                'error' => $e->getMessage(),
                'transaction_id' => $payment->transaction_id,
                'location_id' => $payment->location_id,
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Void processing failed: ' . $e->getMessage(),
            ], 500);
        } finally {
            if (is_array($giftCardHold) && ! $giftCardSettled) {
                $this->releaseGiftCardHold($payment, $giftCardHold);
            }
        }
    }

    public function charge(Request $request): JsonResponse
    {
        $payer = $request->user('sanctum');
        $payerIsStaff = app(\App\Services\AddOnRuleService::class)->isStaff($payer);

        Log::info('💳 Payment charge request received', [
            'location_id' => $request->location_id,
            'amount' => $request->amount,
            'has_customer_data' => $request->has('customer'),
            'customer_data' => $request->customer ?? 'NOT PROVIDED',
            'all_request_data' => $request->except(['opaqueData']), // Don't log sensitive payment data
        ]);

        $request->validate([
            'location_id' => 'required|exists:locations,id',
            'opaqueData' => 'required|array',
            'opaqueData.dataDescriptor' => 'required|string',
            'opaqueData.dataValue' => 'required|string',
            'amount' => 'required|numeric|min:0.01',
            'order_id' => 'nullable|string',
            'customer_id' => $payerIsStaff ? 'nullable|exists:customers,id' : 'nullable',
            'description' => 'nullable|string',
            'customer' => 'nullable|array',
            'customer.first_name' => 'nullable|string|max:50',
            'customer.last_name' => 'nullable|string|max:50',
            'customer.email' => 'nullable|email|max:255',
            'customer.phone' => 'nullable|string|max:25',
            'customer.address' => 'nullable|string|max:60',
            'customer.city' => 'nullable|string|max:40',
            'customer.state' => 'nullable|string|max:40',
            'customer.zip' => 'nullable|string|max:20',
            'customer.country' => 'nullable|string|max:60',
            'signature_image' => 'nullable|string',
            'terms_accepted' => 'nullable|boolean',
            'payable_id' => 'nullable|integer',
            'payable_type' => ['nullable', Rule::in([Payment::TYPE_BOOKING, Payment::TYPE_ATTRACTION_PURCHASE, Payment::TYPE_EVENT_PURCHASE, Payment::TYPE_TICKET_ORDER])],
            'send_email' => 'nullable|boolean',
            'qr_code' => 'nullable|string', // Base64 encoded QR code for email attachment
            'booking_fee' => 'nullable|numeric|min:0|max:100000',
        ]);

        if (! $payerIsStaff) {
            $request->merge(['customer_id' => $payer instanceof \App\Models\Customer ? $payer->id : null]);
        }

        if (! $request->payable_id || ! $request->payable_type) {
            return $this->processCharge($request);
        }

        try {
            $chargeLock = Cache::lock('payable-charge:' . $request->payable_type . ':' . (int) $request->payable_id, 180);
            $chargeLock->block((int) config('checkout.charge_lock_wait_seconds', 20));
        } catch (LockTimeoutException $e) {
            Log::warning('CHARGE_IN_PROGRESS: a second card charge for the same booking or purchase arrived while the first was still running', [
                'payable_type' => $request->payable_type,
                'payable_id' => $request->payable_id,
                'amount' => (float) $request->amount,
                'location_id' => $request->location_id,
                'ip' => $request->ip(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'A payment for this is already being processed, so your card was not charged again. Please wait a moment and check your email before trying again.',
                'error_code' => 'CHARGE_IN_PROGRESS',
            ], 409);
        } catch (\Throwable $e) {
            Log::warning('Card charge lock unavailable, charging without it', [
                'payable_type' => $request->payable_type,
                'payable_id' => $request->payable_id,
                'error' => $e->getMessage(),
            ]);

            return $this->processCharge($request);
        }

        try {
            return $this->processCharge($request);
        } finally {
            try {
                $chargeLock->release();
            } catch (\Throwable $e) {
                Log::warning('Card charge lock could not be released', [
                    'payable_type' => $request->payable_type,
                    'payable_id' => $request->payable_id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    private function processCharge(Request $request): JsonResponse
    {
        $approvedTransactionId = null;
        $recordedPayment = null;
        $staffPayer = app(\App\Services\AddOnRuleService::class)->isStaff($request->user('sanctum'));
        $freshOnlineCheckout = false;
        $bookingFee = 0.0;
        $chargeAmount = $request->amount;

        try {
            if ($request->payable_id && $request->payable_type) {
                $chargeLineOwner = null;
                if ($request->payable_type === Payment::TYPE_ATTRACTION_PURCHASE) {
                    $chargeLineOwner = AttractionPurchase::find($request->payable_id)?->ticket_order_id;
                } elseif ($request->payable_type === Payment::TYPE_EVENT_PURCHASE) {
                    $chargeLineOwner = EventPurchase::find($request->payable_id)?->ticket_order_id;
                }

                if ($chargeLineOwner !== null) {
                    $chargeOrderRef = TicketOrder::find($chargeLineOwner)?->reference_number;

                    return response()->json([
                        'success' => false,
                        'message' => "This purchase is part of order {$chargeOrderRef}. Charge the order instead so every ticket settles together.",
                    ], 422);
                }

                $duePayable = match ($request->payable_type) {
                    Payment::TYPE_BOOKING => Booking::withTrashed()->find($request->payable_id),
                    Payment::TYPE_ATTRACTION_PURCHASE => AttractionPurchase::withTrashed()->find($request->payable_id),
                    Payment::TYPE_EVENT_PURCHASE => EventPurchase::withTrashed()->find($request->payable_id),
                    Payment::TYPE_TICKET_ORDER => TicketOrder::withTrashed()->find($request->payable_id),
                    default => null,
                };

                if (!$duePayable) {
                    return response()->json([
                        'success' => false,
                        'message' => 'This booking or purchase no longer exists, so your card was not charged. Please start again.',
                        'error_code' => 'PAYABLE_NOT_FOUND',
                    ], 422);
                }

                $freshOnlineCheckout = $this->isFreshOnlineCheckout($duePayable)
                    && $this->provesCheckout($request, (string) $request->payable_type, $duePayable);

                $settled = 0.0;
                $due = null;
                $tolerance = (float) config('checkout.total_tolerance', 0.05);

                if ($duePayable) {
                    $payableLocationId = $request->payable_type === Payment::TYPE_ATTRACTION_PURCHASE
                        ? $duePayable->attraction?->location_id
                        : $duePayable->location_id;

                    if ($payableLocationId !== null && (int) $payableLocationId !== (int) $request->location_id) {
                        Log::warning('GATEWAY_LOCATION_MISMATCH: charge location does not match the payable location', [
                            'payable_type' => $request->payable_type,
                            'payable_id' => $request->payable_id,
                            'request_location_id' => (int) $request->location_id,
                            'payable_location_id' => (int) $payableLocationId,
                            'amount' => (float) $request->amount,
                            'ip' => $request->ip(),
                        ]);

                        if (config('checkout.enforce_gateway_location')) {
                            return response()->json([
                                'success' => false,
                                'message' => 'This purchase belongs to a different location. Please refresh and try again.',
                            ], 422);
                        }
                    }

                    $deadStatuses = ['cancelled', 'refunded'];

                    if (in_array((string) $duePayable->status, $deadStatuses, true)
                        || ($duePayable->deleted_at ?? null) !== null) {
                        return response()->json([
                            'success' => false,
                            'message' => 'This purchase was cancelled or refunded and can no longer be paid. Please start a new one.',
                        ], 422);
                    }

                    $settled = (float) Payment::where('payable_type', $request->payable_type)
                        ->where('payable_id', $request->payable_id)
                        ->where('status', 'completed')
                        ->sum('amount');
                    $due = round((float) $duePayable->total_amount - $settled, 2);

                    if ((float) $request->amount > $due + $tolerance) {
                        Log::warning('CHARGE_EXCEEDS_DUE: charge amount is more than the payable still owes', [
                            'payable_type' => $request->payable_type,
                            'payable_id' => $request->payable_id,
                            'charge_amount' => (float) $request->amount,
                            'total_amount' => (float) $duePayable->total_amount,
                            'amount_paid' => (float) $duePayable->amount_paid,
                            'settled_payments' => $settled,
                            'due' => $due,
                            'gift_card_id' => $duePayable->gift_card_id ?? null,
                            'ip' => $request->ip(),
                        ]);

                        if (config('checkout.enforce_charge_within_due')) {
                            return response()->json([
                                'success' => false,
                                'message' => 'That charge is more than this purchase still owes. Please refresh and try again.',
                            ], 422);
                        }
                    }
                }

                if (! $staffPayer && in_array((string) $request->payable_type, BookingFee::PAYABLE_TYPES, true)) {
                    $feePercent = BookingFee::percentFor(Location::find($payableLocationId ?? $request->location_id));

                    if ((float) $feePercent > 0) {
                        $bookingFee = BookingFee::cents(
                            BookingFee::baseCents(
                                BookingFee::toCents($request->amount),
                                BookingFee::preFeeTotalCents($duePayable->total_amount, $duePayable->applied_fees ?? null),
                                BookingFee::toCents($settled)
                            ),
                            $feePercent
                        ) / 100;
                    }
                }

                $existingPayment = Payment::where('payable_id', $request->payable_id)
                    ->where('payable_type', $request->payable_type)
                    ->where('amount', $request->amount)
                    ->where('status', 'completed')
                    ->where('created_at', '>=', now()->subMinutes(2))
                    ->first();

                if ($existingPayment) {
                    Log::info('Duplicate card charge prevented (time-window check)', [
                        'existing_payment_id' => $existingPayment->id,
                        'payable_id' => $request->payable_id,
                        'payable_type' => $request->payable_type,
                        'amount' => $request->amount,
                    ]);
                    return response()->json([
                        'success' => true,
                        'message' => 'Payment already processed',
                        'transaction_id' => $staffPayer ? $existingPayment->transaction_id : null,
                        'payment' => $staffPayer ? $existingPayment : null,
                        'email_sent' => false,
                    ], 200);
                }

                if ($due !== null
                    && $settled > 0
                    && $due <= $tolerance
                    && ! app(\App\Services\AddOnRuleService::class)->isStaff($request->user('sanctum'))) {
                    Log::warning('ALREADY_PAID: refused a guest card charge on something already paid in full', [
                        'payable_type' => $request->payable_type,
                        'payable_id' => $request->payable_id,
                        'charge_amount' => (float) $request->amount,
                        'total_amount' => (float) $duePayable->total_amount,
                        'settled_payments' => $settled,
                        'ip' => $request->ip(),
                    ]);

                    return response()->json([
                        'success' => false,
                        'message' => 'This is already paid in full, so your card was not charged again. Please check your email for your confirmation.',
                        'error_code' => 'ALREADY_PAID',
                    ], 409);
                }
            }

            $shownFeeCents = BookingFee::toCents($request->input('booking_fee', 0));
            $serverFeeCents = BookingFee::toCents($bookingFee);

            if (abs($shownFeeCents - $serverFeeCents) > 1) {
                Log::warning('BOOKING_FEE_CHANGED: the booking fee shown at checkout does not match the current fee, so the card was not charged', [
                    'payable_type' => $request->payable_type,
                    'payable_id' => $request->payable_id,
                    'location_id' => $request->location_id,
                    'amount' => (float) $request->amount,
                    'shown_booking_fee' => $shownFeeCents / 100,
                    'booking_fee' => $serverFeeCents / 100,
                    'staff_payer' => $staffPayer,
                ]);

                if ($freshOnlineCheckout) {
                    $this->forceDeletePayableOnFailure($request->payable_id ?? null, $request->payable_type ?? null, $request);
                }

                return response()->json([
                    'success' => false,
                    'message' => 'The booking fee changed while you were checking out, so your card was not charged. Please review the new total and try again.',
                    'error_code' => 'BOOKING_FEE_CHANGED',
                    'booking_fee' => $serverFeeCents / 100,
                ], 422);
            }

            $bookingFee = min($shownFeeCents, $serverFeeCents) / 100;
            $chargeAmount = $bookingFee > 0 ? round((float) $request->amount + $bookingFee, 2) : $request->amount;

            $account = AuthorizeNetAccount::where('location_id', $request->location_id)
                ->where('is_active', true)
                ->first();

            if (!$account) {
                $this->forceDeletePayableOnFailure($request->payable_id ?? null, $request->payable_type ?? null, $request);

                return response()->json([
                    'success' => false,
                    'message' => 'No active Authorize.Net account found for this location'
                ], 503);
            }

            $apiLoginId = trim($account->api_login_id);
            $transactionKey = trim($account->transaction_key);
            $environment = $account->isProduction() ? ANetEnvironment::PRODUCTION : ANetEnvironment::SANDBOX;

            Log::info('🔐 Authorize.Net credentials loaded', [
                'location_id' => $request->location_id,
                'account_id' => $account->id,
                'environment' => $account->environment,
                'environment_constant' => $account->isProduction() ? 'PRODUCTION' : 'SANDBOX',
                'api_login_id_preview' => substr($apiLoginId, 0, 4) . '...' . substr($apiLoginId, -2),
                'api_login_id_length' => strlen($apiLoginId),
                'transaction_key_length' => strlen($transactionKey),
                'has_whitespace' => [
                    'api_login_id' => $apiLoginId !== $account->api_login_id,
                    'transaction_key' => $transactionKey !== $account->transaction_key,
                ],
            ]);

            $merchantAuthentication = new AnetAPI\MerchantAuthenticationType();
            $merchantAuthentication->setName($apiLoginId);
            $merchantAuthentication->setTransactionKey($transactionKey);

            $opaqueData = new AnetAPI\OpaqueDataType();
            $opaqueData->setDataDescriptor($request->opaqueData['dataDescriptor']);
            $opaqueData->setDataValue($request->opaqueData['dataValue']);

            Log::info('🎫 Opaque data received from Accept.js', [
                'dataDescriptor' => $request->opaqueData['dataDescriptor'],
                'dataValue_length' => strlen($request->opaqueData['dataValue']),
                'dataValue_preview' => substr($request->opaqueData['dataValue'], 0, 50) . '...',
                'backend_environment' => $account->environment,
                'backend_api_login_id' => substr($apiLoginId, 0, 4) . '...' . substr($apiLoginId, -2),
                'note' => 'Token MUST be created with same API Login ID and matching Public Client Key',
            ]);

            $paymentOne = new AnetAPI\PaymentType();
            $paymentOne->setOpaqueData($opaqueData);

            $transactionRequestType = new AnetAPI\TransactionRequestType();
            $transactionRequestType->setTransactionType("authCaptureTransaction");
            $transactionRequestType->setAmount($chargeAmount);
            $transactionRequestType->setPayment($paymentOne);

            if ($request->has('customer')) {
                $customerData = $request->customer;

                Log::info('🔍 Processing customer billing data', [
                    'has_first_name' => !empty($customerData['first_name']),
                    'has_last_name' => !empty($customerData['last_name']),
                    'has_email' => !empty($customerData['email']),
                    'has_phone' => !empty($customerData['phone']),
                    'has_address' => !empty($customerData['address']),
                    'has_city' => !empty($customerData['city']),
                    'has_state' => !empty($customerData['state']),
                    'has_zip' => !empty($customerData['zip']),
                    'has_country' => !empty($customerData['country']),
                    'customer_data_keys' => array_keys($customerData),
                ]);

                $billTo = new AnetAPI\CustomerAddressType();

                if (!empty($customerData['first_name'])) {
                    $billTo->setFirstName(substr($customerData['first_name'], 0, 50));
                }
                if (!empty($customerData['last_name'])) {
                    $billTo->setLastName(substr($customerData['last_name'], 0, 50));
                }
                if (!empty($customerData['email'])) {
                    $billTo->setEmail(substr($customerData['email'], 0, 255));
                }
                if (!empty($customerData['phone'])) {
                    $billTo->setPhoneNumber(substr($customerData['phone'], 0, 25));
                }
                if (!empty($customerData['address'])) {
                    $billTo->setAddress(substr($customerData['address'], 0, 60));
                }
                if (!empty($customerData['city'])) {
                    $billTo->setCity(substr($customerData['city'], 0, 40));
                }
                if (!empty($customerData['state'])) {
                    $billTo->setState(substr($customerData['state'], 0, 40));
                }
                if (!empty($customerData['zip'])) {
                    $billTo->setZip(substr($customerData['zip'], 0, 20));
                }
                if (!empty($customerData['country'])) {
                    $billTo->setCountry(substr($customerData['country'], 0, 60));
                }

                $transactionRequestType->setBillTo($billTo);

                Log::info('✅ Customer billing data successfully added to transaction', [
                    'customer_name' => ($customerData['first_name'] ?? '') . ' ' . ($customerData['last_name'] ?? ''),
                    'email' => $customerData['email'] ?? null,
                    'phone' => $customerData['phone'] ?? null,
                    'address' => $customerData['address'] ?? null,
                    'city' => $customerData['city'] ?? null,
                    'state' => $customerData['state'] ?? null,
                    'zip' => $customerData['zip'] ?? null,
                    'country' => $customerData['country'] ?? null,
                ]);
            } else {
                Log::warning('⚠️ No customer billing data provided in payment request');
            }

            if ($request->order_id) {
                $order = new AnetAPI\OrderType();
                $invoiceNumber = substr($request->order_id, 0, 20);
                $order->setInvoiceNumber($invoiceNumber);
                if ($request->description) {
                    $order->setDescription(substr($request->description, 0, 255)); // Max 255 chars
                }
                $transactionRequestType->setOrder($order);

                if (strlen($request->order_id) > 20) {
                    Log::warning('Order ID truncated for Authorize.Net', [
                        'original' => $request->order_id,
                        'truncated' => $invoiceNumber,
                        'original_length' => strlen($request->order_id)
                    ]);
                }
            }

            $apiRequest = new AnetAPI\CreateTransactionRequest();
            $apiRequest->setMerchantAuthentication($merchantAuthentication);
            $apiRequest->setTransactionRequest($transactionRequestType);

            $gateway = app(AuthorizeNetGateway::class);
            $controller = new AnetController\CreateTransactionController($apiRequest);
            $response = $gateway->execute($controller, $environment);

            if ($response != null && $response->getMessages()?->getResultCode() == "Ok") {
                $tresponse = $response->getTransactionResponse();

                if ($tresponse != null && $tresponse->getMessages() != null) {
                    $transactionId = $tresponse->getTransId();

                    if (empty($transactionId) || $transactionId == '0') {
                        Log::error('Authorize.Net returned success but no valid transaction ID', [
                            'transaction_id' => $transactionId,
                            'response_code' => $tresponse->getResponseCode(),
                            'auth_code' => $tresponse->getAuthCode(),
                            'location_id' => $request->location_id,
                            'amount' => $request->amount,
                            'environment' => $account->environment,
                        ]);

                        $this->forceDeletePayableOnFailure($request->payable_id ?? null, $request->payable_type ?? null, $request);

                        return response()->json([
                            'success' => false,
                            'message' => 'Payment processing error: Invalid transaction ID received',
                            'error_code' => 'INVALID_TRANSACTION_ID',
                        ], 400);
                    }

                    if (! $gateway->isApproved($tresponse, (float) $chargeAmount)) {
                        return $this->refuseUnapprovedCharge($request, $tresponse, $gateway, $merchantAuthentication, $environment, (float) $chargeAmount);
                    }

                    $approvedTransactionId = (string) $transactionId;

                    $cardLastFour = CardBrand::lastFour($tresponse->getAccountNumber());
                    $cardType = CardBrand::normalize($tresponse->getAccountType());

                    $avsResultCode = $tresponse->getAvsResultCode();
                    $cvvResultCode = $tresponse->getCvvResultCode();

                    Log::info('AVS/CVV verification results', [
                        'transaction_id' => $transactionId,
                        'avs_result_code' => $avsResultCode,
                        'cvv_result_code' => $cvvResultCode,
                        'location_id' => $request->location_id,
                    ]);

                    $avsRejectCodes = ['N']; // Only hard-reject on full mismatch
                    $avsWarnCodes = ['A', 'W', 'Z']; // Partial matches: log warning but allow

                    if ($avsResultCode && in_array($avsResultCode, $avsRejectCodes)) {
                        Log::warning('AVS verification FAILED - auto-voiding transaction for fraud prevention', [
                            'transaction_id' => $transactionId,
                            'avs_result_code' => $avsResultCode,
                            'location_id' => $request->location_id,
                            'amount' => $request->amount,
                            'customer_zip' => $request->customer['zip'] ?? 'not provided',
                        ]);

                        if ($gateway->void($merchantAuthentication, $environment, (string) $transactionId)) {
                            Log::info('AVS-failed transaction voided successfully', ['transaction_id' => $transactionId]);
                        } else {
                            Log::error('Failed to void AVS-failed transaction', ['transaction_id' => $transactionId]);

                            $gateway->alertStaff(
                                (int) $request->location_id,
                                'Card payment needs action in Authorize.Net',
                                "A card payment of $" . number_format((float) $chargeAmount, 2) . " (transaction {$transactionId}) was approved but failed the billing ZIP check, and it could not be voided automatically. The guest was told it did not go through, so void or refund it in Authorize.Net.",
                                [
                                    'transaction_id' => $transactionId,
                                    'amount' => (float) $chargeAmount,
                                    'booking_fee' => $bookingFee,
                                    'payable_type' => $request->payable_type,
                                    'payable_id' => $request->payable_id,
                                    'guest_email' => $request->customer['email'] ?? null,
                                    'reason' => 'avs_void_failed',
                                ]
                            );
                        }

                        $approvedTransactionId = null;

                        $this->forceDeletePayableOnFailure($request->payable_id ?? null, $request->payable_type ?? null, $request);

                        return response()->json([
                            'success' => false,
                            'message' => 'Payment declined: billing address verification failed. Please ensure your billing ZIP code matches the one on file with your card issuer.',
                            'error_code' => 'AVS_MISMATCH',
                            'avs_result_code' => $avsResultCode,
                        ], 400);
                    }

                    if ($avsResultCode && in_array($avsResultCode, $avsWarnCodes)) {
                        Log::warning('AVS partial match - allowing transaction but logging for review', [
                            'transaction_id' => $transactionId,
                            'avs_result_code' => $avsResultCode,
                            'location_id' => $request->location_id,
                        ]);
                    }

                    if ($request->payable_id && $request->payable_type && ! $this->payableCanStillBePaid((string) $request->payable_type, (int) $request->payable_id)) {
                        $voided = $gateway->void($merchantAuthentication, $environment, (string) $transactionId);

                        Log::error('CHARGE_FOR_REMOVED_PAYABLE: the booking or purchase was removed while the card was being charged', [
                            'transaction_id' => $transactionId,
                            'voided' => $voided,
                            'payable_type' => $request->payable_type,
                            'payable_id' => $request->payable_id,
                            'amount' => (float) $request->amount,
                            'location_id' => $request->location_id,
                        ]);

                        if (! $voided) {
                            $gateway->alertStaff(
                                (int) $request->location_id,
                                'Card payment needs action in Authorize.Net',
                                "A card payment of $" . number_format((float) $chargeAmount, 2) . " (transaction {$transactionId}) went through after its booking or purchase was removed, and it could not be voided automatically. The guest was told it did not go through, so void or refund it in Authorize.Net.",
                                [
                                    'transaction_id' => $transactionId,
                                    'amount' => (float) $chargeAmount,
                                    'booking_fee' => $bookingFee,
                                    'payable_type' => $request->payable_type,
                                    'payable_id' => $request->payable_id,
                                    'guest_email' => $request->customer['email'] ?? null,
                                    'reason' => 'payable_removed',
                                ]
                            );
                        }

                        $approvedTransactionId = null;

                        return response()->json([
                            'success' => false,
                            'message' => $voided
                                ? 'This booking or purchase was cancelled while your payment was going through, so the payment was cancelled too. Please start again.'
                                : 'This booking or purchase was cancelled while your payment was going through. We could not cancel the payment automatically, so our team has been alerted and will refund it.',
                            'error_code' => 'PAYABLE_REMOVED',
                        ], 409);
                    }

                    $payment = Payment::create([
                        'customer_id' => $request->customer_id,
                        'location_id' => $request->location_id,
                        'recorded_by' => $staffPayer ? $request->user('sanctum')?->id : null,
                        'amount' => $request->amount,
                        'booking_fee' => $bookingFee,
                        'currency' => 'USD',
                        'method' => 'authorize.net',
                        'status' => 'completed',
                        'transaction_id' => $transactionId,
                        'payment_id' => $transactionId,
                        'card_last_four' => $cardLastFour,
                        'card_type' => $cardType,
                        'avs_result_code' => $avsResultCode,
                        'cvv_result_code' => $cvvResultCode,
                        'payable_id' => $request->payable_id,
                        'payable_type' => $request->payable_type,
                        'notes' => $request->description ?? 'Authorize.Net payment via Accept.js',
                        'paid_at' => now(),
                        'signature_image' => $request->signature_image ? $this->handleSignatureUpload($request->signature_image) : null,
                        'terms_accepted' => $request->boolean('terms_accepted', false),
                    ]);

                    $recordedPayment = $payment;

                    $payable = null;
                    if ($payment->payable_id && $payment->payable_type) {
                        if ($payment->payable_type === Payment::TYPE_BOOKING) {
                            $payable = Booking::withTrashed()->find($payment->payable_id);
                            if ($payable) {
                                $totalPaid = Payment::where('payable_id', $payable->id)
                                    ->where('payable_type', Payment::TYPE_BOOKING)
                                    ->where('status', 'completed')
                                    ->sum('amount');
                                $payable->update([
                                    'amount_paid' => $totalPaid,
                                    'payment_status' => $totalPaid >= $payable->total_amount ? 'paid' : 'partial',
                                    'payment_method' => 'authorize.net',
                                    'transaction_id' => $transactionId,
                                    'status' => Booking::statusAfterPayment($payable->status),
                                ]);

                                try {
                                    $gcalService = new GoogleCalendarService($payable->location_id);
                                    if ($gcalService->isConnected()) {
                                        $payable->load(['customer', 'package', 'location', 'room', 'attractions', 'addOns']);
                                        $gcalService->updateEventFromBooking($payable);
                                    }
                                } catch (\Exception $e) {
                                    Log::warning('Google Calendar sync failed on charge', ['booking_id' => $payable->id, 'error' => $e->getMessage()]);
                                }
                            }
                        } elseif ($payment->payable_type === Payment::TYPE_ATTRACTION_PURCHASE) {
                            $payable = AttractionPurchase::withTrashed()->find($payment->payable_id);
                            if ($payable) {
                                $totalPaid = Payment::where('payable_id', $payable->id)
                                    ->where('payable_type', Payment::TYPE_ATTRACTION_PURCHASE)
                                    ->where('status', 'completed')
                                    ->sum('amount');
                                $payable->update([
                                    'amount_paid' => $totalPaid,
                                    'payment_method' => 'authorize.net',
                                    'transaction_id' => $transactionId,
                                    'status' => $payable->status === AttractionPurchase::STATUS_CHECKED_IN
                                        || ! ($staffPayer || (float) $totalPaid + (float) config('checkout.total_tolerance', 0.05) >= (float) $payable->total_amount)
                                        ? $payable->status
                                        : AttractionPurchase::STATUS_CONFIRMED,
                                ]);
                            }
                        } elseif ($payment->payable_type === Payment::TYPE_EVENT_PURCHASE) {
                            $payable = EventPurchase::withTrashed()->find($payment->payable_id);
                            if ($payable) {
                                $totalPaid = Payment::where('payable_id', $payable->id)
                                    ->where('payable_type', Payment::TYPE_EVENT_PURCHASE)
                                    ->where('status', 'completed')
                                    ->sum('amount');
                                $payable->update([
                                    'amount_paid' => $totalPaid,
                                    'payment_method' => 'authorize.net',
                                    'transaction_id' => $transactionId,
                                    'payment_status' => $totalPaid >= $payable->total_amount ? 'paid' : 'partial',
                                    'status' => $staffPayer || (float) $totalPaid + (float) config('checkout.total_tolerance', 0.05) >= (float) $payable->total_amount
                                        ? Booking::statusAfterPayment($payable->status)
                                        : $payable->status,
                                ]);
                            }
                        } elseif ($payment->payable_type === Payment::TYPE_TICKET_ORDER) {
                            $order = TicketOrder::withTrashed()->find($payment->payable_id);

                            if ($order && !$order->trashed()) {
                                try {
                                    $completedSum = (float) Payment::where('payable_id', $order->id)
                                        ->where('payable_type', Payment::TYPE_TICKET_ORDER)
                                        ->where('status', 'completed')
                                        ->sum('amount');
                                    $refundedSum = (float) Payment::where('payable_id', $order->id)
                                        ->where('payable_type', Payment::TYPE_TICKET_ORDER)
                                        ->where('status', 'refunded')
                                        ->sum('amount');
                                    $netPaid = min(max(0, $completedSum - $refundedSum), (float) $order->total_amount);
                                    $order->update(['amount_paid' => 0]);
                                    app(TicketOrderService::class)->applyPayment($order->fresh(), $netPaid, $payment->transaction_id);
                                } catch (\Throwable $settleError) {
                                    Log::error('Order settle bookkeeping failed after a successful charge — order kept, review manually', [
                                        'order_id' => $order->id,
                                        'payment_id' => $payment->id,
                                        'error' => $settleError->getMessage(),
                                    ]);
                                }
                            }
                        }
                    }

                    Log::info('Authorize.Net payment successful with customer data', [
                        'transaction_id' => $transactionId,
                        'response_code' => $tresponse->getResponseCode(),
                        'auth_code' => $tresponse->getAuthCode(),
                        'amount' => $request->amount,
                        'booking_fee' => $bookingFee,
                        'charged_amount' => (float) $chargeAmount,
                        'location_id' => $request->location_id,
                        'avs_result_code' => $avsResultCode,
                        'cvv_result_code' => $cvvResultCode,
                        'customer_name' => $request->has('customer') ?
                            ($request->customer['first_name'] ?? '') . ' ' . ($request->customer['last_name'] ?? '') :
                            'Not provided',
                        'customer_email' => $request->customer['email'] ?? 'Not provided',
                    ]);

                    if ($payment->customer_id) {
                        CustomerNotification::create([
                            'customer_id' => $payment->customer_id,
                            'location_id' => $payment->location_id,
                            'type' => 'payment',
                            'priority' => 'medium',
                            'title' => 'Payment Successful',
                            'message' => 'Your payment of ' . BookingFee::describe($payment->amount, $bookingFee) . ' has been processed successfully via credit card.',
                            'status' => 'unread',
                            'action_url' => "/payments/{$payment->id}",
                            'action_text' => 'View Receipt',
                            'metadata' => [
                                'payment_id' => $payment->id,
                                'transaction_id' => $transactionId,
                                'auth_code' => $tresponse->getAuthCode(),
                                'amount' => $payment->amount,
                                'booking_fee' => $bookingFee,
                                'charged_amount' => (float) $chargeAmount,
                                'method' => 'card',
                            ],
                        ]);
                    }

                    Notification::create([
                        'location_id' => $payment->location_id,
                        'type' => 'payment',
                        'priority' => 'medium',
                        'user_id' => auth()->id(),
                        'title' => 'Online Payment Received',
                        'message' => 'Online payment of ' . BookingFee::describe($payment->amount, $bookingFee) . " received via Authorize.Net. Auth Code: {$tresponse->getAuthCode()}",
                        'status' => 'unread',
                        'action_url' => "/payments/{$payment->id}",
                        'action_text' => 'View Payment',
                        'metadata' => [
                            'payment_id' => $payment->id,
                            'transaction_id' => $transactionId,
                            'auth_code' => $tresponse->getAuthCode(),
                            'amount' => $payment->amount,
                            'booking_fee' => $bookingFee,
                            'charged_amount' => (float) $chargeAmount,
                            'method' => 'card',
                            'customer_id' => $payment->customer_id,
                            'payable_id' => $payment->payable_id,
                            'payable_type' => $payment->payable_type,
                        ],
                    ]);

                    try {
                        $emailService = app(EmailNotificationService::class);
                        $emailService->triggerPaymentNotification($payment, EmailNotification::TRIGGER_PAYMENT_RECEIVED);
                    } catch (\Exception $e) {
                        Log::error('Failed to send payment received email (charge)', ['error' => $e->getMessage(), 'payment_id' => $payment->id]);
                    }

                    $emailSent = false;
                    $emailError = null;
                    $sendEmail = $request->boolean('send_email', false);

                    if ($sendEmail && $payable) {
                        try {
                            $qrCode = $request->qr_code;

                            if ($payment->payable_type === Payment::TYPE_BOOKING) {
                                $booking = $payable;
                                $booking->load(['customer', 'package', 'location.company', 'room', 'creator', 'attractions', 'addOns']);

                                if ($qrCode && ($staffPayer || $freshOnlineCheckout)) {
                                    $qrCodeData = $qrCode;
                                    if (strpos($qrCodeData, 'data:image') === 0) {
                                        $qrCodeData = substr($qrCodeData, strpos($qrCodeData, ',') + 1);
                                    }

                                    $qrCodeImage = base64_decode($qrCodeData);
                                    if ($qrCodeImage) {
                                        $fileName = 'qr_' . $booking->id . '.png';
                                        $qrCodePath = 'qrcodes/' . $fileName;
                                        $fullPath = storage_path('app/public/' . $qrCodePath);

                                        $dir = dirname($fullPath);
                                        if (!file_exists($dir)) {
                                            mkdir($dir, 0755, true);
                                        }
                                        file_put_contents($fullPath, $qrCodeImage);
                                        $booking->update(['qr_code_path' => $qrCodePath]);
                                    }
                                }

                                $emailService = app(EmailNotificationService::class);
                                $emailService->triggerBookingNotification($booking, EmailNotification::TRIGGER_BOOKING_CONFIRMED);
                                $emailSent = true;

                                Log::info('Booking confirmation email sent from charge() via service', [
                                    'booking_id' => $booking->id,
                                ]);
                            } elseif ($payment->payable_type === Payment::TYPE_ATTRACTION_PURCHASE) {
                                $purchase = $payable;
                                $purchase->load(['attraction.location', 'customer', 'createdBy']);

                                $recipientEmail = $purchase->customer
                                    ? $purchase->customer->email
                                    : $purchase->guest_email;

                                $buyer = $request->user('sanctum');
                                $mayEmailReceipt = $staffPayer
                                    || (($freshOnlineCheckout
                                            || ($buyer instanceof \App\Models\Customer
                                                && (int) $purchase->customer_id === (int) $buyer->id
                                                && $purchase->created_at?->gt(now()->subDay())))
                                        && Cache::add('attraction-purchase-receipt:' . $purchase->id, true, now()->addDay()));

                                if ($recipientEmail && $qrCode && $mayEmailReceipt) {
                                    $qrCodeBase64 = $qrCode;
                                    if (strpos($qrCodeBase64, 'data:image') === 0) {
                                        $qrCodeBase64 = substr($qrCodeBase64, strpos($qrCodeBase64, ',') + 1);
                                    }

                                    if ($qrCodeBase64) {
                                        $useGmailApi = GmailApiService::enabled();

                                        if ($useGmailApi) {
                                            $gmailService = new GmailApiService();
                                            $mailable = new AttractionPurchaseReceipt($purchase, $qrCodeBase64);
                                            $emailBody = $mailable->render();

                                            $gmailService->sendTransactional(
                                                $recipientEmail,
                                                'Your Attraction Purchase Receipt - Zap Zone',
                                                $emailBody,
                                                'Zap Zone',
                                                [['data' => $qrCodeBase64, 'filename' => 'qrcode.png', 'mime_type' => 'image/png']]
                                            );
                                        } else {
                                            $qrCodeImage = base64_decode($qrCodeBase64);
                                            $tempPath = storage_path('app/temp/qr_' . $purchase->id . '_' . time() . '.png');
                                            if (!file_exists(storage_path('app/temp'))) {
                                                mkdir(storage_path('app/temp'), 0755, true);
                                            }
                                            file_put_contents($tempPath, $qrCodeImage);

                                            Mail::send([], [], function ($message) use ($purchase, $tempPath, $recipientEmail, $qrCodeBase64) {
                                                $mailable = new AttractionPurchaseReceipt($purchase, $qrCodeBase64);
                                                $emailBody = $mailable->render();
                                                $message->to($recipientEmail)
                                                    ->subject('Your Attraction Purchase Receipt - Zap Zone')
                                                    ->html($emailBody)
                                                    ->attach($tempPath, ['as' => 'qrcode.png', 'mime' => 'image/png']);
                                            });

                                            if (file_exists($tempPath)) {
                                                unlink($tempPath);
                                            }
                                        }

                                        $emailSent = true;
                                        Log::info('Attraction purchase receipt sent from charge()', [
                                            'purchase_id' => $purchase->id,
                                            'email' => $recipientEmail,
                                        ]);
                                    }
                                }

                                // Pair an SMS with the receipt (fail-safe; never blocks the response).
                                try {
                                    app(\App\Services\SmsNotificationService::class)
                                        ->triggerPurchaseNotification($purchase, \App\Models\SmsNotification::TRIGGER_PURCHASE_CONFIRMED);
                                } catch (\Throwable $e) {
                                    Log::warning('Attraction confirmation SMS failed from charge()', ['error' => $e->getMessage()]);
                                }
                            } elseif ($payment->payable_type === Payment::TYPE_EVENT_PURCHASE) {
                                $eventPurchase = $payable;

                                // Event confirmation goes through the engine so the admin-editable
                                // Email + SMS Notifications templates are the single source of truth.
                                try {
                                    app(EmailNotificationService::class)
                                        ->triggerEventNotification($eventPurchase, EmailNotification::TRIGGER_EVENT_CONFIRMED);
                                    $emailSent = true;
                                    Log::info('Event purchase confirmation notification sent from charge()', [
                                        'event_purchase_id' => $eventPurchase->id,
                                    ]);
                                } catch (\Throwable $e) {
                                    Log::warning('Event confirmation notification failed from charge()', ['error' => $e->getMessage()]);
                                }
                            }
                        } catch (\Exception $e) {
                            $emailError = $e->getMessage();
                            Log::error('Failed to send confirmation email from charge()', [
                                'payment_id' => $payment->id,
                                'payable_type' => $payment->payable_type,
                                'payable_id' => $payment->payable_id,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }

                    if ($payable) {
                        try {
                            if ($payment->payable_type === Payment::TYPE_BOOKING) {
                                $booking = $payable;
                                $booking->loadMissing(['customer', 'package', 'location.company', 'room', 'creator', 'attractions', 'addOns']);


                                if ($booking->customer_id) {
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

                                $bookingCustomerName = $booking->customer ? "{$booking->customer->first_name} {$booking->customer->last_name}" : $booking->guest_name;
                                $formattedDate = \Carbon\Carbon::parse($booking->booking_date)->format('m-d');
                                $formattedTime = \Carbon\Carbon::parse($booking->booking_time)->format('g:i A');
                                Notification::create([
                                    'location_id' => $booking->location_id,
                                    'type' => 'booking',
                                    'priority' => 'medium',
                                    'user_id' => $booking->created_by ?? auth()->id(),
                                    'title' => 'New Booking Received',
                                    'message' => "{$bookingCustomerName} — {$formattedDate} at {$formattedTime} • $" . number_format($booking->total_amount, 2) . " ({$booking->reference_number})",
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
                            } elseif ($payment->payable_type === Payment::TYPE_ATTRACTION_PURCHASE) {
                                $purchase = $payable;
                                $purchase->loadMissing(['attraction.location', 'customer', 'createdBy', 'addOns']);

                                $emailNotificationService = new EmailNotificationService();
                                $emailNotificationService->processPurchaseCreated($purchase);

                                if ($purchase->customer_id) {
                                    CustomerNotification::create([
                                        'customer_id' => $purchase->customer_id,
                                        'location_id' => $purchase->attraction->location_id ?? null,
                                        'type' => 'payment',
                                        'priority' => 'medium',
                                        'title' => 'Attraction Purchase Confirmed',
                                        'message' => "Your purchase of {$purchase->quantity} x {$purchase->attraction->name} has been confirmed. Total: " . BookingFee::describe($purchase->total_amount, $bookingFee),
                                        'status' => 'unread',
                                        'action_url' => "/attractions/purchases/{$purchase->id}",
                                        'action_text' => 'View Purchase',
                                        'metadata' => [
                                            'purchase_id' => $purchase->id,
                                            'attraction_id' => $purchase->attraction_id,
                                            'quantity' => $purchase->quantity,
                                            'total_amount' => $purchase->total_amount,
                                        ],
                                    ]);
                                }

                                $attractionCustomerName = $purchase->customer ? "{$purchase->customer->first_name} {$purchase->customer->last_name}" : $purchase->guest_name;
                                if ($purchase->attraction->location_id) {
                                    Notification::create([
                                        'location_id' => $purchase->attraction->location_id,
                                        'type' => 'payment',
                                        'priority' => 'medium',
                                        'user_id' => $purchase->created_by ?? auth()->id(),
                                        'title' => 'New Attraction Purchase',
                                        'message' => "{$attractionCustomerName} — {$purchase->quantity}x {$purchase->attraction->name} • $" . number_format($purchase->total_amount, 2),
                                        'status' => 'unread',
                                        'action_url' => "/attractions/purchases/{$purchase->id}",
                                        'action_text' => 'View Purchase',
                                        'metadata' => [
                                            'purchase_id' => $purchase->id,
                                            'attraction_id' => $purchase->attraction_id,
                                            'customer_id' => $purchase->customer_id,
                                            'quantity' => $purchase->quantity,
                                            'total_amount' => $purchase->total_amount,
                                        ],
                                    ]);
                                }
                            } elseif ($payment->payable_type === Payment::TYPE_EVENT_PURCHASE) {
                                $eventPurchase = $payable;
                                $eventPurchase->loadMissing(['event', 'customer', 'location']);

                                if ($eventPurchase->customer_id) {
                                    CustomerNotification::create([
                                        'customer_id' => $eventPurchase->customer_id,
                                        'location_id' => $eventPurchase->location_id,
                                        'type' => 'payment',
                                        'priority' => 'medium',
                                        'title' => 'Event Purchase Confirmed',
                                        'message' => "Your purchase of {$eventPurchase->quantity} ticket(s) for {$eventPurchase->event->name} has been confirmed. Total: " . BookingFee::describe($eventPurchase->total_amount, $bookingFee),
                                        'status' => 'unread',
                                        'action_url' => "/events/purchases/{$eventPurchase->id}",
                                        'action_text' => 'View Purchase',
                                        'metadata' => [
                                            'purchase_id' => $eventPurchase->id,
                                            'event_id' => $eventPurchase->event_id,
                                            'quantity' => $eventPurchase->quantity,
                                            'total_amount' => $eventPurchase->total_amount,
                                        ],
                                    ]);
                                }

                                $eventCustomerName = $eventPurchase->customer ? "{$eventPurchase->customer->first_name} {$eventPurchase->customer->last_name}" : $eventPurchase->guest_name;
                                $eventFormattedDate = \Carbon\Carbon::parse($eventPurchase->purchase_date)->format('m-d');
                                $eventFormattedTime = \Carbon\Carbon::parse($eventPurchase->purchase_time)->format('g:i A');
                                Notification::create([
                                    'location_id' => $eventPurchase->location_id,
                                    'type' => 'payment',
                                    'priority' => 'medium',
                                    'user_id' => auth()->id(),
                                    'title' => 'New Event Purchase',
                                    'message' => "{$eventCustomerName} — {$eventPurchase->quantity}x {$eventPurchase->event->name} on {$eventFormattedDate} at {$eventFormattedTime} • $" . number_format($eventPurchase->total_amount, 2),
                                    'status' => 'unread',
                                    'action_url' => "/events/purchases/{$eventPurchase->id}",
                                    'action_text' => 'View Purchase',
                                    'metadata' => [
                                        'purchase_id' => $eventPurchase->id,
                                        'event_id' => $eventPurchase->event_id,
                                        'customer_id' => $eventPurchase->customer_id,
                                        'quantity' => $eventPurchase->quantity,
                                        'total_amount' => $eventPurchase->total_amount,
                                    ],
                                ]);
                            }
                        } catch (\Exception $e) {
                            Log::warning('Failed to send staff notifications from charge()', [
                                'payment_id' => $payment->id,
                                'payable_type' => $payment->payable_type,
                                'payable_id' => $payment->payable_id,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }

                    return response()->json([
                        'success' => true,
                        'message' => 'Payment processed successfully',
                        'booking_fee' => $bookingFee,
                        'charged_amount' => (float) $chargeAmount,
                        'transaction_id' => $transactionId,
                        'auth_code' => $tresponse->getAuthCode(),
                        'avs_result_code' => $avsResultCode,
                        'cvv_result_code' => $cvvResultCode,
                        'payment' => $payment,
                        'email_sent' => $emailSent,
                        'email_error' => $staffPayer || $emailError === null ? $emailError : 'We could not send the confirmation email.',
                    ]);
                } else {
                    $errorMessage = 'Transaction failed';
                    $errorCode = null;
                    if ($tresponse?->getErrors() != null) {
                        $errorCode = $tresponse->getErrors()[0]->getErrorCode();
                        $errorMessage = $tresponse->getErrors()[0]->getErrorText();
                    }

                    Log::warning('Authorize.Net transaction failed', [
                        'error' => $errorMessage,
                        'error_code' => $errorCode,
                        'location_id' => $request->location_id,
                        'environment' => $account->environment,
                        'response_code' => $tresponse?->getResponseCode(),
                    ]);

                    $this->forceDeletePayableOnFailure($request->payable_id ?? null, $request->payable_type ?? null, $request);

                    return response()->json([
                        'success' => false,
                        'message' => $errorMessage,
                        'error_code' => $errorCode,
                    ], 400);
                }
            } else {
                $errorMessage = 'Unknown error';
                $errorCode = null;
                $allErrors = [];
                $declinedTransaction = $response?->getTransactionResponse();
                $transactionError = ($declinedTransaction?->getErrors() ?? [])[0] ?? null;
                if ($response != null && $response->getMessages() != null) {
                    $errorMessages = $response->getMessages()->getMessage() ?? [];
                    $errorCode = ($errorMessages[0] ?? null)?->getCode();
                    $errorMessage = ($errorMessages[0] ?? null)?->getText() ?? $errorMessage;

                    foreach ($errorMessages as $msg) {
                        $allErrors[] = [
                            'code' => $msg->getCode(),
                            'text' => $msg->getText(),
                        ];
                    }
                }
                if ($transactionError?->getErrorText()) {
                    $errorMessage = $transactionError->getErrorText();
                }
                $outcomeUnknown = $response === null || $response->getMessages() === null;
                if ($outcomeUnknown) {
                    $errorMessage = "We couldn't get an answer from the card processor, so we can't tell whether your card was charged. Nothing was booked. Please call us before trying again so you are not charged twice.";
                }

                Log::error('Authorize.Net API error', $gateway->outcome($declinedTransaction) + [
                    'error' => $errorMessage,
                    'error_code' => $errorCode,
                    'all_errors' => $allErrors,
                    'location_id' => $request->location_id,
                    'environment' => $account->environment,
                    'account_id' => $account->id,
                    'amount' => (float) $request->amount,
                    'payable_type' => $request->payable_type,
                    'payable_id' => $request->payable_id,
                    'response_null' => $response === null,
                    'outcome_unknown' => $outcomeUnknown,
                    'is_auth_error' => $errorCode === 'E00007',
                    'suggestion' => $errorCode === 'E00007' ? 'Check if credentials match environment. Run test-connection endpoint.' : null,
                ]);

                if ($outcomeUnknown) {
                    $gateway->alertStaff(
                        (int) $request->location_id,
                        'Card payment needs checking in Authorize.Net',
                        "Authorize.Net did not answer a card payment of $" . number_format((float) $chargeAmount, 2)
                            . ' for ' . trim(($request->customer['first_name'] ?? '') . ' ' . ($request->customer['last_name'] ?? '') . ' ' . ($request->customer['email'] ?? ''))
                            . ', so it was not booked. Check Authorize.Net for a charge with invoice ' . substr((string) $request->order_id, 0, 20) . ' and refund it if one went through.',
                        [
                            'order_id' => substr((string) $request->order_id, 0, 20),
                            'amount' => (float) $request->amount,
                            'payable_type' => $request->payable_type,
                            'payable_id' => $request->payable_id,
                            'guest_email' => $request->customer['email'] ?? null,
                            'reason' => 'no_gateway_answer',
                        ]
                    );
                }

                $this->forceDeletePayableOnFailure($request->payable_id ?? null, $request->payable_type ?? null, $request);

                return response()->json([
                    'success' => false,
                    'message' => $errorMessage,
                    'error_code' => $errorCode,
                    'transaction_error_code' => $transactionError?->getErrorCode(),
                    'environment' => $account->environment,
                    'help' => $errorCode === 'E00007' ? 'Authentication failed. Please verify your Authorize.Net credentials match the selected environment (sandbox/production).' : null,
                ], 400);
            }

        } catch (\Illuminate\Contracts\Encryption\DecryptException $e) {
            Log::error('Payment processing - credential decryption failed', [
                'error' => $e->getMessage(),
                'location_id' => $request->location_id,
            ]);

            $this->forceDeletePayableOnFailure($request->payable_id ?? null, $request->payable_type ?? null, $request);

            return response()->json([
                'success' => false,
                'message' => 'Payment configuration error. Please contact support.',
                'error_code' => 'DECRYPTION_FAILED'
            ], 500);
        } catch (\Throwable $e) {
            Log::error('Payment processing exception', [
                'error' => $e->getMessage(),
                'location_id' => $request->location_id,
                'approved_transaction_id' => $approvedTransactionId,
                'payment_recorded' => $recordedPayment !== null,
                'trace' => $e->getTraceAsString(),
            ]);

            if ($approvedTransactionId !== null && $recordedPayment === null) {
                $recordedPayment = rescue(fn () => Payment::where('transaction_id', $approvedTransactionId)->first(), null, false);
            }

            if ($recordedPayment !== null) {
                return response()->json([
                    'success' => true,
                    'message' => 'Payment processed successfully',
                    'transaction_id' => $recordedPayment->transaction_id,
                    'payment' => $recordedPayment,
                    'email_sent' => false,
                    'email_error' => null,
                ]);
            }

            if ($approvedTransactionId !== null) {
                $gateway = app(AuthorizeNetGateway::class);
                $voided = $gateway->void($merchantAuthentication, $environment, $approvedTransactionId);

                Log::error('CHARGE_NOT_RECORDED: an approved card payment could not be saved', [
                    'transaction_id' => $approvedTransactionId,
                    'voided' => $voided,
                    'payable_type' => $request->payable_type,
                    'payable_id' => $request->payable_id,
                    'amount' => (float) $chargeAmount,
                    'location_id' => $request->location_id,
                ]);

                if (! $voided) {
                    $gateway->alertStaff(
                        (int) $request->location_id,
                        'Card payment needs action in Authorize.Net',
                        "A card payment of $" . number_format((float) $chargeAmount, 2) . " (transaction {$approvedTransactionId}) was approved but could not be saved, and it could not be voided automatically. The guest was told it did not go through, so void or refund it in Authorize.Net.",
                        [
                            'transaction_id' => $approvedTransactionId,
                            'amount' => (float) $chargeAmount,
                            'payable_type' => $request->payable_type,
                            'payable_id' => $request->payable_id,
                            'guest_email' => $request->customer['email'] ?? null,
                            'reason' => 'payment_not_recorded',
                        ]
                    );
                }

                $this->forceDeletePayableOnFailure($request->payable_id ?? null, $request->payable_type ?? null, $request);

                return response()->json([
                    'success' => false,
                    'message' => $voided
                        ? 'Something went wrong while saving your payment, so it was cancelled and your card was not charged. Please try again.'
                        : 'Something went wrong while saving your payment. We could not cancel the charge automatically, so our team has been alerted and will refund it. Please call us before trying again.',
                    'error_code' => 'PAYMENT_NOT_RECORDED',
                ], 500);
            }

            $this->forceDeletePayableOnFailure($request->payable_id ?? null, $request->payable_type ?? null, $request);

            return response()->json([
                'success' => false,
                'message' => $staffPayer
                    ? 'Payment processing failed: ' . $e->getMessage()
                    : 'Payment processing failed. Please try again, or call us if it keeps happening.',
            ], 500);
        }
    }

    private function payableCanStillBePaid(string $payableType, int $payableId): bool
    {
        $payable = match ($payableType) {
            Payment::TYPE_BOOKING => Booking::withTrashed()->find($payableId),
            Payment::TYPE_ATTRACTION_PURCHASE => AttractionPurchase::withTrashed()->find($payableId),
            Payment::TYPE_EVENT_PURCHASE => EventPurchase::withTrashed()->find($payableId),
            Payment::TYPE_TICKET_ORDER => TicketOrder::withTrashed()->find($payableId),
            default => null,
        };

        return $payable !== null
            && ! $payable->trashed()
            && ! in_array((string) $payable->status, ['cancelled', 'refunded'], true);
    }

    private function refuseUnapprovedCharge(Request $request, AnetAPI\TransactionResponseType $tresponse, AuthorizeNetGateway $gateway, AnetAPI\MerchantAuthenticationType $merchantAuthentication, string $environment, float $chargedAmount): JsonResponse
    {
        $guest = trim(($request->customer['first_name'] ?? '') . ' ' . ($request->customer['last_name'] ?? ''));

        $gateway->refuseUnapproved(
            $merchantAuthentication,
            $environment,
            $tresponse,
            (int) $request->location_id,
            $chargedAmount,
            $guest !== '' ? "checkout by {$guest}" : 'online checkout',
            [
                'payable_type' => $request->payable_type,
                'payable_id' => $request->payable_id,
                'guest_email' => $request->customer['email'] ?? null,
            ]
        );

        $this->forceDeletePayableOnFailure($request->payable_id ?? null, $request->payable_type ?? null, $request);

        return response()->json([
            'success' => false,
            'message' => 'Your card payment was not approved, so nothing was booked. Please try a different card, or call us to book.',
            'error_code' => 'PAYMENT_NOT_APPROVED',
        ], 400);
    }

    private function releaseBookingSpace(Booking $booking): void
    {
        PackageTimeSlot::where('booking_id', $booking->id)->update([
            'status' => 'cancelled',
        ]);
    }

    private function forceDeletePayableOnFailure(?int $payableId, ?string $payableType, ?Request $request = null): void
    {
        if (!$payableId || !$payableType) {
            return;
        }

        $caller = $request?->user('sanctum');
        $staffCaller = $request && app(\App\Services\AddOnRuleService::class)->isStaff($caller);
        $staffOwns = function ($record) use ($staffCaller, $caller): bool {
            if (! $staffCaller) {
                return false;
            }

            $companyId = $record instanceof AttractionPurchase
                ? $record->attraction?->location?->company_id
                : $record->location?->company_id;

            return $companyId !== null && (int) $companyId === (int) $caller->company_id;
        };
        $looksLikeThisCheckout = fn ($record): bool => $staffOwns($record)
            || ($request && $this->isFreshOnlineCheckout($record) && $this->provesCheckout($request, $payableType, $record));

        try {
            $payable = null;

            if ($payableType === Payment::TYPE_BOOKING) {
                $payable = Booking::find($payableId);
            } elseif ($payableType === Payment::TYPE_ATTRACTION_PURCHASE) {
                $payable = AttractionPurchase::find($payableId);
            } elseif ($payableType === Payment::TYPE_EVENT_PURCHASE) {
                $payable = EventPurchase::find($payableId);
            } elseif ($payableType === Payment::TYPE_TICKET_ORDER) {
                $order = TicketOrder::with(['attractionPurchases', 'eventPurchases'])->find($payableId);

                if ($order
                    && $looksLikeThisCheckout($order)
                    && (float) $order->amount_paid <= 0
                    && in_array($order->status, [TicketOrder::STATUS_DRAFT, TicketOrder::STATUS_PENDING], true)
                    && $order->payment_method === 'authorize.net'
                    && $order->created_at?->gt(now()->subDay())
                    && !Payment::where('payable_type', Payment::TYPE_TICKET_ORDER)
                        ->where('payable_id', $order->id)
                        ->where('status', 'completed')
                        ->exists()
                ) {
                    $this->reverseGiftCardFor($order, Payment::TYPE_TICKET_ORDER, 'payment_error_cleanup');

                    foreach ($order->lines() as $line) {
                        $line['model']->forceDelete();
                    }

                    $order->forceDelete();
                    Log::info('Force deleted pending order after payment failure', [
                        'ticket_order_id' => $payableId,
                    ]);
                }

                return;
            }

            if (!$payable || !$looksLikeThisCheckout($payable)) {
                return;
            }

            $isPending = $payableType === Payment::TYPE_ATTRACTION_PURCHASE
                ? $payable->status === AttractionPurchase::STATUS_PENDING
                : $payable->status === 'pending';

            $tookMoney = Payment::where('payable_type', $payableType)
                ->where('payable_id', $payableId)
                ->whereIn('status', ['completed', 'refunded'])
                ->exists();

            if ($isPending && $tookMoney) {
                Log::warning('Kept a pending payable after a failed charge because it already has payments', [
                    'payable_type' => $payableType,
                    'payable_id' => $payableId,
                ]);
            }

            if ($isPending && ! $tookMoney) {
                $this->reverseGiftCardFor($payable, $payableType, 'payment_error_cleanup');
                $payable->forceDelete();
                Log::info('Force deleted pending entity after payment failure', [
                    'payable_type' => $payableType,
                    'payable_id' => $payableId,
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Force delete failed, falling back to soft delete', [
                'payable_id' => $payableId,
                'payable_type' => $payableType,
                'error' => $e->getMessage(),
            ]);

            try {
                $untouched = fn ($record) => $record
                    && $looksLikeThisCheckout($record)
                    && !Payment::where('payable_type', $payableType)
                        ->where('payable_id', $payableId)
                        ->whereIn('status', ['completed', 'refunded'])
                        ->exists();
                $fallback = null;
                if ($payableType === Payment::TYPE_BOOKING) {
                    $fallback = Booking::find($payableId);
                    if ($untouched($fallback) && $fallback->status === 'pending') {
                        $fallback->delete();
                        $this->releaseBookingSpace($fallback);
                    }
                } elseif ($payableType === Payment::TYPE_ATTRACTION_PURCHASE) {
                    $fallback = AttractionPurchase::find($payableId);
                    if ($untouched($fallback) && $fallback->status === AttractionPurchase::STATUS_PENDING) {
                        $fallback->delete();
                    }
                } elseif ($payableType === Payment::TYPE_EVENT_PURCHASE) {
                    $fallback = EventPurchase::find($payableId);
                    if ($untouched($fallback) && $fallback->status === 'pending') {
                        $fallback->delete();
                    }
                }

                Log::info('Soft deleted pending entity as fallback after force delete failure', [
                    'payable_type' => $payableType,
                    'payable_id' => $payableId,
                ]);
            } catch (\Exception $fallbackError) {
                Log::error('Soft delete fallback also failed', [
                    'payable_id' => $payableId,
                    'payable_type' => $payableType,
                    'error' => $fallbackError->getMessage(),
                ]);
            }
        }
    }

    private function provesCheckout(Request $request, string $payableType, $record): bool
    {
        if (! $record) {
            return false;
        }

        if ($payableType === Payment::TYPE_TICKET_ORDER) {
            return $record instanceof TicketOrder && \App\Support\CheckoutToken::presentedForOrder($request, $record);
        }

        return in_array($payableType, [Payment::TYPE_BOOKING, Payment::TYPE_ATTRACTION_PURCHASE, Payment::TYPE_EVENT_PURCHASE], true)
            && \App\Support\CheckoutToken::presented($request, $payableType, (int) $record->id);
    }

    private function isFreshOnlineCheckout($record): bool
    {
        return $record
            && $record->payment_method === 'authorize.net'
            && empty($record->created_by)
            && $record->created_at?->gt(now()->subMinutes(30));
    }

    public function invoice(Payment $payment)
    {
        if ($denied = $this->denyForeignPayment($payment)) {
            return $denied;
        }

        $payment->load(['customer', 'location']);

        $payable = $payment->getPayableDetails();

        if ($payable) {
            if ($payment->payable_type === Payment::TYPE_BOOKING) {
                $payable->load(['package', 'customer']);
            } elseif ($payment->payable_type === Payment::TYPE_ATTRACTION_PURCHASE) {
                $payable->load(['attraction', 'customer']);
            } elseif ($payment->payable_type === Payment::TYPE_EVENT_PURCHASE) {
                $payable->load(['event', 'customer', 'location']);
            }
        }

        $location = $payment->location;

        $company = null;
        $companyName = 'ZapZone';
        if ($location && $location->company_id) {
            $company = Company::find($location->company_id);
            if ($company) {
                $companyName = $company->name;
            }
        }

        $customer = $payment->customer;

        $timezone = $location->timezone ?? 'UTC';

        $pdf = Pdf::loadView('exports.payment-invoice', [
            'payment' => $payment,
            'payable' => $payable,
            'customer' => $customer,
            'location' => $location,
            'company' => $company,
            'companyName' => $companyName,
            'timezone' => $timezone,
        ]);

        $pdf->setPaper('A4', 'portrait');

        $filename = 'invoice_' . str_pad($payment->id, 6, '0', STR_PAD_LEFT) . '_' . date('Ymd') . '.pdf';

        return $pdf->download($filename);
    }

    public function invoiceView(Payment $payment)
    {
        if ($denied = $this->denyForeignPayment($payment)) {
            return $denied;
        }

        $payment->load(['customer', 'location']);

        $payable = $payment->getPayableDetails();

        if ($payable) {
            if ($payment->payable_type === Payment::TYPE_BOOKING) {
                $payable->load(['package', 'customer', 'room', 'location', 'addOns', 'attractions']);
            } elseif ($payment->payable_type === Payment::TYPE_ATTRACTION_PURCHASE) {
                $payable->load(['attraction', 'customer', 'location']);
            } elseif ($payment->payable_type === Payment::TYPE_EVENT_PURCHASE) {
                $payable->load(['event', 'customer', 'location', 'addOns']);
            }
        }

        $location = $payment->location;

        $company = null;
        $companyName = 'ZapZone';
        if ($location && $location->company_id) {
            $company = Company::find($location->company_id);
            if ($company) {
                $companyName = $company->name;
            }
        }

        $customer = $payment->customer;

        $timezone = $location->timezone ?? 'UTC';

        $pdf = Pdf::loadView('exports.payment-invoice', [
            'payment' => $payment,
            'payable' => $payable,
            'customer' => $customer,
            'location' => $location,
            'company' => $company,
            'companyName' => $companyName,
            'timezone' => $timezone,
        ]);

        $pdf->setPaper('A4', 'portrait');

        return $pdf->stream('invoice_' . str_pad($payment->id, 6, '0', STR_PAD_LEFT) . '.pdf');
    }

    public function invoicesReport(Request $request)
    {
        $request->validate([
            'location_id' => 'nullable|exists:locations,id',
            'status' => ['nullable', Rule::in(['pending', 'completed', 'failed', 'refunded', 'voided'])],
            'method' => ['nullable', Rule::in(['card', 'cash', 'authorize.net', 'in-store'])],
            'payable_type' => ['nullable', Rule::in([Payment::TYPE_BOOKING, Payment::TYPE_ATTRACTION_PURCHASE, Payment::TYPE_EVENT_PURCHASE, Payment::TYPE_TICKET_ORDER])],
            'customer_id' => 'nullable|exists:customers,id',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'payment_ids' => 'nullable|array',
            'payment_ids.*' => 'exists:payments,id',
        ]);

        $query = Payment::with(['customer', 'location']);
        $this->scopePaymentsToActor($query, $request);

        if ($request->has('location_id')) {
            $query->where('location_id', $request->location_id);
        }

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        if ($request->has('method')) {
            $query->where('method', $request->method);
        }

        if ($request->has('payable_type')) {
            $query->where('payable_type', $request->payable_type);
        }

        if ($request->has('customer_id')) {
            $query->where('customer_id', $request->customer_id);
        }

        DateRange::apply($query, 'created_at', $request->start_date, $request->end_date);

        if ($request->has('payment_ids') && is_array($request->payment_ids)) {
            $query->whereIn('id', $request->payment_ids);
        }

        $payments = $query->orderBy('created_at', 'desc')->get();

        foreach ($payments as $payment) {
            if ($payment->payable_type === Payment::TYPE_BOOKING) {
                $payment->payable = Booking::withTrashed()->with('package')->find($payment->payable_id);
            } elseif ($payment->payable_type === Payment::TYPE_ATTRACTION_PURCHASE) {
                $payment->payable = AttractionPurchase::withTrashed()->with('attraction')->find($payment->payable_id);
            } elseif ($payment->payable_type === Payment::TYPE_EVENT_PURCHASE) {
                $payment->payable = EventPurchase::withTrashed()->with('event')->find($payment->payable_id);
            }
        }

        $charged = fn ($payment) => (float) $payment->amount + (float) ($payment->booking_fee ?? 0);
        $summary = [
            'total_count' => $payments->count(),
            'total_amount' => $payments->sum($charged),
            'completed_count' => $payments->where('status', 'completed')->count(),
            'completed_amount' => $payments->where('status', 'completed')->sum($charged),
            'pending_count' => $payments->where('status', 'pending')->count(),
            'pending_amount' => $payments->where('status', 'pending')->sum($charged),
            'refunded_count' => $payments->where('status', 'refunded')->count(),
            'refunded_amount' => $payments->where('status', 'refunded')->sum($charged),
        ];

        $locationName = 'All Locations';
        $companyName = 'ZapZone';
        $company = null;

        if ($request->has('location_id')) {
            $location = Location::find($request->location_id);
            if ($location) {
                $locationName = $location->name;
                if ($location->company_id) {
                    $company = Company::find($location->company_id);
                    if ($company) {
                        $companyName = $company->name;
                    }
                }
            }
        }

        $filters = [];
        if ($request->has('start_date') && $request->has('end_date')) {
            $filters['date_range'] = Carbon::parse($request->start_date)->format('M d, Y') .
                                     ' - ' . Carbon::parse($request->end_date)->format('M d, Y');
        } elseif ($request->has('start_date')) {
            $filters['date_range'] = 'From ' . Carbon::parse($request->start_date)->format('M d, Y');
        } elseif ($request->has('end_date')) {
            $filters['date_range'] = 'Until ' . Carbon::parse($request->end_date)->format('M d, Y');
        }

        if ($request->has('status')) {
            $filters['status'] = $request->status;
        }
        if ($request->has('method')) {
            $filters['method'] = $request->method;
        }
        if ($request->has('payable_type')) {
            $filters['payable_type'] = $request->payable_type;
        }

        $timezone = isset($location) && $location ? ($location->timezone ?? 'UTC') : 'UTC';

        $pdf = Pdf::loadView('exports.payment-invoices-report', [
            'payments' => $payments,
            'summary' => $summary,
            'company' => $company,
            'companyName' => $companyName,
            'locationName' => $locationName,
            'filters' => count($filters) > 0 ? $filters : null,
            'reportTitle' => 'Payment Invoices Report',
            'timezone' => $timezone,
        ]);

        $pdf->setPaper('A4', 'portrait');

        $filename = 'invoices_report_' . date('Ymd_His') . '.pdf';

        if ($request->get('download', false)) {
            return $pdf->download($filename);
        }

        return $pdf->stream($filename);
    }

    public function invoicesBulk(Request $request)
    {
        $request->validate([
            'payment_ids' => 'required|array|min:1',
            'payment_ids.*' => 'exists:payments,id',
        ]);

        $paymentsQuery = Payment::with(['customer', 'location'])
            ->whereIn('id', $request->payment_ids);
        $this->scopePaymentsToActor($paymentsQuery, $request);
        $payments = $paymentsQuery
            ->orderBy('created_at', 'desc')
            ->get();

        if ($payments->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'No payments found for the provided IDs'
            ], 404);
        }

        $html = '';
        $totalPayments = $payments->count();
        $index = 0;

        foreach ($payments as $payment) {
            $index++;

            $payable = $payment->getPayableDetails();

            if ($payable) {
                if ($payment->payable_type === Payment::TYPE_BOOKING) {
                    $payable->load(['package', 'customer', 'room', 'location', 'addOns', 'attractions']);
                } elseif ($payment->payable_type === Payment::TYPE_ATTRACTION_PURCHASE) {
                    $payable->load(['attraction', 'customer', 'location']);
                } elseif ($payment->payable_type === Payment::TYPE_EVENT_PURCHASE) {
                    $payable->load(['event', 'customer', 'location', 'addOns']);
                }
            }

            $location = $payment->location;

            $company = null;
            $companyName = 'ZapZone';
            if ($location && $location->company_id) {
                $company = Company::find($location->company_id);
                if ($company) {
                    $companyName = $company->name;
                }
            }

            $customer = $payment->customer;
            $timezone = $location->timezone ?? 'UTC';

            $invoiceHtml = view('exports.payment-invoice', [
                'payment' => $payment,
                'payable' => $payable,
                'customer' => $customer,
                'location' => $location,
                'company' => $company,
                'companyName' => $companyName,
                'timezone' => $timezone,
            ])->render();

            $html .= $invoiceHtml;

            if ($index < $totalPayments) {
                $html .= '<div style="page-break-after: always;"></div>';
            }
        }

        $pdf = Pdf::loadHTML($html);
        $pdf->setPaper('A4', 'portrait');

        $filename = 'invoices_bulk_' . date('Ymd_His') . '.pdf';

        if ($request->get('download', true)) {
            return $pdf->download($filename);
        }

        return $pdf->stream($filename);
    }

    public function invoicesDay(Request $request, string $date)
    {
        $request->merge([
            'start_date' => $date,
            'end_date' => $date,
        ]);

        return $this->invoicesExport($request);
    }

    public function invoicesWeek(Request $request, string $week = 'current')
    {
        if ($week === 'current') {
            $startOfWeek = now()->startOfWeek();
            $endOfWeek = now()->endOfWeek();
        } elseif ($week === 'next') {
            $startOfWeek = now()->addWeek()->startOfWeek();
            $endOfWeek = now()->addWeek()->endOfWeek();
        } else {
            $date = Carbon::parse($week);
            $startOfWeek = $date->startOfWeek();
            $endOfWeek = $date->copy()->endOfWeek();
        }

        $request->merge([
            'start_date' => $startOfWeek->format('Y-m-d'),
            'end_date' => $endOfWeek->format('Y-m-d'),
        ]);

        return $this->invoicesExport($request);
    }

    public function invoicesExport(Request $request)
    {
        $request->validate([
            'payment_ids' => 'nullable|array',
            'payment_ids.*' => 'exists:payments,id',
            'payable_type' => ['nullable', Rule::in([Payment::TYPE_BOOKING, Payment::TYPE_ATTRACTION_PURCHASE, Payment::TYPE_EVENT_PURCHASE, Payment::TYPE_TICKET_ORDER])],
            'date' => 'nullable|date',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'week' => 'nullable|string',
            'location_id' => 'nullable|exists:locations,id',
            'customer_id' => 'nullable|exists:customers,id',
            'status' => ['nullable', Rule::in(['pending', 'completed', 'failed', 'refunded', 'voided'])],
            'method' => ['nullable', Rule::in(['card', 'cash', 'authorize.net', 'in-store'])],
            'view_mode' => ['nullable', Rule::in(['report', 'individual'])],
        ]);

        $query = Payment::with(['customer', 'location']);
        $this->scopePaymentsToActor($query, $request);
        $dateRange = null;

        if ($request->has('payment_ids')) {
            $ids = is_array($request->payment_ids)
                ? $request->payment_ids
                : explode(',', $request->payment_ids);
            $query->whereIn('id', $ids);
        }

        if ($request->has('payable_type')) {
            $query->where('payable_type', $request->payable_type);
        }

        if ($request->has('date')) {
            $date = $request->date;
            DateRange::apply($query, 'created_at', $date, $date);
            $dateRange = ['start' => $date, 'end' => $date];
        }

        if ($request->has('start_date') && $request->has('end_date')) {
            $startDate = Carbon::parse($request->start_date)->startOfDay();
            $endDate = Carbon::parse($request->end_date)->endOfDay();
            $query->whereBetween('created_at', [$startDate, $endDate]);
            $dateRange = ['start' => $request->start_date, 'end' => $request->end_date];
        } elseif ($request->has('start_date')) {
            $startDate = Carbon::parse($request->start_date)->startOfDay();
            $query->where('created_at', '>=', $startDate);
            $dateRange = ['start' => $request->start_date, 'end' => now()->format('Y-m-d')];
        } elseif ($request->has('end_date')) {
            $endDate = Carbon::parse($request->end_date)->endOfDay();
            $query->where('created_at', '<=', $endDate);
            $dateRange = ['start' => 'Beginning', 'end' => $request->end_date];
        }

        if ($request->has('week') && !$request->has('start_date') && !$request->has('date')) {
            $weekParam = $request->week;

            if ($weekParam === 'current') {
                $startOfWeek = now()->startOfWeek();
                $endOfWeek = now()->endOfWeek();
            } elseif ($weekParam === 'next') {
                $startOfWeek = now()->addWeek()->startOfWeek();
                $endOfWeek = now()->addWeek()->endOfWeek();
            } else {
                $date = Carbon::parse($weekParam);
                $startOfWeek = $date->startOfWeek();
                $endOfWeek = $date->copy()->endOfWeek();
            }

            $query->whereBetween('created_at', [$startOfWeek, $endOfWeek]);
            $dateRange = ['start' => $startOfWeek->format('Y-m-d'), 'end' => $endOfWeek->format('Y-m-d')];
        }

        if ($request->has('location_id')) {
            $query->where('location_id', $request->location_id);
        }

        if ($request->has('customer_id')) {
            $query->where('customer_id', $request->customer_id);
        }

        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        if ($request->has('method')) {
            $query->where('method', $request->method);
        }

        $query->orderBy('created_at', 'desc');

        $payments = $query->get();

        if ($payments->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'No payments found for the specified criteria'
            ], 404);
        }

        foreach ($payments as $payment) {
            if ($payment->payable_type === Payment::TYPE_BOOKING) {
                $payment->payable = Booking::with(['package', 'customer', 'room', 'location', 'addOns', 'attractions'])->find($payment->payable_id);
            } elseif ($payment->payable_type === Payment::TYPE_ATTRACTION_PURCHASE) {
                $payment->payable = AttractionPurchase::with(['attraction.location', 'customer'])->find($payment->payable_id);
            } elseif ($payment->payable_type === Payment::TYPE_EVENT_PURCHASE) {
                $payment->payable = EventPurchase::with(['event', 'customer', 'location', 'addOns'])->find($payment->payable_id);
            }
        }

        $viewMode = $request->get('view_mode', 'individual');

        $location = null;
        $locationName = 'All Locations';
        $company = null;
        $companyName = 'ZapZone';

        if ($request->has('location_id')) {
            $location = Location::find($request->location_id);
            if ($location) {
                $locationName = $location->name;
                if ($location->company_id) {
                    $company = Company::find($location->company_id);
                    if ($company) {
                        $companyName = $company->name;
                    }
                }
            }
        }

        if ($viewMode === 'report') {
            $charged = fn ($payment) => (float) $payment->amount + (float) ($payment->booking_fee ?? 0);
            $summary = [
                'total_count' => $payments->count(),
                'total_amount' => $payments->sum($charged),
                'completed_count' => $payments->where('status', 'completed')->count(),
                'completed_amount' => $payments->where('status', 'completed')->sum($charged),
                'pending_count' => $payments->where('status', 'pending')->count(),
                'pending_amount' => $payments->where('status', 'pending')->sum($charged),
                'refunded_count' => $payments->where('status', 'refunded')->count(),
                'refunded_amount' => $payments->where('status', 'refunded')->sum($charged),
                'booking_count' => $payments->where('payable_type', Payment::TYPE_BOOKING)->count(),
                'booking_amount' => $payments->where('payable_type', Payment::TYPE_BOOKING)->sum($charged),
                'attraction_count' => $payments->where('payable_type', Payment::TYPE_ATTRACTION_PURCHASE)->count(),
                'attraction_amount' => $payments->where('payable_type', Payment::TYPE_ATTRACTION_PURCHASE)->sum($charged),
                'event_purchase_count' => $payments->where('payable_type', Payment::TYPE_EVENT_PURCHASE)->count(),
                'event_purchase_amount' => $payments->where('payable_type', Payment::TYPE_EVENT_PURCHASE)->sum($charged),
            ];

            $filters = [];
            if ($dateRange) {
                if ($dateRange['start'] === $dateRange['end']) {
                    $filters['date_range'] = Carbon::parse($dateRange['start'])->format('l, F j, Y');
                } else {
                    $filters['date_range'] = Carbon::parse($dateRange['start'])->format('M d, Y') .
                                             ' - ' . Carbon::parse($dateRange['end'])->format('M d, Y');
                }
            }
            if ($request->has('payable_type')) {
                $filters['payable_type'] = $request->payable_type;
            }
            if ($request->has('status')) {
                $filters['status'] = $request->status;
            }
            if ($request->has('method')) {
                $filters['method'] = $request->method;
            }

            $reportTimezone = isset($location) && $location ? ($location->timezone ?? 'UTC') : 'UTC';

            $pdf = Pdf::loadView('exports.payment-invoices-report', [
                'payments' => $payments,
                'summary' => $summary,
                'company' => $company,
                'companyName' => $companyName,
                'locationName' => $locationName,
                'filters' => count($filters) > 0 ? $filters : null,
                'reportTitle' => $this->getReportTitle($request, $dateRange),
                'timezone' => $reportTimezone,
            ]);
        } else {
            $html = '';
            $totalPayments = $payments->count();
            $index = 0;

            foreach ($payments as $payment) {
                $index++;

                $payable = $payment->payable;
                $paymentLocation = $payment->location;
                if (!$paymentLocation && $payable) {
                    if ($payment->payable_type === Payment::TYPE_BOOKING) {
                        $paymentLocation = $payable->location ?? null;
                    } elseif ($payment->payable_type === Payment::TYPE_ATTRACTION_PURCHASE) {
                        $paymentLocation = $payable->attraction->location ?? null;
                    } elseif ($payment->payable_type === Payment::TYPE_EVENT_PURCHASE) {
                        $paymentLocation = $payable->location ?? null;
                    }
                }
                $paymentLocation = $paymentLocation ?? $location;
                $paymentCompany = null;
                $paymentCompanyName = $companyName;

                if ($paymentLocation && $paymentLocation->company_id) {
                    $paymentCompany = Company::find($paymentLocation->company_id);
                    if ($paymentCompany) {
                        $paymentCompanyName = $paymentCompany->name;
                    }
                }

                $invoiceHtml = view('exports.payment-invoice', [
                    'payment' => $payment,
                    'payable' => $payable,
                    'customer' => $payment->customer,
                    'location' => $paymentLocation,
                    'company' => $paymentCompany,
                    'companyName' => $paymentCompanyName,
                    'timezone' => $paymentLocation->timezone ?? 'UTC',
                ])->render();

                $html .= $invoiceHtml;

                if ($index < $totalPayments) {
                    $html .= '<div style="page-break-after: always;"></div>';
                }
            }

            $pdf = Pdf::loadHTML($html);
        }

        $pdf->setPaper('A4', 'portrait');

        $filename = 'invoices';
        if ($request->has('payable_type')) {
            $filename .= '-' . str_replace('_', '-', $request->payable_type);
        }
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

    private function getReportTitle(Request $request, ?array $dateRange): string
    {
        $title = 'Payment Invoices';

        if ($request->has('payable_type')) {
            if ($request->payable_type === Payment::TYPE_BOOKING) {
                $title = 'Package Booking Invoices';
            } elseif ($request->payable_type === Payment::TYPE_ATTRACTION_PURCHASE) {
                $title = 'Attraction Purchase Invoices';
            } elseif ($request->payable_type === Payment::TYPE_EVENT_PURCHASE) {
                $title = 'Event Purchase Invoices';
            }
        }

        if ($dateRange) {
            if ($dateRange['start'] === $dateRange['end']) {
                $title .= ' - ' . Carbon::parse($dateRange['start'])->format('F j, Y');
            }
        }

        return $title;
    }

    public function packageInvoicesExport(Request $request)
    {
        $request->validate([
            'package_id' => 'required|exists:packages,id',
            'date' => 'nullable|date',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'location_id' => 'nullable|exists:locations,id',
            'status' => ['nullable', Rule::in(['pending', 'completed', 'failed', 'refunded', 'voided'])],
        ]);

        $user = auth()->user();

        $package = Package::findOrFail($request->package_id);

        $query = Payment::with(['customer', 'location'])
            ->where('payable_type', Payment::TYPE_BOOKING)
            ->whereHas('booking', function ($q) use ($request) {
                $q->where('package_id', $request->package_id);
            });

        if ($user->location_id) {
            $query->where('location_id', $user->location_id);
        } else {
            if ($request->has('location_id')) {
                $location = Location::where('id', $request->location_id)
                    ->where('company_id', $user->company_id)
                    ->first();

                if (!$location) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Location not found or access denied'
                    ], 403);
                }

                $query->where('location_id', $request->location_id);
            } else {
                $companyLocationIds = Location::where('company_id', $user->company_id)->pluck('id');
                $query->whereIn('location_id', $companyLocationIds);
            }
        }

        $dateRange = null;

        if ($request->has('date')) {
            $date = $request->date;
            DateRange::apply($query, 'created_at', $date, $date);
            $dateRange = ['start' => $date, 'end' => $date];
        }

        if ($request->has('start_date') && $request->has('end_date')) {
            $startDate = Carbon::parse($request->start_date)->startOfDay();
            $endDate = Carbon::parse($request->end_date)->endOfDay();
            $query->whereBetween('created_at', [$startDate, $endDate]);
            $dateRange = ['start' => $request->start_date, 'end' => $request->end_date];
        } elseif ($request->has('start_date')) {
            $startDate = Carbon::parse($request->start_date)->startOfDay();
            $query->where('created_at', '>=', $startDate);
            $dateRange = ['start' => $request->start_date, 'end' => now()->format('Y-m-d')];
        } elseif ($request->has('end_date')) {
            $endDate = Carbon::parse($request->end_date)->endOfDay();
            $query->where('created_at', '<=', $endDate);
            $dateRange = ['start' => 'Beginning', 'end' => $request->end_date];
        }


        if ($request->has('status')) {
            $query->where('status', $request->status);
        }

        $query->orderBy('created_at', 'desc');

        $payments = $query->get();

        if ($payments->isEmpty()) {
            return response()->json([
                'success' => false,
                'message' => 'No payments found for this package with the specified criteria'
            ], 404);
        }

        foreach ($payments as $payment) {
            $payment->payable = Booking::with([
                'package',
                'customer',
                'room',
                'location',
                'addOns',
                'attractions'
            ])->find($payment->payable_id);
        }

        $location = null;
        $locationName = 'All Locations';
        $company = null;
        $companyName = 'ZapZone';

        if ($user->company_id) {
            $company = Company::find($user->company_id);
            if ($company) {
                $companyName = $company->name;
            }
        }

        if ($user->location_id) {
            $location = Location::find($user->location_id);
            if ($location) {
                $locationName = $location->name;
            }
        } elseif ($request->has('location_id')) {
            $location = Location::find($request->location_id);
            if ($location) {
                $locationName = $location->name;
            }
        }

        $charged = fn ($payment) => (float) $payment->amount + (float) ($payment->booking_fee ?? 0);
        $summary = [
            'total_invoices' => $payments->count(),
            'total_amount' => $payments->sum($charged),
            'completed_count' => $payments->where('status', 'completed')->count(),
            'completed_amount' => $payments->where('status', 'completed')->sum($charged),
            'pending_count' => $payments->where('status', 'pending')->count(),
            'pending_amount' => $payments->where('status', 'pending')->sum($charged),
            'refunded_count' => $payments->where('status', 'refunded')->count(),
            'refunded_amount' => $payments->where('status', 'refunded')->sum($charged),
            'total_bookings' => $payments->unique('payable_id')->count(),
        ];

        $packageTimezone = isset($location) && $location ? ($location->timezone ?? 'UTC') : 'UTC';

        $pdf = Pdf::loadView('exports.package-invoices-report', [
            'payments' => $payments,
            'package' => $package,
            'summary' => $summary,
            'company' => $company,
            'companyName' => $companyName,
            'locationName' => $locationName,
            'dateRange' => $dateRange,
            'timezone' => $packageTimezone,
        ]);

        $pdf->setPaper('A4', 'portrait');

        $filename = 'invoices-' . \Illuminate\Support\Str::slug($package->name);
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

    private function handleSignatureUpload(string $image): string
    {
        if (is_string($image) && strpos($image, 'data:image') === 0) {
            preg_match('/data:image\/(\w+);base64,/', $image, $matches);
            $imageType = $matches[1] ?? 'png';
            $base64Data = substr($image, strpos($image, ',') + 1);
            $imageData = base64_decode($base64Data, true);

            $filename = uniqid() . '.' . $imageType;
            $path = 'images/signatures';
            $fullPath = storage_path('app/public/' . $path);

            if (!file_exists($fullPath)) {
                mkdir($fullPath, 0755, true);
            }

            file_put_contents($fullPath . '/' . $filename, $imageData);

            return $path . '/' . $filename;
        }

        return $image;
    }
}
