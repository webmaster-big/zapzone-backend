<?php

namespace App\Services;

use App\Services\Accounting\PaymentKindLedger;
use App\Support\BookingFee;
use App\Support\VenueCategory;
use App\Support\SchemaSupport;

use App\Models\Booking;
use App\Models\Location;
use App\Models\Payment;
use App\Support\DateRange;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AccountingReportService
{
    const CATEGORY_PARTIES = 'Parties';
    const CATEGORY_ATTRACTIONS = 'Attractions';
    const CATEGORY_EVENTS = 'Events';
    const CATEGORY_ADDONS = 'Add-ons';

    private ?array $feeChargeTypes = null;

    private ?array $feeChargeTypesByName = null;

    public function buildReportData(array $locationIds, Carbon $startDate, Carbon $endDate, string $viewMode, array $filters = [], ?array $records = null, ?array $ledger = null): array
    {
        $partiesData = $this->getPartiesData($locationIds, $startDate, $endDate, $viewMode, $filters);
        $attractionsData = $this->getAttractionsData($locationIds, $startDate, $endDate, $viewMode, $filters);
        $eventsData = $this->getEventsData($locationIds, $startDate, $endDate, $viewMode, $filters);

        $categories = [
            $partiesData,
            $attractionsData,
            $eventsData,
        ];

        if ($filters['include_addons_breakdown'] ?? true) {
            $addOnsData = $this->getAddOnsData($locationIds, $startDate, $endDate, $viewMode, $filters);
            $categories[] = $addOnsData;
        }

        $summaryCategories = array_filter($categories, fn($cat) => $cat['name'] !== self::CATEGORY_ADDONS);
        $summary = $this->calculateOverallSummary($summaryCategories);
        $summary['discount_by_source'] = $this->getDiscountBySource($locationIds, $startDate, $endDate, $viewMode, $filters);

        $records ??= $this->windowRecords($locationIds, $startDate, $endDate, $viewMode, $filters);
        $ledger ??= $this->paymentLedger($records);
        $summary = array_merge($summary, $ledger['summary']);

        return [
            'summary' => $summary,
            'categories' => $categories,
            'category_cards' => $this->categoryCards($locationIds, $records, $ledger, $filters),
            'note' => 'Add-ons are shown for visibility but their revenue is already included in Parties/Attractions/Events totals.',
        ];
    }

    public function windowRecords(array $locationIds, Carbon $startDate, Carbon $endDate, string $viewMode, array $filters = []): array
    {
        $records = [];
        $orderColumn = fn (string $table) => SchemaSupport::hasColumn($table, 'ticket_order_id') ? "{$table}.ticket_order_id" : DB::raw('NULL as ticket_order_id');
        $referenceColumn = fn (string $table) => SchemaSupport::hasColumn($table, 'reference_number') ? "{$table}.reference_number" : DB::raw('NULL as reference_number');

        $bookings = $this->partiesQuery($locationIds, $startDate, $endDate, $viewMode, $filters)->select(
            'bookings.id',
            'bookings.reference_number',
            'bookings.booking_date as visit_date',
            'bookings.created_at',
            DB::raw($this->bookingCategorySql() . ' as sub_category'),
            DB::raw("COALESCE(packages.name, 'Custom Package') as item_name"),
            'bookings.total_amount',
            'bookings.amount_paid',
            'bookings.discount_amount',
            'bookings.applied_fees',
            'bookings.payment_method'
        )->get();

        foreach ($bookings as $row) {
            $records[] = $this->windowRecord(Payment::TYPE_BOOKING, $row, 1, null, $viewMode);
        }

        $attractionPurchases = $this->attractionsQuery($locationIds, $startDate, $endDate, $viewMode, $filters)->select(
            'attraction_purchases.id',
            $referenceColumn('attraction_purchases'),
            DB::raw('DATE(COALESCE(attraction_purchases.scheduled_date, attraction_purchases.purchase_date)) as visit_date'),
            'attraction_purchases.created_at',
            'attractions.category as sub_category',
            'attractions.name as item_name',
            'attraction_purchases.quantity',
            'attraction_purchases.total_amount',
            'attraction_purchases.amount_paid',
            'attraction_purchases.discount_amount',
            'attraction_purchases.applied_fees',
            'attraction_purchases.payment_method',
            $orderColumn('attraction_purchases')
        )->get();

        foreach ($attractionPurchases as $row) {
            $records[] = $this->windowRecord(Payment::TYPE_ATTRACTION_PURCHASE, $row, (int) ($row->quantity ?? 1), null, $viewMode);
        }

        $eventPurchases = $this->eventsQuery($locationIds, $startDate, $endDate, $viewMode, $filters)->select(
            'event_purchases.id',
            $referenceColumn('event_purchases'),
            'event_purchases.purchase_date as visit_date',
            'event_purchases.created_at',
            'events.name as item_name',
            'event_purchases.quantity',
            'event_purchases.total_amount',
            'event_purchases.amount_paid',
            'event_purchases.discount_amount',
            'event_purchases.applied_fees',
            'event_purchases.payment_method',
            $orderColumn('event_purchases')
        )->get();

        foreach ($eventPurchases as $row) {
            $records[] = $this->windowRecord(Payment::TYPE_EVENT_PURCHASE, $row, (int) ($row->quantity ?? 1), self::CATEGORY_EVENTS, $viewMode);
        }

        return $records;
    }

    private function windowRecord(string $payableType, object $row, int $quantity, ?string $category, string $viewMode): array
    {
        $tax = 0.0;
        $fees = 0.0;

        foreach ($this->ensureArray($row->applied_fees) as $fee) {
            $value = (float) ($fee['fee_amount'] ?? 0);

            if ($this->isTaxCharge(is_array($fee) ? $fee : [])) {
                $tax += $value;
            } else {
                $fees += $value;
            }
        }

        $date = $viewMode === 'booked_on'
            ? ($row->created_at ? Carbon::parse($row->created_at, DateRange::storageTimezone())->setTimezone(DateRange::businessTimezone())->toDateString() : null)
            : ($row->visit_date ? Carbon::parse($row->visit_date)->toDateString() : null);

        return [
            'payable_type' => $payableType,
            'id' => (int) $row->id,
            'reference' => $row->reference_number ?? null,
            'name' => (string) ($row->item_name ?? ''),
            'category' => $category ?? (VenueCategory::normalize($row->sub_category ?? null) ?: 'Uncategorized'),
            'date' => $date,
            'quantity' => $quantity,
            'total' => (float) ($row->total_amount ?? 0),
            'amount_paid' => (float) ($row->amount_paid ?? 0),
            'discount' => (float) ($row->discount_amount ?? 0),
            'tax' => round($tax, 2),
            'customer_fees' => round($fees, 2),
            'payment_method' => $row->payment_method ?? null,
            'ticket_order_id' => ! empty($row->ticket_order_id) ? (int) $row->ticket_order_id : null,
        ];
    }

    public function paymentLedger(array $records): array
    {
        $payments = app(PaymentKindLedger::class)->build($records);
        $inReport = [];

        foreach ($records as $record) {
            $inReport[PaymentKindLedger::recordKey($record['payable_type'], $record['id'])] = true;
        }

        $kinds = [PaymentKindLedger::DEPOSIT => 0, PaymentKindLedger::FULL => 0, PaymentKindLedger::BALANCE => 0];
        $recordFees = [];
        $recordNet = [];
        $recordPayments = [];
        $counted = [];

        foreach ($payments as $payment) {
            foreach ($payment['shares'] as $key => $share) {
                if (! isset($inReport[$key])) {
                    continue;
                }

                $net = ($share['amount'] ?? 0) - ($share['reversed'] ?? 0);
                $kinds[$payment['kind']] += $net;
                $recordNet[$key] = ($recordNet[$key] ?? 0) + $net;
                $recordFees[$key] = ($recordFees[$key] ?? 0) + ($share['fee'] ?? 0) - ($share['reversed_fee'] ?? 0);
                $recordPayments[$key][$payment['id']] = true;
                $counted[$payment['id']] = true;
            }
        }

        $paidCents = 0;

        foreach ($records as $record) {
            $paidCents += (int) round($record['amount_paid'] * 100);
        }

        $feeCents = array_sum($recordFees);
        $kindCents = array_sum($kinds);

        return [
            'payments' => $payments,
            'record_fees' => $recordFees,
            'record_net' => $recordNet,
            'record_payments' => $recordPayments,
            'summary' => [
                'collected' => ($paidCents + $feeCents) / 100,
                'booking_fee' => $feeCents / 100,
                'deposits' => $kinds[PaymentKindLedger::DEPOSIT] / 100,
                'full_payments' => $kinds[PaymentKindLedger::FULL] / 100,
                'balance_payments' => $kinds[PaymentKindLedger::BALANCE] / 100,
                'unlinked_paid' => ($paidCents - $kindCents) / 100,
                'payment_count' => count($counted),
            ],
        ];
    }

    private function categoryCards(array $locationIds, array $records, array $ledger, array $filters): array
    {
        $cards = [];

        foreach ($records as $record) {
            $key = PaymentKindLedger::recordKey($record['payable_type'], $record['id']);
            $name = $record['category'];
            $cards[$name] ??= ['collected' => 0, 'booking_fee' => 0, 'records' => 0, 'payments' => []];
            $fee = $ledger['record_fees'][$key] ?? 0;
            $cards[$name]['collected'] += (int) round($record['amount_paid'] * 100) + $fee;
            $cards[$name]['booking_fee'] += $fee;
            $cards[$name]['records']++;
            $cards[$name]['payments'] += $ledger['record_payments'][$key] ?? [];
        }

        $names = array_keys($cards);

        if (empty($filters['category_filter'])) {
            $names = array_merge($names, $this->configuredCategories($locationIds));
        }

        $names = array_values(array_unique($names));
        usort($names, fn ($a, $b) => [$a === 'Uncategorized', mb_strtolower($a)] <=> [$b === 'Uncategorized', mb_strtolower($b)]);

        return array_map(fn (string $name) => [
            'key' => 'category:' . $name,
            'name' => $name,
            'collected' => ($cards[$name]['collected'] ?? 0) / 100,
            'booking_fee' => ($cards[$name]['booking_fee'] ?? 0) / 100,
            'records' => $cards[$name]['records'] ?? 0,
            'payment_count' => count($cards[$name]['payments'] ?? []),
        ], $names);
    }

    private function configuredCategories(array $locationIds): array
    {
        $names = DB::table('packages')
            ->whereIn('location_id', $locationIds)
            ->where('is_active', true)
            ->when(SchemaSupport::hasColumn('packages', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
            ->selectRaw('DISTINCT ' . $this->escapeRoomCategorySql("COALESCE(NULLIF(packages.display_label, ''), packages.category)") . ' as name')
            ->pluck('name')
            ->all();

        $names = array_merge($names, DB::table('attractions')
            ->whereIn('location_id', $locationIds)
            ->where('is_active', true)
            ->when(SchemaSupport::hasColumn('attractions', 'deleted_at'), fn ($q) => $q->whereNull('deleted_at'))
            ->distinct()
            ->pluck('category')
            ->all());

        if (SchemaSupport::hasTable('events') && DB::table('events')->whereIn('location_id', $locationIds)->where('is_active', true)->whereNull('deleted_at')->exists()) {
            $names[] = self::CATEGORY_EVENTS;
        }

        return array_values(array_unique(array_filter(array_map(fn ($name) => VenueCategory::normalize((string) $name), $names))));
    }

    private const RAGE_ROOM_SPELLINGS = ['rage room', 'rage rooms', 'rageroom', 'ragerooms', 'rage-room', 'rage-rooms', 'smash room', 'smash rooms', 'smashroom', 'smashrooms', 'smash-room', 'smash-rooms'];

    private function bookingCategorySql(): string
    {
        return $this->escapeRoomCategorySql(
            "COALESCE(NULLIF(packages.display_label, ''), packages.category, bookings.custom_package_category)"
        );
    }

    private function escapeRoomCategorySql(string $namedExpression): string
    {
        if (! SchemaSupport::hasColumn('packages', 'is_escape_room')) {
            return $namedExpression;
        }

        $pdo = DB::getPdo();
        $escapeRoom = $pdo->quote((string) config('venue_categories.canonical.escape_room', 'Escape Room'));
        $rage = implode(', ', array_map(fn (string $spelling) => $pdo->quote($spelling), self::RAGE_ROOM_SPELLINGS));

        return "CASE WHEN packages.is_escape_room = 1 AND LOWER(TRIM(COALESCE(packages.category, ''))) NOT IN ({$rage}) AND LOWER(TRIM(COALESCE(packages.display_label, ''))) NOT IN ({$rage}) THEN {$escapeRoom} ELSE {$namedExpression} END";
    }

    private function excludesEvents(array $filters): bool
    {
        return ! empty($filters['category_filter'])
            && ! in_array(mb_strtolower(self::CATEGORY_EVENTS), VenueCategory::matchValues($filters['category_filter']), true);
    }

    public function cardDetail(string $card, array $locationIds, Carbon $startDate, Carbon $endDate, string $viewMode, array $filters = []): array
    {
        $records = $this->windowRecords($locationIds, $startDate, $endDate, $viewMode, $filters);
        $ledger = $this->paymentLedger($records);
        $category = str_starts_with($card, 'category:') ? substr($card, 9) : null;

        $selected = $category === null ? $records : array_values(array_filter($records, fn ($record) => $record['category'] === $category));
        $selectedKeys = [];
        $recordsByKey = [];

        foreach ($selected as $record) {
            $key = PaymentKindLedger::recordKey($record['payable_type'], $record['id']);
            $selectedKeys[$key] = true;
            $recordsByKey[$key] = $record;
        }

        $accepts = match ($card) {
            'deposits' => fn (array $payment) => $payment['kind'] === PaymentKindLedger::DEPOSIT,
            'booking_fee' => fn (array $payment) => $payment['fee_cents'] > 0,
            'collected_via_gateway', 'collected_via_gateway_net' => fn (array $payment) => $payment['method'] === 'authorize.net',
            default => fn (array $payment) => true,
        };
        $gatewayCard = in_array($card, ['collected_via_gateway', 'collected_via_gateway_net'], true);

        $payments = [];
        $touched = [];
        $gatewayBase = [];
        $totals = ['deposits' => 0, 'full_payments' => 0, 'balance_payments' => 0, 'fee' => 0, 'reversed_fee' => 0, 'reversals' => 0];
        $orderIds = array_values(array_unique(array_map(
            fn (array $payment) => $payment['payable_id'],
            array_filter($ledger['payments'], fn (array $payment) => $payment['payable_type'] === Payment::TYPE_TICKET_ORDER)
        )));
        $orderReferences = $orderIds === [] ? [] : DB::table('ticket_orders')->whereIn('id', $orderIds)->pluck('reference_number', 'id')->all();
        $kindTotal = [PaymentKindLedger::DEPOSIT => 'deposits', PaymentKindLedger::FULL => 'full_payments', PaymentKindLedger::BALANCE => 'balance_payments'];

        foreach ($ledger['payments'] as $payment) {
            if (! $accepts($payment)) {
                continue;
            }

            $shares = array_intersect_key($payment['shares'], $selectedKeys);

            if ($gatewayCard) {
                $shares = array_filter($shares, fn ($share, $key) => ($recordsByKey[$key]['payment_method'] ?? null) !== 'in-store', ARRAY_FILTER_USE_BOTH);
            }

            if ($shares === []) {
                continue;
            }

            $amount = array_sum(array_column($shares, 'amount'));
            $fee = array_sum(array_column($shares, 'fee'));
            $reversed = array_sum(array_column($shares, 'reversed'));
            $reversedFee = array_sum(array_column($shares, 'reversed_fee'));

            $totals[$kindTotal[$payment['kind']]] += $amount - $reversed;
            $totals['fee'] += $fee;
            $totals['reversed_fee'] += $reversedFee;
            $totals['reversals'] += $reversed + $reversedFee;
            $touched += array_fill_keys(array_keys($shares), true);

            if ($card === 'collected_via_gateway_net') {
                foreach ($shares as $key => $share) {
                    $gatewayBase[$key] = ($gatewayBase[$key] ?? 0) + $share['amount'] - $share['reversed'];
                }
            }

            $categories = array_values(array_unique(array_map(fn ($key) => $recordsByKey[$key]['category'] ?? null, array_keys($shares))));

            $payments[] = [
                'id' => $payment['id'],
                'payable_type' => $payment['payable_type'],
                'payable_id' => $payment['payable_id'],
                'reference' => $payment['payable_type'] === Payment::TYPE_TICKET_ORDER
                    ? ($orderReferences[$payment['payable_id']] ?? null)
                    : ($recordsByKey[array_key_first($shares)]['reference'] ?? null),
                'category' => count($categories) === 1 ? $categories[0] : null,
                'kind' => $payment['kind'],
                'paid_at' => $payment['paid_at'],
                'method' => $payment['method'],
                'channel' => $payment['channel'],
                'status' => $payment['status'],
                'amount' => $payment['amount_cents'] / 100,
                'booking_fee' => $payment['fee_cents'] / 100,
                'in_report_amount' => $amount / 100,
                'in_report_fee' => $fee / 100,
                'card_label' => $payment['card_label'],
                'transaction_id' => $payment['transaction_id'],
                'reversals' => array_map(fn (array $reversal) => [
                    'id' => $reversal['id'],
                    'kind' => $reversal['kind'],
                    'at' => $reversal['at'],
                    'amount' => $reversal['amount_cents'] / 100,
                    'booking_fee' => $reversal['fee_cents'] / 100,
                ], $payment['reversals']),
            ];
        }

        $paymentScoped = in_array($card, ['deposits', 'booking_fee', 'collected_via_gateway', 'collected_via_gateway_net'], true);
        $detailRecords = $paymentScoped ? array_values(array_filter($selected, fn ($record) => isset($touched[PaymentKindLedger::recordKey($record['payable_type'], $record['id'])]))) : $selected;

        $paidCents = 0;
        $recordFeeCents = 0;
        $recordNetCents = 0;
        $rows = [];

        foreach ($detailRecords as $record) {
            $key = PaymentKindLedger::recordKey($record['payable_type'], $record['id']);
            $fee = $ledger['record_fees'][$key] ?? 0;
            $paid = (int) round($record['amount_paid'] * 100);
            $paidCents += $paid;
            $recordFeeCents += $fee;
            $recordNetCents += $ledger['record_net'][$key] ?? 0;

            $rows[] = [
                'payable_type' => $record['payable_type'],
                'id' => $record['id'],
                'reference' => $record['reference'],
                'name' => $record['name'],
                'category' => $record['category'],
                'date' => $record['date'],
                'quantity' => $record['quantity'],
                'total_billed' => $record['total'],
                'discount' => $record['discount'],
                'tax' => $record['tax'],
                'customer_fees' => $record['customer_fees'],
                'amount_paid' => $record['amount_paid'],
                'booking_fee' => $fee / 100,
                'collected' => ($paid + $fee) / 100,
                'balance' => round($record['total'] - $record['amount_paid'], 2),
            ];
        }

        $gatewayDeductionCents = 0.0;

        if ($card === 'collected_via_gateway_net') {
            foreach ($detailRecords as $record) {
                $base = ($gatewayBase[PaymentKindLedger::recordKey($record['payable_type'], $record['id'])] ?? 0) / 100;
                $paid = (float) $record['amount_paid'];

                if ($base > 0 && $paid > 0) {
                    $gatewayDeductionCents += ((float) $record['customer_fees'] + (float) $record['tax']) * min($base / $paid, 1.0) * 100;
                }
            }
        }

        if ($category !== null) {
            $value = (float) (collect($this->categoryCards($locationIds, $records, $ledger, $filters))->firstWhere('key', $card)['collected'] ?? 0);
        } elseif (array_key_exists($card, $ledger['summary'])) {
            $value = (float) $ledger['summary'][$card];
        } else {
            $summary = $this->buildReportData($locationIds, $startDate, $endDate, $viewMode, array_merge($filters, ['include_addons_breakdown' => false]), $records, $ledger)['summary'];
            $value = (float) ($summary[$card] ?? 0);
        }
        $labels = [
            'quantity_sold' => 'Qty Sold',
            'discount_amount' => 'Discounts',
            'tax_amount' => 'Tax Charged',
            'total_billed' => 'Total Billed',
            'collected' => 'Collected',
            'booking_fee' => 'Booking Fee',
            'deposits' => 'Deposits',
            'collected_via_gateway' => 'Authorize Payment',
            'collected_via_gateway_net' => 'Gateway Net',
        ];

        return [
            'card' => $card,
            'label' => $category ?? ($labels[$card] ?? $card),
            'value' => $value,
            'totals' => [
                'payment_count' => count($payments),
                'deposits' => $totals['deposits'] / 100,
                'full_payments' => $totals['full_payments'] / 100,
                'balance_payments' => $totals['balance_payments'] / 100,
                'booking_fee' => ($totals['fee'] - $totals['reversed_fee']) / 100,
                'booking_fee_charged' => $totals['fee'] / 100,
                'booking_fee_refunded' => $totals['reversed_fee'] / 100,
                'reversals' => $totals['reversals'] / 100,
                'collected' => ($paidCents + $recordFeeCents) / 100,
                'unlinked_paid' => ($paidCents - $recordNetCents) / 100,
            ] + ($card === 'collected_via_gateway_net' ? ['gateway_deductions' => round($gatewayDeductionCents) / 100] : []),
            'payments' => $payments,
            'records' => $rows,
        ];
    }


    private function getDiscountBySource(array $locationIds, Carbon $startDate, Carbon $endDate, string $viewMode, array $filters = []): array
    {
        $totals = ['special_pricing' => 0.0, 'membership' => 0.0, 'promo' => 0.0, 'gift_card' => 0.0, 'other' => 0.0];

        $paymentStatus = isset($filters['payment_status']) && $filters['payment_status'] !== 'all' ? $filters['payment_status'] : null;
        $wantedCategories = ! empty($filters['category_filter']) ? VenueCategory::matchValues($filters['category_filter']) : null;

        $bookings = DB::table('bookings')
            ->leftJoin('packages', 'bookings.package_id', '=', 'packages.id')
            ->where(fn($q) => $q->whereNotNull('packages.id')->orWhere('bookings.is_custom_package', true))
            ->whereIn('bookings.location_id', $locationIds)
            ->whereNotIn('bookings.status', ['cancelled'])
            ->whereNull('bookings.deleted_at')
            ->when(
                $viewMode === 'booked_on',
                fn($q) => $q->where('bookings.created_at', '>=', DateRange::startOfDay($startDate->toDateString()))->where('bookings.created_at', '<=', DateRange::endOfDay($endDate->toDateString())),
                fn($q) => $q->whereDate('bookings.booking_date', '>=', $startDate->toDateString())->whereDate('bookings.booking_date', '<=', $endDate->toDateString())
            )
            ->when($paymentStatus, fn($q) => $q->where('bookings.payment_status', $paymentStatus))
            ->when($wantedCategories, fn($q) => $q->whereRaw(
                'LOWER(' . $this->bookingCategorySql() . ') IN (' . implode(',', array_fill(0, count($wantedCategories), '?')) . ')',
                $wantedCategories
            ))
            ->select('bookings.discount_amount', 'bookings.applied_discounts')
            ->get();
        $this->accumulateDiscountSources($bookings, $totals);

        $attractionPurchases = DB::table('attraction_purchases')
            ->join('attractions', 'attraction_purchases.attraction_id', '=', 'attractions.id')
            ->whereIn('attractions.location_id', $locationIds)
            ->whereNotIn('attraction_purchases.status', ['cancelled', 'refunded'])
            ->whereNull('attraction_purchases.deleted_at')
            ->when(
                $viewMode === 'booked_on',
                fn($q) => $q->where('attraction_purchases.created_at', '>=', DateRange::startOfDay($startDate->toDateString()))->where('attraction_purchases.created_at', '<=', DateRange::endOfDay($endDate->toDateString())),
                fn($q) => $q->whereRaw('DATE(COALESCE(attraction_purchases.scheduled_date, attraction_purchases.purchase_date)) BETWEEN ? AND ?', [$startDate->toDateString(), $endDate->toDateString()])
            )
            ->when($wantedCategories, fn($q) => $q->whereIn(DB::raw('LOWER(attractions.category)'), $wantedCategories))
            ->select('attraction_purchases.discount_amount', 'attraction_purchases.applied_discounts')
            ->get();
        $this->accumulateDiscountSources($attractionPurchases, $totals);

        $eventPurchases = DB::table('event_purchases')
            ->whereIn('location_id', $locationIds)
            ->whereNotIn('status', ['cancelled', 'refunded'])
            ->whereNull('deleted_at')
            ->when(
                $viewMode === 'booked_on',
                fn($q) => $q->where('created_at', '>=', DateRange::startOfDay($startDate->toDateString()))->where('created_at', '<=', DateRange::endOfDay($endDate->toDateString())),
                fn($q) => $q->whereDate('purchase_date', '>=', $startDate->toDateString())->whereDate('purchase_date', '<=', $endDate->toDateString())
            )
            ->when($paymentStatus, fn($q) => $q->where('payment_status', $paymentStatus))
            ->when($this->excludesEvents($filters), fn($q) => $q->whereRaw('1 = 0'))
            ->select('discount_amount', 'applied_discounts')
            ->get();
        $this->accumulateDiscountSources($eventPurchases, $totals);

        return array_map(fn($v) => round($v, 2), $totals);
    }

    private function accumulateDiscountSources($records, array &$totals): void
    {
        foreach ($records as $record) {
            $entries = $this->ensureArray($record->applied_discounts ?? null);
            $recordDiscount = (float) ($record->discount_amount ?? 0);

            if (empty($entries)) {
                if ($recordDiscount > 0) {
                    $totals['other'] += $recordDiscount;
                }
                continue;
            }

            foreach ($entries as $entry) {
                $amount = (float) ($entry['discount_amount'] ?? 0);
                if ($amount <= 0) {
                    continue;
                }
                $totals[$this->resolveDiscountSource($entry)] += $amount;
            }
        }
    }

    private function resolveDiscountSource(array $entry): string
    {
        $source = $entry['source'] ?? null;
        if (in_array($source, ['special_pricing', 'membership', 'promo', 'gift_card'], true)) {
            return $source;
        }
        if (!empty($entry['special_pricing_id'])) {
            return 'special_pricing';
        }
        if (str_starts_with($entry['discount_name'] ?? '', 'Member Savings')) {
            return 'membership';
        }
        return 'other';
    }

    public function buildDailyReportVariables(Carbon $date, string $companyName, ?int $companyId = null): array
    {
        $summaryKeys = [
            'quantity_sold', 'gross_sales', 'net_sales', 'fee_amount', 'discount_amount',
            'tax_amount', 'total_billed', 'grand_total', 'balance_due',
            'collected_via_gateway', 'collected_via_gateway_net',
        ];

        $grand = array_fill_keys($summaryKeys, 0);
        $discountBySource = ['special_pricing' => 0, 'membership' => 0, 'promo' => 0, 'gift_card' => 0, 'other' => 0];
        $categoryTotals = [
            self::CATEGORY_PARTIES => ['gross_sales' => 0, 'net_sales' => 0, 'grand_total' => 0],
            self::CATEGORY_ATTRACTIONS => ['gross_sales' => 0, 'net_sales' => 0, 'grand_total' => 0],
            self::CATEGORY_EVENTS => ['gross_sales' => 0, 'net_sales' => 0, 'grand_total' => 0],
        ];
        $locationRows = '';
        $includedLocations = 0;

        $locations = Location::query()
            ->where('is_active', true)
            ->when($companyId, fn ($q) => $q->where('company_id', $companyId))
            ->orderBy('name')
            ->get();

        foreach ($locations as $location) {
            $report = $this->buildReportData([$location->id], $date, $date, 'booked_on');
            $summary = $report['summary'];

            foreach ($summaryKeys as $key) {
                $grand[$key] += $summary[$key] ?? 0;
            }

            foreach (($summary['discount_by_source'] ?? []) as $sourceKey => $sourceValue) {
                if (isset($discountBySource[$sourceKey])) {
                    $discountBySource[$sourceKey] += $sourceValue;
                }
            }

            foreach ($report['categories'] as $category) {
                $name = $category['name'] ?? '';
                if (!isset($categoryTotals[$name])) {
                    continue;
                }
                $categoryTotals[$name]['gross_sales'] += $category['summary']['gross_sales'] ?? 0;
                $categoryTotals[$name]['net_sales'] += $category['summary']['net_sales'] ?? 0;
                $categoryTotals[$name]['grand_total'] += $category['summary']['grand_total'] ?? 0;
            }

            $includedLocations++;
            $locationRows .= $this->reportRow([
                [e($location->name), 'left'],
                [$this->reportMoney($summary['net_sales']), 'right'],
                [$this->reportMoney($summary['grand_total']), 'right'],
                [number_format($summary['quantity_sold']), 'right'],
            ]);
        }

        $categoryRows = '';
        $categorySalesRows = '';
        foreach ($categoryTotals as $name => $totals) {
            $categoryRows .= $this->reportRow([
                [$name, 'left'],
                [$this->reportMoney($totals['gross_sales']), 'right'],
                [$this->reportMoney($totals['net_sales']), 'right'],
                [$this->reportMoney($totals['grand_total']), 'right'],
            ]);
            $categorySalesRows .= $this->reportRow([
                [$name, 'left'],
                [$this->reportMoney($totals['gross_sales']), 'right'],
                [$this->reportMoney($totals['net_sales']), 'right'],
            ]);
        }

        $receipts = app(DailyReceiptsService::class)->daily($locations->pluck('id')->all(), $date->toDateString(), $date->toDateString(), 'location');
        $receiptTotals = $receipts['totals'];
        $receiptRows = collect($receipts['days'][0]['rows'] ?? [])->keyBy('key');
        $tz = config('app.timezone', 'America/Detroit');

        return [
            'report_date' => $date->format('l, F j, Y'),
            'report_scope' => $includedLocations === 1 ? '1 location' : 'All Locations (' . $includedLocations . ')',
            'generated_at' => Carbon::now($tz)->format('F j, Y g:i A'),
            'total_locations' => (string) $includedLocations,
            'items_sold' => number_format($grand['quantity_sold']),
            'gross_sales' => $this->reportMoney($grand['gross_sales']),
            'discount_total' => $this->reportMoney($grand['discount_amount']),
            'promo_discount_total' => $this->reportMoney($discountBySource['promo']),
            'gift_card_discount_total' => $this->reportMoney($discountBySource['gift_card']),
            'net_sales' => $this->reportMoney($grand['net_sales']),
            'tax_total' => $this->reportMoney($grand['tax_amount']),
            'fee_total' => $this->reportMoney($grand['fee_amount']),
            'total_billed' => $this->reportMoney($grand['total_billed']),
            'total_collected' => $this->reportMoney($receiptTotals['total']),
            'balance_due' => $this->reportMoney($grand['balance_due']),
            'collected_card' => $this->reportMoney($receiptTotals['online'] + $receiptTotals['unclassified']),
            'collected_cash' => $this->reportMoney($receiptTotals['in_store']),
            'online_revenue' => $this->reportMoney($receiptTotals['online']),
            'in_store_collected' => $this->reportMoney($receiptTotals['in_store']),
            'unclassified_receipts' => $this->reportMoney($receiptTotals['unclassified']),
            'receipts_total' => $this->reportMoney($receiptTotals['total']),
            'unclassified_receipts_row' => $receipts['has_unclassified'] ? $this->receiptsSummaryRow('Unclassified Receipts', $receiptTotals['unclassified']) : '',
            'receipts_location_table' => $this->receiptsLocationTable($locations, $receiptRows, $receiptTotals, $receipts['has_unclassified']),
            'location_breakdown_rows' => $locationRows !== '' ? $locationRows : $this->reportEmptyRow(),
            'category_breakdown_rows' => $categoryRows,
            'category_sales_rows' => $categorySalesRows,
            'company_name' => $companyName,
            'current_year' => (string) Carbon::now($tz)->year,
            'current_date' => Carbon::now($tz)->format('F j, Y'),
        ];
    }

    private function receiptsSummaryRow(string $label, float $amount): string
    {
        return '<tr><td style="padding: 12px 16px; border-top: 1px solid #e5e7eb; font-size: 14px;"><strong style="color: #6b7280;">' . e($label) . '</strong>'
            . '<span style="color: #111827; float: right;">' . $this->reportMoney($amount) . '</span></td></tr>';
    }

    private function receiptsLocationTable($locations, $rows, array $totals, bool $showUnclassified): string
    {
        $cell = 'padding: 10px 16px; border-bottom: 1px solid #e5e7eb; font-size: 14px; color: #111827;';
        $head = 'padding: 10px 16px; font-size: 12px; text-transform: uppercase; letter-spacing: 0.04em; color: #6b7280; border-bottom: 1px solid #e5e7eb;';
        $headers = ['Location' => 'left', 'Online Revenue' => 'right', 'In-Store Collected' => 'right'];

        if ($showUnclassified) {
            $headers['Unclassified'] = 'right';
        }

        $html = '<table width="100%" cellpadding="0" cellspacing="0" style="border: 1px solid #e5e7eb; border-radius: 6px; margin: 0 0 24px 0; border-collapse: collapse;"><tr style="background: #f3f4f6;">';

        foreach ($headers as $label => $align) {
            $html .= '<th style="' . $head . ' text-align: ' . $align . ';">' . $label . '</th>';
        }

        $html .= '</tr>';

        foreach ($locations as $location) {
            $row = $rows->get('location:' . $location->id);
            $values = [(float) ($row['online'] ?? 0), (float) ($row['in_store'] ?? 0)];

            if ($showUnclassified) {
                $values[] = (float) ($row['unclassified'] ?? 0);
            }

            $html .= '<tr><td style="' . $cell . ' text-align: left;">' . e($location->name) . '</td>';

            foreach ($values as $value) {
                $html .= '<td style="' . $cell . ' text-align: right;">' . $this->reportMoney($value) . '</td>';
            }

            $html .= '</tr>';
        }

        $totalsRow = [(float) $totals['online'], (float) $totals['in_store']];

        if ($showUnclassified) {
            $totalsRow[] = (float) $totals['unclassified'];
        }

        $html .= '<tr style="background: #f9fafb;"><td style="' . $cell . ' text-align: left; font-weight: 600;">Total</td>';

        foreach ($totalsRow as $value) {
            $html .= '<td style="' . $cell . ' text-align: right; font-weight: 600;">' . $this->reportMoney($value) . '</td>';
        }

        return $html . '</tr></table>';
    }

    private function reportMoney($value): string
    {
        $amount = round((float) $value, 2);

        return ($amount < 0 ? '-$' : '$') . number_format(abs($amount), 2);
    }

    private function reportRow(array $cells): string
    {
        $html = '<tr>';
        foreach ($cells as [$value, $align]) {
            $html .= '<td style="padding: 10px 16px; border-bottom: 1px solid #e5e7eb; font-size: 14px; color: #111827; text-align: ' . $align . ';">' . $value . '</td>';
        }
        return $html . '</tr>';
    }

    private function reportEmptyRow(): string
    {
        return '<tr><td colspan="4" style="padding: 14px 16px; text-align: center; color: #9ca3af; font-size: 13px;">No sales recorded for this day.</td></tr>';
    }

    private function partiesQuery(array $locationIds, Carbon $startDate, Carbon $endDate, string $viewMode, array $filters = [])
    {
        $query = DB::table('bookings')
            ->leftJoin('packages', 'bookings.package_id', '=', 'packages.id')
            ->where(fn($q) => $q->whereNotNull('packages.id')->orWhere('bookings.is_custom_package', true))
            ->whereIn('bookings.location_id', $locationIds)
            ->whereNotIn('bookings.status', ['cancelled'])
            ->whereNull('bookings.deleted_at');

        if ($viewMode === 'booked_on') {
            $query->where('bookings.created_at', '>=', DateRange::startOfDay($startDate->toDateString()))
                  ->where('bookings.created_at', '<=', DateRange::endOfDay($endDate->toDateString()));
        } else {
            $query->whereDate('bookings.booking_date', '>=', $startDate->toDateString())
                  ->whereDate('bookings.booking_date', '<=', $endDate->toDateString());
        }

        if (isset($filters['payment_status']) && $filters['payment_status'] !== 'all') {
            $query->where('bookings.payment_status', $filters['payment_status']);
        }

        if (!empty($filters['category_filter'])) {
            $wanted = VenueCategory::matchValues($filters['category_filter']);
            $placeholders = implode(',', array_fill(0, count($wanted), '?'));
            $query->whereRaw('LOWER(' . $this->bookingCategorySql() . ") IN ({$placeholders})", $wanted);
        }

        return $query;
    }

    private function getPartiesData(array $locationIds, Carbon $startDate, Carbon $endDate, string $viewMode, array $filters = []): array
    {
        $bookings = $this->partiesQuery($locationIds, $startDate, $endDate, $viewMode, $filters)->select(
            'bookings.id',
            DB::raw($this->bookingCategorySql() . ' as sub_category'),
            DB::raw("COALESCE(packages.name, 'Custom Package') as package_name"),
            'bookings.total_amount',
            'bookings.amount_paid',
            'bookings.discount_amount',
            'bookings.applied_fees',
            'bookings.payment_method'
        )->get();

        $bookingIds = $bookings->pluck('id')->all();
        ['amount' => $gatewayAmounts, 'booking_fee' => $gatewayFees] = $this->getGatewayAmounts($bookingIds, Payment::TYPE_BOOKING);

        $grouped = [];
        foreach ($bookings as $booking) {
            $subCategory = VenueCategory::normalize($booking->sub_category) ?: 'Uncategorized';
            $key = $subCategory . '|||' . ($booking->package_name ?? 'Unknown Package');

            if (!isset($grouped[$key])) {
                $grouped[$key] = [
                    'name' => $booking->package_name ?? 'Unknown Package',
                    'sub_category' => $subCategory,
                    'totals' => $this->initializeTotals(),
                ];
            }

            $totals = &$grouped[$key]['totals'];
            $gatewayAmount = ($booking->payment_method === 'in-store') ? 0 : ($gatewayAmounts[$booking->id] ?? 0);
            $gatewayFee = ($booking->payment_method === 'in-store') ? 0 : ($gatewayFees[$booking->id] ?? 0);
            $this->accumulateRecordTotals($totals, $booking, $gatewayAmount, $gatewayFee);
            unset($totals);
        }

        return $this->buildCategoryResult(self::CATEGORY_PARTIES, $grouped);
    }

    private function attractionsQuery(array $locationIds, Carbon $startDate, Carbon $endDate, string $viewMode, array $filters = [])
    {
        $query = DB::table('attraction_purchases')
            ->join('attractions', 'attraction_purchases.attraction_id', '=', 'attractions.id')
            ->whereIn('attractions.location_id', $locationIds)
            ->whereNotIn('attraction_purchases.status', ['cancelled', 'refunded'])
            ->whereNull('attraction_purchases.deleted_at');

        if ($viewMode === 'booked_on') {
            $query->where('attraction_purchases.created_at', '>=', DateRange::startOfDay($startDate->toDateString()))
                  ->where('attraction_purchases.created_at', '<=', DateRange::endOfDay($endDate->toDateString()));
        } else {
            $query->whereRaw(
                'DATE(COALESCE(attraction_purchases.scheduled_date, attraction_purchases.purchase_date)) BETWEEN ? AND ?',
                [$startDate->toDateString(), $endDate->toDateString()]
            );
        }

        if (!empty($filters['category_filter'])) {
            $query->whereIn(
                DB::raw('LOWER(attractions.category)'),
                VenueCategory::matchValues($filters['category_filter'])
            );
        }

        return $query;
    }

    private function getAttractionsData(array $locationIds, Carbon $startDate, Carbon $endDate, string $viewMode, array $filters = []): array
    {
        $purchases = $this->attractionsQuery($locationIds, $startDate, $endDate, $viewMode, $filters)->select(
            'attraction_purchases.id',
            'attractions.category as sub_category',
            'attractions.name as attraction_name',
            'attraction_purchases.quantity',
            'attraction_purchases.total_amount',
            'attraction_purchases.amount_paid',
            'attraction_purchases.discount_amount',
            'attraction_purchases.applied_fees',
            'attraction_purchases.payment_method'
        )->get();

        $purchaseIds = $purchases->pluck('id')->all();
        ['amount' => $gatewayAmounts, 'booking_fee' => $gatewayFees] = $this->getGatewayAmounts($purchaseIds, Payment::TYPE_ATTRACTION_PURCHASE);

        $grouped = [];
        foreach ($purchases as $purchase) {
            $subCategory = VenueCategory::normalize($purchase->sub_category) ?: 'Uncategorized';
            $key = $subCategory . '|||' . ($purchase->attraction_name ?? 'Unknown Attraction');

            if (!isset($grouped[$key])) {
                $grouped[$key] = [
                    'name' => $purchase->attraction_name ?? 'Unknown Attraction',
                    'sub_category' => $subCategory,
                    'totals' => $this->initializeTotals(),
                ];
            }

            $totals = &$grouped[$key]['totals'];
            $gatewayAmount = ($purchase->payment_method === 'in-store') ? 0 : ($gatewayAmounts[$purchase->id] ?? 0);
            $gatewayFee = ($purchase->payment_method === 'in-store') ? 0 : ($gatewayFees[$purchase->id] ?? 0);
            $this->accumulateRecordTotals($totals, $purchase, $gatewayAmount, $gatewayFee);
            unset($totals);
        }

        return $this->buildCategoryResult(self::CATEGORY_ATTRACTIONS, $grouped);
    }

    private function eventsQuery(array $locationIds, Carbon $startDate, Carbon $endDate, string $viewMode, array $filters = [])
    {
        $query = DB::table('event_purchases')
            ->join('events', 'event_purchases.event_id', '=', 'events.id')
            ->whereIn('event_purchases.location_id', $locationIds)
            ->whereNotIn('event_purchases.status', ['cancelled', 'refunded'])
            ->whereNull('event_purchases.deleted_at');

        if ($viewMode === 'booked_on') {
            $query->where('event_purchases.created_at', '>=', DateRange::startOfDay($startDate->toDateString()))
                  ->where('event_purchases.created_at', '<=', DateRange::endOfDay($endDate->toDateString()));
        } else {
            $query->whereDate('event_purchases.purchase_date', '>=', $startDate->toDateString())
                  ->whereDate('event_purchases.purchase_date', '<=', $endDate->toDateString());
        }

        if (isset($filters['payment_status']) && $filters['payment_status'] !== 'all') {
            $query->where('event_purchases.payment_status', $filters['payment_status']);
        }

        if ($this->excludesEvents($filters)) {
            $query->whereRaw('1 = 0');
        }

        return $query;
    }

    private function getEventsData(array $locationIds, Carbon $startDate, Carbon $endDate, string $viewMode, array $filters = []): array
    {
        $purchases = $this->eventsQuery($locationIds, $startDate, $endDate, $viewMode, $filters)->select(
            'event_purchases.id',
            'events.name as event_name',
            'event_purchases.quantity',
            'event_purchases.total_amount',
            'event_purchases.amount_paid',
            'event_purchases.discount_amount',
            'event_purchases.applied_fees',
            'event_purchases.payment_method'
        )->get();

        $purchaseIds = $purchases->pluck('id')->all();
        ['amount' => $gatewayAmounts, 'booking_fee' => $gatewayFees] = $this->getGatewayAmounts($purchaseIds, Payment::TYPE_EVENT_PURCHASE);

        $grouped = [];
        foreach ($purchases as $purchase) {
            $eventName = $purchase->event_name ?? 'Unknown Event';

            if (!isset($grouped[$eventName])) {
                $grouped[$eventName] = [
                    'name' => $eventName,
                    'sub_category' => 'Events',
                    'totals' => $this->initializeTotals(),
                ];
            }

            $totals = &$grouped[$eventName]['totals'];
            $gatewayAmount = ($purchase->payment_method === 'in-store') ? 0 : ($gatewayAmounts[$purchase->id] ?? 0);
            $gatewayFee = ($purchase->payment_method === 'in-store') ? 0 : ($gatewayFees[$purchase->id] ?? 0);
            $this->accumulateRecordTotals($totals, $purchase, $gatewayAmount, $gatewayFee);
            unset($totals);
        }

        return $this->buildCategoryResult(self::CATEGORY_EVENTS, $grouped);
    }

    private function getAddOnsData(array $locationIds, Carbon $startDate, Carbon $endDate, string $viewMode, array $filters = []): array
    {
        $addOnsSummary = [];

        $bookingAddOns = DB::table('booking_add_ons')
            ->join('bookings', 'booking_add_ons.booking_id', '=', 'bookings.id')
            ->join('add_ons', 'booking_add_ons.add_on_id', '=', 'add_ons.id')
            ->whereIn('bookings.location_id', $locationIds)
            ->whereNotIn('bookings.status', ['cancelled'])
            ->whereNull('bookings.deleted_at')
            ->when($viewMode === 'booked_on', function ($q) use ($startDate, $endDate) {
                $q->where('bookings.created_at', '>=', DateRange::startOfDay($startDate->toDateString()))
                  ->where('bookings.created_at', '<=', DateRange::endOfDay($endDate->toDateString()));
            }, function ($q) use ($startDate, $endDate) {
                $q->whereDate('bookings.booking_date', '>=', $startDate->toDateString())
                  ->whereDate('bookings.booking_date', '<=', $endDate->toDateString());
            })
            ->select(
                'add_ons.id',
                'add_ons.name',
                DB::raw('SUM(booking_add_ons.quantity) as total_quantity'),
                DB::raw('SUM(booking_add_ons.quantity * booking_add_ons.price_at_booking) as total_revenue'),
                DB::raw('SUM(CASE WHEN bookings.amount_paid >= bookings.total_amount THEN booking_add_ons.quantity * booking_add_ons.price_at_booking ELSE 0 END) as collected_revenue')
            )
            ->groupBy('add_ons.id', 'add_ons.name')
            ->get();

        foreach ($bookingAddOns as $addOn) {
            if (!isset($addOnsSummary[$addOn->id])) {
                $addOnsSummary[$addOn->id] = [
                    'name' => $addOn->name,
                    'quantity' => 0,
                    'gross_sales' => 0,
                    'collected' => 0,
                ];
            }
            $addOnsSummary[$addOn->id]['quantity'] += (int) $addOn->total_quantity;
            $addOnsSummary[$addOn->id]['gross_sales'] += (float) $addOn->total_revenue;
            $addOnsSummary[$addOn->id]['collected'] += (float) $addOn->collected_revenue;
        }

        $customBookings = Booking::query()
            ->where('bookings.is_custom_package', true)
            ->whereIn('bookings.location_id', $locationIds)
            ->whereNotIn('bookings.status', ['cancelled'])
            ->when($viewMode === 'booked_on', function ($q) use ($startDate, $endDate) {
                $q->where('bookings.created_at', '>=', DateRange::startOfDay($startDate->toDateString()))
                  ->where('bookings.created_at', '<=', DateRange::endOfDay($endDate->toDateString()));
            }, function ($q) use ($startDate, $endDate) {
                $q->whereDate('bookings.booking_date', '>=', $startDate->toDateString())
                  ->whereDate('bookings.booking_date', '<=', $endDate->toDateString());
            })
            ->select('bookings.id', 'bookings.is_custom_package', 'bookings.custom_package_terms')
            ->selectRaw('CASE WHEN bookings.amount_paid >= bookings.total_amount THEN 1 ELSE 0 END as fully_paid')
            ->get();

        $oneTimeLines = 0;
        $oneTimeQuantity = 0;
        $oneTimeGrossCents = 0;
        $oneTimeCollectedCents = 0;
        foreach ($customBookings as $customBooking) {
            foreach ($customBooking->oneTimeAddOns() as $line) {
                $lineCents = (int) round($line['total'] * 100);
                $oneTimeLines++;
                $oneTimeQuantity += $line['quantity'];
                $oneTimeGrossCents += $lineCents;
                if ((int) $customBooking->fully_paid === 1) {
                    $oneTimeCollectedCents += $lineCents;
                }
            }
        }

        if ($oneTimeLines > 0) {
            $addOnsSummary['one_time_add_ons'] = [
                'name' => 'One-time add-ons',
                'quantity' => $oneTimeQuantity,
                'gross_sales' => $oneTimeGrossCents / 100,
                'collected' => $oneTimeCollectedCents / 100,
            ];
        }

        $attractionAddOnsQuery = DB::table('attraction_purchase_add_ons')
            ->join('attraction_purchases', 'attraction_purchase_add_ons.attraction_purchase_id', '=', 'attraction_purchases.id')
            ->join('attractions', 'attraction_purchases.attraction_id', '=', 'attractions.id')
            ->join('add_ons', 'attraction_purchase_add_ons.add_on_id', '=', 'add_ons.id')
            ->whereIn('attractions.location_id', $locationIds)
            ->whereNotIn('attraction_purchases.status', ['cancelled', 'refunded'])
            ->whereNull('attraction_purchases.deleted_at');

        if ($viewMode === 'booked_on') {
            $attractionAddOnsQuery->where('attraction_purchases.created_at', '>=', DateRange::startOfDay($startDate->toDateString()))
                ->where('attraction_purchases.created_at', '<=', DateRange::endOfDay($endDate->toDateString()));
        } else {
            $attractionAddOnsQuery->whereRaw(
                'DATE(COALESCE(attraction_purchases.scheduled_date, attraction_purchases.purchase_date)) BETWEEN ? AND ?',
                [$startDate->toDateString(), $endDate->toDateString()]
            );
        }

        $attractionAddOns = $attractionAddOnsQuery
            ->select(
                'add_ons.id',
                'add_ons.name',
                DB::raw('SUM(attraction_purchase_add_ons.quantity) as total_quantity'),
                DB::raw('SUM(attraction_purchase_add_ons.quantity * attraction_purchase_add_ons.price_at_purchase) as total_revenue'),
                DB::raw('SUM(CASE WHEN attraction_purchases.amount_paid >= attraction_purchases.total_amount THEN attraction_purchase_add_ons.quantity * attraction_purchase_add_ons.price_at_purchase ELSE 0 END) as collected_revenue')
            )
            ->groupBy('add_ons.id', 'add_ons.name')
            ->get();

        foreach ($attractionAddOns as $addOn) {
            if (!isset($addOnsSummary[$addOn->id])) {
                $addOnsSummary[$addOn->id] = [
                    'name' => $addOn->name,
                    'quantity' => 0,
                    'gross_sales' => 0,
                    'collected' => 0,
                ];
            }
            $addOnsSummary[$addOn->id]['quantity'] += (int) $addOn->total_quantity;
            $addOnsSummary[$addOn->id]['gross_sales'] += (float) $addOn->total_revenue;
            $addOnsSummary[$addOn->id]['collected'] += (float) $addOn->collected_revenue;
        }

        $eventAddOns = DB::table('event_purchase_add_ons')
            ->join('event_purchases', 'event_purchase_add_ons.event_purchase_id', '=', 'event_purchases.id')
            ->join('add_ons', 'event_purchase_add_ons.add_on_id', '=', 'add_ons.id')
            ->whereIn('event_purchases.location_id', $locationIds)
            ->whereNotIn('event_purchases.status', ['cancelled', 'refunded'])
            ->whereNull('event_purchases.deleted_at')
            ->when($viewMode === 'booked_on', function ($q) use ($startDate, $endDate) {
                $q->where('event_purchases.created_at', '>=', DateRange::startOfDay($startDate->toDateString()))
                  ->where('event_purchases.created_at', '<=', DateRange::endOfDay($endDate->toDateString()));
            }, function ($q) use ($startDate, $endDate) {
                $q->whereDate('event_purchases.purchase_date', '>=', $startDate->toDateString())
                  ->whereDate('event_purchases.purchase_date', '<=', $endDate->toDateString());
            })
            ->select(
                'add_ons.id',
                'add_ons.name',
                DB::raw('SUM(event_purchase_add_ons.quantity) as total_quantity'),
                DB::raw('SUM(event_purchase_add_ons.quantity * event_purchase_add_ons.price_at_purchase) as total_revenue'),
                DB::raw('SUM(CASE WHEN event_purchases.amount_paid >= event_purchases.total_amount THEN event_purchase_add_ons.quantity * event_purchase_add_ons.price_at_purchase ELSE 0 END) as collected_revenue')
            )
            ->groupBy('add_ons.id', 'add_ons.name')
            ->get();

        foreach ($eventAddOns as $addOn) {
            if (!isset($addOnsSummary[$addOn->id])) {
                $addOnsSummary[$addOn->id] = [
                    'name' => $addOn->name,
                    'quantity' => 0,
                    'gross_sales' => 0,
                    'collected' => 0,
                ];
            }
            $addOnsSummary[$addOn->id]['quantity'] += (int) $addOn->total_quantity;
            $addOnsSummary[$addOn->id]['gross_sales'] += (float) $addOn->total_revenue;
            $addOnsSummary[$addOn->id]['collected'] += (float) $addOn->collected_revenue;
        }

        $items = [];
        $categoryTotals = [
            'quantity' => 0,
            'gross_sales' => 0,
            'collected' => 0,
        ];

        foreach ($addOnsSummary as $addOnData) {
            $collected = $addOnData['collected'];
            $grossSales = $addOnData['gross_sales'];

            $items[] = [
                'name' => $addOnData['name'],
                'sub_category' => 'Add-ons',
                'quantity_sold' => $addOnData['quantity'],
                'gross_sales' => round($grossSales, 2),
                'net_sales' => round($grossSales, 2),
                'fee_amount' => 0,
                'discount_amount' => 0,
                'tax_amount' => 0,
                'total_billed' => round($grossSales, 2),
                'grand_total' => round($collected, 2),
                'balance_due' => round($grossSales - $collected, 2),
                'collected_via_gateway' => 0,
                'collected_via_gateway_net' => 0,
            ];

            $categoryTotals['quantity'] += $addOnData['quantity'];
            $categoryTotals['gross_sales'] += $grossSales;
            $categoryTotals['collected'] += $collected;
        }

        usort($items, fn($a, $b) => strcmp($a['name'], $b['name']));

        return [
            'name' => self::CATEGORY_ADDONS,
            'is_informational' => true,
            'items' => $items,
            'summary' => [
                'quantity_sold' => $categoryTotals['quantity'],
                'gross_sales' => round($categoryTotals['gross_sales'], 2),
                'net_sales' => round($categoryTotals['gross_sales'], 2),
                'fee_amount' => 0,
                'discount_amount' => 0,
                'tax_amount' => 0,
                'total_billed' => round($categoryTotals['gross_sales'], 2),
                'grand_total' => round($categoryTotals['collected'], 2),
                'balance_due' => round($categoryTotals['gross_sales'] - $categoryTotals['collected'], 2),
                'collected_via_gateway' => 0,
                'collected_via_gateway_net' => 0,
            ],
        ];
    }

    public function initializeTotals(): array
    {
        return [
            'quantity' => 0,
            'gross_sales' => 0,
            'net_sales' => 0,
            'fee_amount' => 0,
            'discount_amount' => 0,
            'tax_amount' => 0,
            'total_billed' => 0,
            'grand_total' => 0,
            'balance_due' => 0,
            'collected_via_gateway' => 0,
            'collected_via_gateway_net' => 0,
        ];
    }

    private function accumulateRecordTotals(array &$totals, object $record, float $gatewayAmount, float $gatewayFee = 0.0): void
    {
        $quantity = (int) ($record->quantity ?? 1);
        $totalAmount = (float) ($record->total_amount ?? 0);
        $amountPaid = (float) ($record->amount_paid ?? 0);
        $discountAmount = (float) ($record->discount_amount ?? 0);

        $appliedFees = $this->ensureArray($record->applied_fees);
        $feeAmount = 0;
        $taxAmount = 0;
        foreach ($appliedFees as $fee) {
            $feeValue = (float) ($fee['fee_amount'] ?? 0);
            if ($this->isTaxCharge(is_array($fee) ? $fee : [])) {
                $taxAmount += $feeValue;
            } else {
                $feeAmount += $feeValue;
            }
        }

        $totals['quantity'] += $quantity;
        $totals['gross_sales'] += $totalAmount + $discountAmount;
        $totals['net_sales'] += $totalAmount;
        $totals['fee_amount'] += $feeAmount;
        $totals['discount_amount'] += $discountAmount;
        $totals['tax_amount'] += $taxAmount;
        $totals['total_billed'] += $totalAmount;
        $totals['grand_total'] += $amountPaid;
        $totals['balance_due'] += ($totalAmount - $amountPaid);
        $totals['collected_via_gateway'] += $gatewayAmount + $gatewayFee;

        if ($gatewayAmount > 0 && $amountPaid > 0) {
            $ratio = min($gatewayAmount / $amountPaid, 1.0);
            $totals['collected_via_gateway_net'] += $gatewayAmount - (($feeAmount + $taxAmount) * $ratio);
        }
    }

    private function getGatewayAmounts(array $payableIds, string $payableType): array
    {
        $result = ['amount' => [], 'booking_fee' => []];

        if (empty($payableIds)) {
            return $result;
        }

        foreach ($this->gatewayNetCents($payableType, $payableIds) as $part => $cents) {
            $result[$part] = array_map(fn (int $value) => $value / 100, $cents);
        }

        foreach ($this->getOrderGatewayAmounts($payableIds, $payableType) as $part => $amounts) {
            foreach ($amounts as $payableId => $amount) {
                $result[$part][$payableId] = round(($result[$part][$payableId] ?? 0) + $amount, 2);
            }
        }

        return $result;
    }

    private function gatewayNetCents(string $payableType, array $payableIds): array
    {
        $net = ['amount' => [], 'booking_fee' => []];

        DB::table('payments')
            ->where('payable_type', $payableType)
            ->whereIn('payable_id', $payableIds)
            ->where('method', 'authorize.net')
            ->whereIn('status', ['completed', 'refunded'])
            ->whereNull('deleted_at')
            ->get([
                'payable_id', 'status', 'amount', 'transaction_id', 'reverses_payment_id',
                SchemaSupport::hasColumn('payments', 'booking_fee') ? 'booking_fee' : DB::raw('0 as booking_fee'),
                DB::raw("LEFT(COALESCE(notes, ''), 24) as notes_head"),
            ])
            ->each(function ($row) use (&$net) {
                $refundRow = $row->status === 'refunded'
                    && ($row->reverses_payment_id || str_starts_with((string) $row->notes_head, 'Refund from Payment #'));

                if ($row->status === 'refunded' && (!$refundRow || str_starts_with((string) $row->transaction_id, 'REFUND-'))) {
                    return;
                }

                $sign = $row->status === 'refunded' ? -1 : 1;

                foreach (['amount', 'booking_fee'] as $part) {
                    $cents = (int) round(((float) $row->{$part}) * 100);
                    $net[$part][$row->payable_id] = ($net[$part][$row->payable_id] ?? 0) + $sign * $cents;
                }
            });

        return $net;
    }

    private function getOrderGatewayAmounts(array $payableIds, string $payableType): array
    {
        $amounts = ['amount' => [], 'booking_fee' => []];
        $table = match ($payableType) {
            Payment::TYPE_ATTRACTION_PURCHASE => 'attraction_purchases',
            Payment::TYPE_EVENT_PURCHASE => 'event_purchases',
            default => null,
        };

        if ($table === null || !Schema::hasColumn($table, 'ticket_order_id')) {
            return $amounts;
        }

        $orderIds = DB::table($table)
            ->whereIn('id', $payableIds)
            ->whereNotNull('ticket_order_id')
            ->distinct()
            ->pluck('ticket_order_id')
            ->all();

        if ($orderIds === []) {
            return $amounts;
        }

        $orderCents = $this->gatewayNetCents(Payment::TYPE_TICKET_ORDER, $orderIds);
        $orderIdsWithMoney = array_unique(array_merge(array_keys($orderCents['amount']), array_keys($orderCents['booking_fee'])));

        if ($orderIdsWithMoney === []) {
            return $amounts;
        }

        $wanted = array_flip(array_map('intval', $payableIds));
        $linesByOrder = [];

        foreach (['attraction_purchases' => Payment::TYPE_ATTRACTION_PURCHASE, 'event_purchases' => Payment::TYPE_EVENT_PURCHASE] as $lineTable => $lineType) {
            if (!SchemaSupport::hasColumn($lineTable, 'ticket_order_id')) {
                continue;
            }

            DB::table($lineTable)
                ->whereIn('ticket_order_id', $orderIdsWithMoney)
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->get(['id', 'ticket_order_id', 'total_amount'])
                ->each(function ($line) use (&$linesByOrder, $lineType) {
                    $linesByOrder[(int) $line->ticket_order_id][$lineType . ':' . $line->id] = (int) round(((float) $line->total_amount) * 100);
                });
        }

        $feeWeights = BookingFee::orderFeeWeights(array_keys(array_filter($orderCents['booking_fee'])));

        foreach ($orderCents as $part => $byOrder) {
            foreach ($byOrder as $orderId => $cents) {
                $weights = $linesByOrder[(int) $orderId] ?? [];

                if ($part === 'booking_fee') {
                    $weights = BookingFee::feeWeightsFor($feeWeights[(int) $orderId] ?? null, $weights);
                }

                foreach (DailyReceiptsService::allocateCents((int) $cents, $weights) as $key => $share) {
                    [$lineType, $lineId] = explode(':', $key);

                    if ($lineType === $payableType && isset($wanted[(int) $lineId])) {
                        $amounts[$part][(int) $lineId] = $share / 100;
                    }
                }
            }
        }

        return $amounts;
    }

    private function buildCategoryResult(string $categoryName, array $grouped): array
    {
        $items = [];
        $categoryTotals = $this->initializeTotals();

        foreach ($grouped as $data) {
            $t = $data['totals'];
            $items[] = [
                'name' => $data['name'],
                'sub_category' => $data['sub_category'],
                'quantity_sold' => $t['quantity'],
                'gross_sales' => round($t['gross_sales'], 2),
                'net_sales' => round($t['net_sales'], 2),
                'fee_amount' => round($t['fee_amount'], 2),
                'discount_amount' => round($t['discount_amount'], 2),
                'tax_amount' => round($t['tax_amount'], 2),
                'total_billed' => round($t['total_billed'], 2),
                'grand_total' => round($t['grand_total'], 2),
                'balance_due' => round($t['balance_due'], 2),
                'collected_via_gateway' => round($t['collected_via_gateway'], 2),
                'collected_via_gateway_net' => round($t['collected_via_gateway_net'], 2),
            ];
            $this->accumulateTotals($categoryTotals, $t);
        }

        usort($items, function ($a, $b) {
            $catCompare = strcmp($a['sub_category'], $b['sub_category']);
            return $catCompare !== 0 ? $catCompare : strcmp($a['name'], $b['name']);
        });

        return [
            'name' => $categoryName,
            'items' => $items,
            'summary' => $this->formatTotals($categoryTotals),
        ];
    }

    private function isTaxCharge(array $fee): bool
    {
        $type = $fee['charge_type'] ?? null;

        if (!in_array($type, [\App\Models\FeeSupport::CHARGE_FEE, \App\Models\FeeSupport::CHARGE_TAX], true) && !empty($fee['fee_support_id'])) {
            $type = $this->feeChargeTypes()[(int) $fee['fee_support_id']] ?? null;
        }

        if (!in_array($type, [\App\Models\FeeSupport::CHARGE_FEE, \App\Models\FeeSupport::CHARGE_TAX], true)) {
            $type = $this->feeChargeTypesByName()[mb_strtolower(trim((string) ($fee['fee_name'] ?? '')))] ?? null;
        }

        if (in_array($type, [\App\Models\FeeSupport::CHARGE_FEE, \App\Models\FeeSupport::CHARGE_TAX], true)) {
            return $type === \App\Models\FeeSupport::CHARGE_TAX;
        }

        return \App\Models\FeeSupport::nameLooksLikeTax((string) ($fee['fee_name'] ?? ''));
    }

    private function feeChargeTypesByName(): array
    {
        if ($this->feeChargeTypesByName === null) {
            $this->feeChargeTypesByName = \App\Support\SchemaSupport::hasColumn('fee_supports', 'charge_type')
                ? DB::table('fee_supports')->get(['fee_name', 'charge_type'])
                    ->groupBy(fn ($row) => mb_strtolower(trim((string) $row->fee_name)))
                    ->map(fn ($rows) => $rows->pluck('charge_type')->map(fn ($type) => (string) $type)->unique()->values())
                    ->filter(fn ($types) => $types->count() === 1)
                    ->map(fn ($types) => $types->first())
                    ->all()
                : [];
        }

        return $this->feeChargeTypesByName;
    }

    private function feeChargeTypes(): array
    {
        if ($this->feeChargeTypes === null) {
            $this->feeChargeTypes = \App\Support\SchemaSupport::hasColumn('fee_supports', 'charge_type')
                ? DB::table('fee_supports')->pluck('charge_type', 'id')->map(fn ($type) => (string) $type)->all()
                : [];
        }

        return $this->feeChargeTypes;
    }

    private function ensureArray($value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value)) {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }

    private function accumulateTotals(array &$categoryTotals, array $itemTotals): void
    {
        $categoryTotals['quantity'] += $itemTotals['quantity'];
        $categoryTotals['gross_sales'] += $itemTotals['gross_sales'];
        $categoryTotals['net_sales'] += $itemTotals['net_sales'];
        $categoryTotals['fee_amount'] += $itemTotals['fee_amount'];
        $categoryTotals['discount_amount'] += $itemTotals['discount_amount'];
        $categoryTotals['tax_amount'] += $itemTotals['tax_amount'];
        $categoryTotals['total_billed'] += $itemTotals['total_billed'];
        $categoryTotals['grand_total'] += $itemTotals['grand_total'];
        $categoryTotals['balance_due'] += $itemTotals['balance_due'];
        $categoryTotals['collected_via_gateway'] += $itemTotals['collected_via_gateway'];
        $categoryTotals['collected_via_gateway_net'] += $itemTotals['collected_via_gateway_net'];
    }

    public function formatTotals(array $totals): array
    {
        return [
            'quantity_sold' => $totals['quantity'],
            'gross_sales' => round($totals['gross_sales'], 2),
            'net_sales' => round($totals['net_sales'], 2),
            'fee_amount' => round($totals['fee_amount'], 2),
            'discount_amount' => round($totals['discount_amount'], 2),
            'tax_amount' => round($totals['tax_amount'], 2),
            'total_billed' => round($totals['total_billed'], 2),
            'grand_total' => round($totals['grand_total'], 2),
            'balance_due' => round($totals['balance_due'], 2),
            'collected_via_gateway' => round($totals['collected_via_gateway'], 2),
            'collected_via_gateway_net' => round($totals['collected_via_gateway_net'], 2),
        ];
    }

    private function calculateOverallSummary(array $categories): array
    {
        $totals = $this->initializeTotals();

        foreach ($categories as $category) {
            $summary = $category['summary'];
            $totals['quantity'] += $summary['quantity_sold'];
            $totals['gross_sales'] += $summary['gross_sales'];
            $totals['net_sales'] += $summary['net_sales'];
            $totals['fee_amount'] += $summary['fee_amount'];
            $totals['discount_amount'] += $summary['discount_amount'];
            $totals['tax_amount'] += $summary['tax_amount'];
            $totals['total_billed'] += $summary['total_billed'];
            $totals['grand_total'] += $summary['grand_total'];
            $totals['balance_due'] += $summary['balance_due'];
            $totals['collected_via_gateway'] += $summary['collected_via_gateway'];
            $totals['collected_via_gateway_net'] += $summary['collected_via_gateway_net'];
        }

        return $this->formatTotals($totals);
    }
}
