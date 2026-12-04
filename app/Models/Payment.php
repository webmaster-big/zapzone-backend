<?php

namespace App\Models;

use App\Support\CardBrand;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Payment extends Model
{
    use HasFactory, SoftDeletes;

    protected static function booted(): void
    {
        $touchBooking = function (Payment $payment) {
            if ($payment->payable_type === self::TYPE_BOOKING && $payment->payable_id) {
                \Illuminate\Support\Facades\DB::table('bookings')->where('id', $payment->payable_id)->update(['updated_at' => now()]);
            }
        };

        static::saved($touchBooking);
        static::deleted($touchBooking);
        static::restored($touchBooking);

        static::creating(function (Payment $payment) {
            if (!$payment->channel && \App\Support\SchemaSupport::hasColumn('payments', 'channel')) {
                $payment->channel = self::channelFor($payment);
            }

            foreach (['recorded_by', 'reverses_payment_id', 'external_reference', 'booking_fee', 'booking_fee_lines'] as $column) {
                if (array_key_exists($column, $payment->getAttributes()) && !\App\Support\SchemaSupport::hasColumn('payments', $column)) {
                    unset($payment->{$column});
                }
            }

            if ($payment->payment_kind === null && \App\Support\SchemaSupport::hasColumn('payments', 'payment_kind')) {
                $payment->payment_kind = self::kindAtPayment($payment);
            }
        });
    }

    public const CHANNEL_ONLINE = 'online';
    public const CHANNEL_IN_STORE = 'in_store';
    public const CHANNEL_STAFF_CARD = 'staff_card';
    public const CHANNEL_UNVERIFIED = 'unverified';

    public static function channelFor(Payment $payment): string
    {
        if ($payment->reverses_payment_id) {
            $original = self::withTrashed()->find($payment->reverses_payment_id);

            if ($original?->channel) {
                return $original->channel;
            }
        }

        if (in_array($payment->method, ['cash', 'card', 'in-store'], true)) {
            return self::CHANNEL_IN_STORE;
        }

        if ($payment->method === 'authorize.net') {
            return $payment->recorded_by ? self::CHANNEL_STAFF_CARD : self::CHANNEL_ONLINE;
        }

        return self::CHANNEL_UNVERIFIED;
    }

    public const KIND_DEPOSIT = 'deposit';
    public const KIND_FULL = 'full';
    public const KIND_BALANCE = 'balance';

    public static function kindAtPayment(Payment $payment): ?string
    {
        if ($payment->reverses_payment_id || in_array($payment->status, ['refunded', 'voided', 'failed'], true) || ! $payment->payable_id) {
            return null;
        }

        $table = match ($payment->payable_type) {
            self::TYPE_BOOKING => 'bookings',
            self::TYPE_ATTRACTION_PURCHASE => 'attraction_purchases',
            self::TYPE_EVENT_PURCHASE => 'event_purchases',
            self::TYPE_TICKET_ORDER => 'ticket_orders',
            default => null,
        };

        if ($table === null) {
            return null;
        }

        $total = \Illuminate\Support\Facades\DB::table($table)->where('id', $payment->payable_id)->value('total_amount');

        if ($total === null) {
            return null;
        }

        $rows = self::where('payable_type', $payment->payable_type)->where('payable_id', $payment->payable_id);
        $captured = (float) (clone $rows)->where('status', 'completed')->sum('amount');
        $returned = (float) (clone $rows)->where('status', 'refunded')
            ->where(fn ($q) => $q->whereNotNull('reverses_payment_id')->orWhere('notes', 'like', 'Refund from Payment #%'))
            ->sum('amount');

        if ($captured - $returned > 0.005) {
            return self::KIND_BALANCE;
        }

        $tolerance = (float) config('checkout.total_tolerance', 0.05);

        return (float) $payment->amount + $tolerance >= (float) $total ? self::KIND_FULL : self::KIND_DEPOSIT;
    }

    public const TYPE_BOOKING = 'booking';
    public const TYPE_ATTRACTION_PURCHASE = 'attraction_purchase';
    public const TYPE_EVENT_PURCHASE = 'event_purchase';
    public const TYPE_TICKET_ORDER = 'ticket_order';
    public const TYPE_GIFT_CARD = 'gift_card';

    protected $fillable = [
        'payable_id',
        'payable_type',
        'customer_id',
        'transaction_id',
        'amount',
        'booking_fee',
        'booking_fee_lines',
        'payment_kind',
        'currency',
        'method',
        'status',
        'notes',
        'signature_image',
        'terms_accepted',
        'paid_at',
        'refunded_at',
        'payment_id',
        'card_last_four',
        'card_type',
        'avs_result_code',
        'cvv_result_code',
        'location_id',
        'channel',
        'reverses_payment_id',
        'external_reference',
        'recorded_by',
    ];

    protected $appends = ['card_label'];

    protected $casts = [
        'amount' => 'decimal:2',
        'booking_fee' => 'decimal:2',
        'booking_fee_lines' => 'array',
        'paid_at' => 'datetime',
        'refunded_at' => 'datetime',
        'terms_accepted' => 'boolean',
    ];


    public static function listColumns(string $columns): string
    {
        foreach (['booking_fee', 'booking_fee_lines'] as $column) {
            if (\App\Support\SchemaSupport::hasColumn('payments', $column)) {
                $columns .= ',' . $column;
            }
        }

        return $columns;
    }

    public function getCardLabelAttribute(): ?string
    {
        return CardBrand::label($this->card_type, $this->card_last_four);
    }

    public function payable(): MorphTo
    {
        return $this->morphTo();
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class, 'payable_id')
            ->where(fn($q) => $this->payable_type === self::TYPE_BOOKING);
    }

    public function attractionPurchase(): BelongsTo
    {
        return $this->belongsTo(AttractionPurchase::class, 'payable_id')
            ->where(fn($q) => $this->payable_type === self::TYPE_ATTRACTION_PURCHASE);
    }

    public function ticketOrder(): BelongsTo
    {
        return $this->belongsTo(TicketOrder::class, 'payable_id');
    }

    public function eventPurchase(): BelongsTo
    {
        return $this->belongsTo(EventPurchase::class, 'payable_id')
            ->where(fn($q) => $this->payable_type === self::TYPE_EVENT_PURCHASE);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    public function scopeCompleted($query)
    {
        return $query->where('status', 'completed');
    }

    public function scopeByMethod($query, $method)
    {
        return $query->where('method', $method);
    }

    public function scopeByStatus($query, $status)
    {
        return $query->where('status', $status);
    }

    public function scopeForBookings($query)
    {
        return $query->where('payable_type', self::TYPE_BOOKING);
    }

    public function scopeForAttractionPurchases($query)
    {
        return $query->where('payable_type', self::TYPE_ATTRACTION_PURCHASE);
    }

    public function scopeForEventPurchases($query)
    {
        return $query->where('payable_type', self::TYPE_EVENT_PURCHASE);
    }

    public function scopeByPayableType($query, $type)
    {
        return $query->where('payable_type', $type);
    }


    public function isForBooking(): bool
    {
        return $this->payable_type === self::TYPE_BOOKING;
    }

    public function isForAttractionPurchase(): bool
    {
        return $this->payable_type === self::TYPE_ATTRACTION_PURCHASE;
    }

    public function isForEventPurchase(): bool
    {
        return $this->payable_type === self::TYPE_EVENT_PURCHASE;
    }

    public function getPayableDetails()
    {
        if ($this->isForBooking()) {
            return Booking::withTrashed()->find($this->payable_id);
        } elseif ($this->isForAttractionPurchase()) {
            return AttractionPurchase::withTrashed()->find($this->payable_id);
        } elseif ($this->isForEventPurchase()) {
            return EventPurchase::withTrashed()->find($this->payable_id);
        } elseif ($this->payable_type === self::TYPE_TICKET_ORDER) {
            return TicketOrder::withTrashed()->find($this->payable_id);
        }
        return null;
    }
}
