<?php

namespace App\Support;

use App\Models\FeeSupport;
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

    public static function cents(int $baseCents, string|float $percent): int
    {
        $basisPoints = (int) round(((float) $percent) * 100);

        if ($baseCents <= 0 || $basisPoints <= 0) {
            return 0;
        }

        return intdiv($baseCents * $basisPoints + 5000, 10000);
    }

    public static function ratesFor(string $entityType, ?int $entityId, ?int $locationId): array
    {
        if (! $entityId) {
            return [];
        }

        return FeeSupport::paymentFeesFor($entityType, $entityId, $locationId)
            ->map(fn (FeeSupport $fee) => [
                'fee_support_id' => (int) $fee->id,
                'fee_name' => (string) $fee->fee_name,
                'percent' => number_format(min(self::MAX_PERCENT, max(0, (float) $fee->fee_amount)), 2, '.', ''),
            ])
            ->values()
            ->all();
    }

    public static function linesForPayable(string $payableType, $payable): array
    {
        if (! $payable) {
            return [];
        }

        if ($payableType === Payment::TYPE_TICKET_ORDER) {
            return self::orderLines($payable);
        }

        $rates = match ($payableType) {
            Payment::TYPE_BOOKING => self::ratesFor(FeeSupport::ENTITY_PACKAGE, $payable->package_id, $payable->location_id),
            Payment::TYPE_ATTRACTION_PURCHASE => self::ratesFor(FeeSupport::ENTITY_ATTRACTION, $payable->attraction_id, $payable->attraction?->location_id),
            Payment::TYPE_EVENT_PURCHASE => self::ratesFor(FeeSupport::ENTITY_EVENT, $payable->event_id, $payable->location_id),
            default => null,
        };

        if ($rates === null) {
            return [];
        }

        return [[
            'weight_cents' => self::preFeeTotalCents($payable->total_amount, $payable->applied_fees ?? null),
            'rates' => $rates,
        ]];
    }

    private static function orderLines($order): array
    {
        $lines = [];
        $tables = [
            'attraction_purchases' => ['attraction_id', FeeSupport::ENTITY_ATTRACTION, Payment::TYPE_ATTRACTION_PURCHASE],
            'event_purchases' => ['event_id', FeeSupport::ENTITY_EVENT, Payment::TYPE_EVENT_PURCHASE],
        ];

        foreach ($tables as $table => [$entityColumn, $entityType, $payableType]) {
            $rows = DB::table($table)
                ->where('ticket_order_id', $order->id)
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->get(['id', $entityColumn, 'total_amount', 'applied_fees']);

            foreach ($rows as $row) {
                $lines[] = [
                    'key' => $payableType . ':' . $row->id,
                    'weight_cents' => self::preFeeTotalCents($row->total_amount, $row->applied_fees),
                    'rates' => self::ratesFor($entityType, $row->{$entityColumn}, $order->location_id),
                ];
            }
        }

        return $lines;
    }

    public static function compute(array $lines, int $amountCents, int $preFeeTotalCents, int $settledCents): array
    {
        $lines = array_values($lines);
        $base = self::baseCents($amountCents, $preFeeTotalCents, $settledCents);
        $hasRate = false;

        foreach ($lines as $line) {
            if (! empty($line['rates'])) {
                $hasRate = true;
                break;
            }
        }

        if ($base <= 0 || ! $hasRate) {
            return ['total_cents' => 0, 'fees' => []];
        }

        $shares = count($lines) === 1
            ? [$base]
            : DailyReceiptsService::allocateCents($base, array_map(fn (array $line) => (int) ($line['weight_cents'] ?? 0), $lines));

        $groups = [];

        foreach ($lines as $index => $line) {
            $seen = [];
            $lineKey = isset($line['key']) ? (string) $line['key'] : null;

            foreach ((array) ($line['rates'] ?? []) as $rate) {
                $basisPoints = (int) round(((float) $rate['percent']) * 100);
                $key = mb_strtolower(trim((string) $rate['fee_name'])) . '|' . $basisPoints;

                if (isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
                $feeId = (int) $rate['fee_support_id'];

                if (! isset($groups[$key])) {
                    $groups[$key] = [
                        'fee_support_id' => $feeId,
                        'fee_name' => (string) $rate['fee_name'],
                        'percent' => (string) $rate['percent'],
                        'numerator' => 0,
                        'by_line' => [],
                    ];
                } elseif ($feeId < $groups[$key]['fee_support_id']) {
                    $groups[$key]['fee_support_id'] = $feeId;
                    $groups[$key]['fee_name'] = (string) $rate['fee_name'];
                }

                $groups[$key]['numerator'] += $shares[$index] * $basisPoints;

                if ($lineKey !== null) {
                    $groups[$key]['by_line'][$lineKey] = ($groups[$key]['by_line'][$lineKey] ?? 0) + $shares[$index] * $basisPoints;
                }
            }
        }

        usort($groups, fn (array $a, array $b) => $a['fee_support_id'] <=> $b['fee_support_id']);

        $fees = [];

        foreach ($groups as $group) {
            $feeCents = intdiv($group['numerator'] + 5000, 10000);

            if ($feeCents > 0) {
                $fee = [
                    'fee_support_id' => $group['fee_support_id'],
                    'fee_name' => $group['fee_name'],
                    'percent' => $group['percent'],
                    'amount_cents' => $feeCents,
                ];

                if (array_sum($group['by_line']) === $group['numerator']) {
                    $fee['by_line_cents'] = DailyReceiptsService::allocateCents($feeCents, array_filter($group['by_line'], fn (int $numerator) => $numerator > 0));
                }

                $fees[] = $fee;
            }
        }

        return ['total_cents' => array_sum(array_column($fees, 'amount_cents')), 'fees' => $fees];
    }

    public static function forPayable(string $payableType, $payable, int $amountCents, int $settledCents): array
    {
        if (! $payable) {
            return ['total_cents' => 0, 'fees' => []];
        }

        return self::compute(
            self::linesForPayable($payableType, $payable),
            $amountCents,
            self::preFeeTotalCents($payable->total_amount, $payable->applied_fees ?? null),
            $settledCents
        );
    }

    public static function chargedLines(array $fees, int $chargedCents): array
    {
        $fees = array_values($fees);
        $over = array_sum(array_column($fees, 'amount_cents')) - max(0, $chargedCents);

        for ($index = count($fees) - 1; $index >= 0 && $over > 0; $index--) {
            $taken = min($over, (int) $fees[$index]['amount_cents']);
            $fees[$index]['amount_cents'] -= $taken;
            $over -= $taken;

            foreach (array_reverse(array_keys((array) ($fees[$index]['by_line_cents'] ?? []))) as $lineKey) {
                $lineTaken = min($taken, max(0, (int) $fees[$index]['by_line_cents'][$lineKey]));
                $fees[$index]['by_line_cents'][$lineKey] -= $lineTaken;
                $taken -= $lineTaken;
            }
        }

        $lines = [];

        foreach ($fees as $fee) {
            if ($fee['amount_cents'] > 0) {
                $line = [
                    'fee_support_id' => (int) $fee['fee_support_id'],
                    'fee_name' => (string) $fee['fee_name'],
                    'percent' => (string) $fee['percent'],
                    'amount' => $fee['amount_cents'] / 100,
                ];
                $byLine = array_filter((array) ($fee['by_line_cents'] ?? []), fn ($cents) => (int) $cents > 0);

                if ($byLine !== []) {
                    $line['by_line'] = array_map(fn ($cents) => (int) $cents / 100, $byLine);
                }

                $lines[] = $line;
            }
        }

        return $lines;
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

        $lineTotals = self::orderLineTotalCents([$orderId])[$orderId] ?? [];

        return DailyReceiptsService::allocateCents($feeCents, self::feeWeightsFor(self::orderFeeWeights([$orderId])[$orderId] ?? null, $lineTotals));
    }

    public static function lineFeeCents(array|string|null $bookingFeeLines): ?array
    {
        if (is_string($bookingFeeLines)) {
            $bookingFeeLines = json_decode($bookingFeeLines, true);
        }

        $cents = [];

        foreach (is_array($bookingFeeLines) ? $bookingFeeLines : [] as $line) {
            if (! is_array($line) || ! is_array($line['by_line'] ?? null)) {
                continue;
            }

            foreach ($line['by_line'] as $key => $amount) {
                $cents[$key] = ($cents[$key] ?? 0) + self::toCents($amount);
            }
        }

        return $cents === [] ? null : $cents;
    }

    public static function orderFeeWeights(array $orderIds): array
    {
        $orderIds = array_values(array_unique(array_map('intval', $orderIds)));

        if ($orderIds === [] || ! SchemaSupport::hasColumn('payments', 'booking_fee')) {
            return [];
        }

        $payments = DB::table('payments')
            ->where('payable_type', Payment::TYPE_TICKET_ORDER)
            ->whereIn('payable_id', $orderIds)
            ->where('status', 'completed')
            ->where('booking_fee', '>', 0)
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->get([
                'payable_id',
                'booking_fee',
                SchemaSupport::hasColumn('payments', 'booking_fee_lines') ? 'booking_fee_lines' : DB::raw('NULL as booking_fee_lines'),
            ]);

        $weights = [];
        $unsplitCents = [];

        foreach ($payments as $payment) {
            $orderId = (int) $payment->payable_id;
            $cents = self::lineFeeCents($payment->booking_fee_lines);

            if ($cents === null) {
                $unsplitCents[$orderId] = ($unsplitCents[$orderId] ?? 0) + self::toCents($payment->booking_fee);

                continue;
            }

            foreach ($cents as $key => $share) {
                $weights[$orderId][$key] = ($weights[$orderId][$key] ?? 0) + $share;
            }
        }

        $lineTotals = $unsplitCents === [] ? [] : self::orderLineTotalCents(array_keys($unsplitCents));

        foreach ($unsplitCents as $orderId => $feeCents) {
            foreach (DailyReceiptsService::allocateCents($feeCents, $lineTotals[$orderId] ?? []) as $key => $share) {
                $weights[$orderId][$key] = ($weights[$orderId][$key] ?? 0) + $share;
            }
        }

        return $weights;
    }

    public static function feeWeightsFor(?array $feeCents, array $lineWeights): array
    {
        $weights = [];

        foreach (array_keys($lineWeights) as $key) {
            $weights[$key] = max(0, (int) ($feeCents[$key] ?? 0));
        }

        return array_sum($weights) > 0 ? $weights : $lineWeights;
    }

    private static function orderLineTotalCents(array $orderIds): array
    {
        $totals = [];

        foreach (['attraction_purchases' => Payment::TYPE_ATTRACTION_PURCHASE, 'event_purchases' => Payment::TYPE_EVENT_PURCHASE] as $table => $type) {
            foreach (DB::table($table)->whereIn('ticket_order_id', $orderIds)->whereNull('deleted_at')->orderBy('id')->get(['id', 'ticket_order_id', 'total_amount']) as $line) {
                $totals[(int) $line->ticket_order_id][$type . ':' . $line->id] = (int) round(((float) $line->total_amount) * 100);
            }
        }

        return $totals;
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
