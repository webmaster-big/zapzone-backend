<?php

namespace App\Services\Accounting;

use App\Models\Payment;
use App\Services\DailyReceiptsService;
use App\Support\BookingFee;
use App\Support\CardBrand;
use App\Support\SchemaSupport;
use Illuminate\Support\Facades\DB;

final class PaymentKindLedger
{
    public const DEPOSIT = 'deposit';

    public const FULL = 'full';

    public const BALANCE = 'balance';

    public static function recordKey(string $payableType, int $id): string
    {
        return $payableType . ':' . $id;
    }

    public function build(array $records): array
    {
        $direct = [];
        $orderIds = [];

        foreach ($records as $record) {
            if (! empty($record['ticket_order_id'])) {
                $orderIds[(int) $record['ticket_order_id']] = true;

                continue;
            }

            $direct[$record['payable_type']][(int) $record['id']] = (float) $record['total'];
        }

        $orderIds = array_keys($orderIds);
        $payables = $direct;

        if ($orderIds !== []) {
            $payables[Payment::TYPE_TICKET_ORDER] = DB::table('ticket_orders')
                ->whereIn('id', $orderIds)
                ->pluck('total_amount', 'id')
                ->map(fn ($total) => (float) $total)
                ->all();
        }

        $orderLines = $this->orderLines($orderIds);
        $rows = $this->paymentRows($payables);
        $payments = [];

        foreach ($rows->groupBy(fn ($row) => $row->payable_type . ':' . $row->payable_id) as $payableKey => $group) {
            [$payableType, $payableId] = explode(':', $payableKey);
            $total = (float) ($payables[$payableType][(int) $payableId] ?? 0);
            $lines = $payableType === Payment::TYPE_TICKET_ORDER
                ? ($orderLines[(int) $payableId] ?? [])
                : [self::recordKey($payableType, (int) $payableId) => 1];

            foreach ($this->classify($group, $total) as $payment) {
                $payment['shares'] = $this->shares($payment, $lines);
                $payments[] = $payment;
            }
        }

        usort($payments, fn ($a, $b) => [$a['paid_at'] ?? '', $a['id']] <=> [$b['paid_at'] ?? '', $b['id']]);

        return $payments;
    }

    private function classify($rows, float $total): array
    {
        $tolerance = (float) config('checkout.total_tolerance', 0.05);
        $reversalsByPayment = [];
        $captures = [];

        foreach ($rows as $row) {
            $reverses = $this->reversedPaymentId($row);

            if ($reverses !== null) {
                $reversalsByPayment[$reverses][] = $row;

                continue;
            }

            if (in_array($row->status, ['completed', 'refunded', 'voided'], true)) {
                $captures[] = $row;
            }
        }

        usort($captures, fn ($a, $b) => [$this->postedAt($a), (int) $a->id] <=> [$this->postedAt($b), (int) $b->id]);

        $priorNetCents = 0;
        $classified = [];

        foreach ($captures as $row) {
            $amountCents = $this->cents($row->amount);
            $feeCents = $this->cents($row->booking_fee ?? 0);
            $reversals = [];

            foreach ($reversalsByPayment[(int) $row->id] ?? [] as $reversal) {
                $reversals[] = [
                    'id' => (int) $reversal->id,
                    'kind' => $reversal->status === 'voided' ? 'void' : 'refund',
                    'at' => $this->iso($reversal->refunded_at ?? $reversal->created_at),
                    'amount_cents' => $this->cents($reversal->amount),
                    'fee_cents' => $this->cents($reversal->booking_fee ?? 0),
                ];
            }

            if ($row->status !== 'completed' && $reversals === []) {
                $reversals[] = [
                    'id' => (int) $row->id,
                    'kind' => $row->status === 'voided' ? 'void' : 'refund',
                    'at' => $this->iso($row->refunded_at ?? $row->created_at),
                    'amount_cents' => $amountCents,
                    'fee_cents' => $feeCents,
                ];
            }

            $reversedCents = array_sum(array_column($reversals, 'amount_cents'));
            $reversedFeeCents = array_sum(array_column($reversals, 'fee_cents'));

            if ($row->status !== 'completed') {
                $reversedCents = max($reversedCents, $amountCents);
                $reversedFeeCents = max($reversedFeeCents, $feeCents);
            }

            $stored = in_array($row->payment_kind ?? null, [self::DEPOSIT, self::FULL, self::BALANCE], true) ? $row->payment_kind : null;
            $kind = $stored ?? ($priorNetCents <= 0
                ? ($amountCents + $this->cents($tolerance) >= $this->cents($total) ? self::FULL : self::DEPOSIT)
                : self::BALANCE);

            $priorNetCents += max(0, $amountCents - $reversedCents);

            $classified[] = [
                'id' => (int) $row->id,
                'payable_type' => $row->payable_type,
                'payable_id' => (int) $row->payable_id,
                'kind' => $kind,
                'paid_at' => $this->iso($row->paid_at ?? $row->created_at),
                'method' => (string) $row->method,
                'channel' => $row->channel ?? null,
                'status' => (string) $row->status,
                'amount_cents' => $amountCents,
                'fee_cents' => $feeCents,
                'reversed_cents' => min($reversedCents, $amountCents),
                'reversed_fee_cents' => min($reversedFeeCents, $feeCents),
                'fee_line_cents' => BookingFee::lineFeeCents($row->booking_fee_lines ?? null),
                'card_label' => CardBrand::label($row->card_type ?? null, $row->card_last_four ?? null),
                'transaction_id' => $row->transaction_id,
                'reversals' => $reversals,
            ];
        }

        return $classified;
    }

