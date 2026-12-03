<?php

namespace App\Support;

use App\Models\Location;
use App\Models\Payment;
use App\Services\DailyReceiptsService;
use Illuminate\Support\Facades\DB;

final class BookingFee
{
    public const MAX_PERCENT = 10;

    public const PAYABLE_TYPES = [
        Payment::TYPE_BOOKING,
        Payment::TYPE_ATTRACTION_PURCHASE,
        Payment::TYPE_EVENT_PURCHASE,
        Payment::TYPE_TICKET_ORDER,
    ];

    public static function percentFor(?Location $location): string
    {
        if (! $location || ! SchemaSupport::hasColumn('locations', 'booking_fee_percent')) {
            return '0.00';
        }

        return number_format(max(0, (float) $location->booking_fee_percent), 2, '.', '');
    }

    public static function cents(int $baseCents, string|float $percent): int
    {
        $basisPoints = (int) round(((float) $percent) * 100);

        if ($baseCents <= 0 || $basisPoints <= 0) {
            return 0;
        }

        return intdiv($baseCents * $basisPoints + 5000, 10000);
    }

    public static function forAmount(float|string $amount, ?Location $location): float
    {
        $baseCents = (int) round(((float) $amount) * 100);

        return self::cents($baseCents, self::percentFor($location)) / 100;
    }

    public static function toCents(float|int|string|null $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    public static function preFeeTotalCents(float|int|string|null $totalAmount, mixed $appliedFees): int
    {
        if (is_string($appliedFees)) {
            $appliedFees = json_decode($appliedFees, true);
        }

        $feeCents = 0;

        foreach (is_array($appliedFees) ? $appliedFees : [] as $fee) {
            if (is_array($fee)) {
                $feeCents += max(0, self::toCents($fee['fee_amount'] ?? 0));
            }
        }

        return max(0, self::toCents($totalAmount) - $feeCents);
    }

    public static function baseCents(int $amountCents, int $preFeeTotalCents, int $settledCents): int
    {
        return max(0, min($amountCents, $preFeeTotalCents - max(0, $settledCents)));
    }

    public static function refundShareCents(int $paymentCents, int $feeCents, int $refundedCents, int $feeRefundedCents, int $refundCents): int
    {
        $feeLeft = max(0, $feeCents - $feeRefundedCents);

        if ($feeLeft === 0 || $paymentCents <= 0 || $refundCents <= 0) {
            return 0;
        }

        $refundedAfter = $refundedCents + $refundCents;
        $feeRefundedAfter = $refundedAfter >= $paymentCents
            ? $feeCents
            : intdiv(2 * $feeCents * $refundedAfter + $paymentCents, 2 * $paymentCents);

        return max(0, min($feeLeft, $feeRefundedAfter - $feeRefundedCents));
    }

    public static function netForPayable(string $payableType, ?int $payableId): float
    {
        if (! $payableId || ! SchemaSupport::hasColumn('payments', 'booking_fee')) {
            return 0.0;
        }

        $byStatus = Payment::where('payable_type', $payableType)
            ->where('payable_id', $payableId)
            ->whereIn('status', ['completed', 'refunded'])
            ->groupBy('status')
            ->selectRaw('status, SUM(booking_fee) as fee')
            ->pluck('fee', 'status');

        return max(0, self::toCents($byStatus['completed'] ?? 0) - self::toCents($byStatus['refunded'] ?? 0)) / 100;
    }

    public static function orderLineShareCents(int $orderId): array
    {
        $feeCents = self::toCents(self::netForPayable(Payment::TYPE_TICKET_ORDER, $orderId));

        if ($feeCents <= 0) {
            return [];
        }

        $weights = [];

        foreach (['attraction_purchases' => Payment::TYPE_ATTRACTION_PURCHASE, 'event_purchases' => Payment::TYPE_EVENT_PURCHASE] as $table => $type) {
            foreach (DB::table($table)->where('ticket_order_id', $orderId)->whereNull('deleted_at')->orderBy('id')->get(['id', 'total_amount']) as $line) {
                $weights[$type . ':' . $line->id] = (int) round(((float) $line->total_amount) * 100);
            }
        }

        return DailyReceiptsService::allocateCents($feeCents, $weights);
    }

    public static function attachOrderShares(iterable $purchases, string $payableType): void
    {
        $shares = [];

        foreach ($purchases as $purchase) {
            $orderId = (int) ($purchase->ticket_order_id ?? 0);

            if ($orderId <= 0) {
                continue;
            }

            $shares[$orderId] ??= self::orderLineShareCents($orderId);
            $purchase->setAttribute('order_booking_fee', ($shares[$orderId][$payableType . ':' . $purchase->id] ?? 0) / 100);
        }
    }

    public static function describe(float|string $amount, float|string $fee): string
    {
        $total = '$' . number_format((float) $amount + (float) $fee, 2);

        return (float) $fee > 0
            ? $total . ' (including a $' . number_format((float) $fee, 2) . ' booking fee)'
            : $total;
    }
}