    private function shares(array $payment, array $lines): array
    {
        $parts = [
            'amount' => $payment['amount_cents'],
            'fee' => $payment['fee_cents'],
            'reversed' => $payment['reversed_cents'],
            'reversed_fee' => $payment['reversed_fee_cents'],
        ];
        $feeLines = BookingFee::feeWeightsFor($payment['fee_line_cents'] ?? null, $lines);
        $shares = [];

        foreach ($parts as $part => $cents) {
            $weights = in_array($part, ['fee', 'reversed_fee'], true) ? $feeLines : $lines;

            foreach (DailyReceiptsService::allocateCents($cents, $weights) as $lineKey => $share) {
                $shares[$lineKey][$part] = $share;
            }
        }

        return $shares;
    }

    private function orderLines(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }

        $lines = [];

        foreach (['attraction_purchases' => Payment::TYPE_ATTRACTION_PURCHASE, 'event_purchases' => Payment::TYPE_EVENT_PURCHASE] as $table => $type) {
            if (! SchemaSupport::hasColumn($table, 'ticket_order_id')) {
                continue;
            }

            DB::table($table)
                ->whereIn('ticket_order_id', $orderIds)
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->get(['id', 'ticket_order_id', 'total_amount'])
                ->each(function ($line) use (&$lines, $type) {
                    $lines[(int) $line->ticket_order_id][self::recordKey($type, (int) $line->id)] = $this->cents($line->total_amount);
                });
        }

        return $lines;
    }

    private function paymentRows(array $payables)
    {
        $columns = ['id', 'payable_type', 'payable_id', 'amount', 'status', 'method', 'transaction_id', 'paid_at', 'refunded_at', 'created_at', 'card_type', 'card_last_four'];
        $columns[] = SchemaSupport::hasColumn('payments', 'booking_fee') ? 'booking_fee' : DB::raw('0 as booking_fee');
        $columns[] = SchemaSupport::hasColumn('payments', 'booking_fee_lines') ? 'booking_fee_lines' : DB::raw('NULL as booking_fee_lines');
        $columns[] = SchemaSupport::hasColumn('payments', 'channel') ? 'channel' : DB::raw('NULL as channel');
        $columns[] = SchemaSupport::hasColumn('payments', 'payment_kind') ? 'payment_kind' : DB::raw('NULL as payment_kind');
        $columns[] = SchemaSupport::hasColumn('payments', 'reverses_payment_id') ? 'reverses_payment_id' : DB::raw('NULL as reverses_payment_id');
        $columns[] = DB::raw("LEFT(COALESCE(notes, ''), 40) as notes_head");

        $payables = array_filter($payables, fn ($ids) => $ids !== []);

        if ($payables === []) {
            return collect();
        }

        return DB::table('payments')
            ->whereNull('deleted_at')
            ->whereIn('status', ['completed', 'refunded', 'voided'])
            ->where(function ($query) use ($payables) {
                foreach ($payables as $type => $ids) {
                    $query->orWhere(fn ($inner) => $inner->where('payable_type', $type)->whereIn('payable_id', array_keys($ids)));
                }
            })
            ->orderBy('id')
            ->get($columns);
    }

    private function reversedPaymentId(object $row): ?int
    {
        if (! in_array($row->status, ['refunded', 'voided'], true)) {
            return null;
        }

        if (! empty($row->reverses_payment_id)) {
            return (int) $row->reverses_payment_id;
        }

        if (preg_match('/^(?:Refund from|Void of) Payment #(\d+)/', (string) $row->notes_head, $match)) {
            return (int) $match[1];
        }

        return null;
    }

    private function postedAt(object $row): string
    {
        return (string) ($row->paid_at ?? $row->created_at ?? '');
    }

    private function cents(mixed $amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    private function iso(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return \Carbon\Carbon::parse($value, \App\Support\DateRange::storageTimezone())->toIso8601String();
    }
}
