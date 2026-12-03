<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Traits\ScopesByAuthUser;
use App\Models\Location;
use App\Models\UserPreference;
use App\Support\SchemaSupport;
use App\Services\AccountingReportService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;

class AccountingAnalyticsController extends Controller
{
    use ScopesByAuthUser;

    public function __construct(private AccountingReportService $reportService)
    {
    }

    /**
     * Resolve which locations a report covers. A blank or "all" location_id means every
     * location the caller may see, so the sidebar's All Locations gives company-wide
     * figures instead of an empty page. Returns the scope, or a JsonResponse to return.
     */
    private function resolveReportScope(Request $request)
    {
        $requested = $request->get('location_id');
        $authUser = $this->resolveAuthUser($request);

        if ($requested !== null && $requested !== '' && $requested !== 'all') {
            if ($denied = $this->guardLocationAccess($request, $requested)) {
                return $denied;
            }

            $location = Location::with('company')->find((int) $requested);

            if (!$location) {
                return response()->json(['success' => false, 'message' => 'Location not found'], 404);
            }

            if ($authUser && $authUser->company_id && (int) $location->company_id !== (int) $authUser->company_id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: cannot access another company\'s data',
                ], 403);
            }

            return [
                'ids' => [$location->id],
                'id' => $location->id,
                'name' => $location->name,
                'company_name' => $location->company?->name,
                'timezone' => $location->timezone ?? 'UTC',
            ];
        }

        $query = Location::with('company');

        if ($authUser && in_array($authUser->role, ['location_manager', 'attendant'], true) && $authUser->location_id) {
            $query->where('id', $authUser->location_id);
        } elseif ($authUser && $authUser->company_id) {
            $query->where('company_id', $authUser->company_id);
        }

        $locations = $query->get();

        if ($locations->isEmpty()) {
            return response()->json(['success' => false, 'message' => 'No locations available'], 404);
        }

        $single = $locations->count() === 1 ? $locations->first() : null;

        return [
            'ids' => $locations->pluck('id')->all(),
            'id' => $single?->id,
            'name' => $single?->name ?? 'All Locations',
            'company_name' => $locations->first()->company?->name,
            'timezone' => $locations->first()->timezone ?? 'UTC',
        ];
    }

    public function getReport(Request $request): JsonResponse
    {
        $request->validate([
            'location_id' => 'nullable',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'compare_start_date' => 'nullable|date',
            'compare_end_date' => 'nullable|date|after_or_equal:compare_start_date',
            'view_mode' => ['nullable', Rule::in(['booked_on', 'booked_for'])],
            'payment_status' => ['nullable', Rule::in(['paid', 'partial', 'pending', 'all'])],
            'include_addons_breakdown' => 'nullable|boolean',
            'category_filter' => 'nullable|string', // Filter by specific package/attraction category
            'receipts_group_by' => ['nullable', Rule::in(['location', 'item'])],
        ]);

        $scope = $this->resolveReportScope($request);

        if ($scope instanceof JsonResponse) {
            return $scope;
        }

        $startDate = Carbon::parse($request->start_date)->startOfDay();
        $endDate = $request->filled('end_date')
            ? Carbon::parse($request->end_date)->startOfDay()
            : $startDate->copy();
        $compareStartDate = $request->filled('compare_start_date')
            ? Carbon::parse($request->compare_start_date)->startOfDay()
            : null;
        $compareEndDate = $request->filled('compare_end_date')
            ? Carbon::parse($request->compare_end_date)->startOfDay()
            : $compareStartDate?->copy();

        $viewMode = $request->get('view_mode', 'booked_for');
        $paymentStatus = $request->get('payment_status', 'all');
        $includeAddonsBreakdown = $request->boolean('include_addons_breakdown', true);
        $categoryFilter = $request->get('category_filter');
        $receiptsGroupBy = $request->get('receipts_group_by', 'location');

        $cacheKey = 'dashboards:accounting:v2:' . implode('-', $scope['ids']) . ':' . md5(json_encode([
            $request->start_date, $request->end_date, $request->compare_start_date, $request->compare_end_date,
            $viewMode, $paymentStatus, $includeAddonsBreakdown, $categoryFilter, $receiptsGroupBy,
        ]));
        if (($cached = \App\Support\CacheGroups::get([\App\Support\CacheGroups::DASHBOARDS], $cacheKey)) !== null) {
            return response()->json(['success' => true, 'data' => $cached]);
        }

        try {
            $filters = [
                'payment_status' => $paymentStatus,
                'include_addons_breakdown' => $includeAddonsBreakdown,
                'category_filter' => $categoryFilter,
            ];

            $receipts = app(\App\Services\DailyReceiptsService::class);
            $primaryData = $this->reportService->buildReportData($scope['ids'], $startDate, $endDate, $viewMode, $filters);
            $primaryData['receipts'] = $receipts->daily($scope['ids'], $startDate->toDateString(), $endDate->toDateString(), $receiptsGroupBy);

            $comparisonData = null;
            if ($compareStartDate) {
                $comparisonData = $this->reportService->buildReportData($scope['ids'], $compareStartDate, $compareEndDate, $viewMode, $filters);
                $comparisonData['receipts'] = $receipts->daily($scope['ids'], $compareStartDate->toDateString(), $compareEndDate->toDateString(), $receiptsGroupBy);
            }

            $data = [
                'location' => [
                    'id' => $scope['id'],
                    'name' => $scope['name'],
                    'company_name' => $scope['company_name'],
                    'timezone' => $scope['timezone'],
                    'location_count' => count($scope['ids']),
                ],
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate->toDateString(),
                'compare_start_date' => $compareStartDate?->toDateString(),
                'compare_end_date' => $compareEndDate?->toDateString(),
                'view_mode' => $viewMode,
                'view_mode_label' => $viewMode === 'booked_on' ? 'Created On' : 'Booked For',
                'filters_applied' => $filters,
                'primary' => $primaryData,
                'comparison' => $comparisonData,
                'generated_at' => now()->toIso8601String(),
            ];

            \App\Support\CacheGroups::put([\App\Support\CacheGroups::DASHBOARDS], $cacheKey, $data, \App\Support\CacheGroups::TTL_DASHBOARD);

            return response()->json(['success' => true, 'data' => $data]);
        } catch (\Exception $e) {
            Log::error('Error generating accounting analytics report', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'location_ids' => $scope['ids'],
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate->toDateString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to generate accounting report',
                'error' => config('app.debug') ? $e->getMessage() : 'Server error',
            ], 500);
        }
    }

    public function getCardDetail(Request $request): JsonResponse
    {
        $request->validate([
            'card' => ['required', 'string', 'max:160', 'regex:/^(quantity_sold|discount_amount|tax_amount|total_billed|collected|booking_fee|deposits|collected_via_gateway|collected_via_gateway_net|category:.+)$/'],
            'location_id' => 'nullable',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'view_mode' => ['nullable', Rule::in(['booked_on', 'booked_for'])],
            'payment_status' => ['nullable', Rule::in(['paid', 'partial', 'pending', 'all'])],
            'category_filter' => 'nullable|string|max:120',
        ]);

        $scope = $this->resolveReportScope($request);

        if ($scope instanceof JsonResponse) {
            return $scope;
        }

        $startDate = Carbon::parse($request->start_date)->startOfDay();
        $endDate = $request->filled('end_date') ? Carbon::parse($request->end_date)->startOfDay() : $startDate->copy();
        $viewMode = $request->get('view_mode', 'booked_for');
        $filters = [
            'payment_status' => $request->get('payment_status', 'all'),
            'category_filter' => $request->get('category_filter'),
        ];

        try {
            $detail = $this->reportService->cardDetail((string) $request->card, $scope['ids'], $startDate, $endDate, $viewMode, $filters);
        } catch (\Exception $e) {
            Log::error('Error building accounting card detail', [
                'error' => $e->getMessage(),
                'card' => $request->card,
                'location_ids' => $scope['ids'],
            ]);

            return response()->json(['success' => false, 'message' => 'Failed to load the detail for this card'], 500);
        }

        return response()->json([
            'success' => true,
            'data' => array_merge($detail, [
                'location' => ['id' => $scope['id'], 'name' => $scope['name']],
                'start_date' => $startDate->toDateString(),
                'end_date' => $endDate->toDateString(),
                'view_mode' => $viewMode,
                'category_filter' => $filters['category_filter'],
            ]),
        ]);
    }

    public function getCardPreferences(Request $request): JsonResponse
    {
        return response()->json(['success' => true, 'data' => ['hidden' => $this->hiddenCards($request)]]);
    }

    public function saveCardPreferences(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'hidden' => 'present|array|max:200',
            'hidden.*' => 'string|max:120',
        ]);

        if (! SchemaSupport::hasTable('user_preferences')) {
            return response()->json(['success' => false, 'message' => 'Card choices cannot be saved yet. Please try again in a few minutes.'], 503);
        }

        UserPreference::updateOrCreate(
            ['user_id' => $request->user()->id, 'key' => UserPreference::ACCOUNTING_CARDS],
            ['value' => ['hidden' => array_values(array_unique($validated['hidden']))]]
        );

        return response()->json(['success' => true, 'data' => ['hidden' => $this->hiddenCards($request)]]);
    }

    private function hiddenCards(Request $request): array
    {
        if (! SchemaSupport::hasTable('user_preferences')) {
            return [];
        }

        $value = UserPreference::where('user_id', $request->user()->id)
            ->where('key', UserPreference::ACCOUNTING_CARDS)
            ->value('value');

        $value = is_string($value) ? json_decode($value, true) : $value;

        return array_values(array_filter((array) ($value['hidden'] ?? []), 'is_string'));
    }

    public function getSummaryTrend(Request $request): JsonResponse
    {
        $request->validate([
            'location_id' => 'nullable',
            'start_date' => 'required|date',
            'end_date' => 'required|date|after_or_equal:start_date',
            'view_mode' => ['nullable', Rule::in(['booked_on', 'booked_for'])],
        ]);

        $startDate = Carbon::parse($request->start_date)->startOfDay();
        $endDate = Carbon::parse($request->end_date)->startOfDay();
        $viewMode = $request->get('view_mode', 'booked_for');

        $scope = $this->resolveReportScope($request);

        if ($scope instanceof JsonResponse) {
            return $scope;
        }

        try {
            $dailyData = [];
            $currentDate = $startDate->copy();

            while ($currentDate->lte($endDate)) {
                $dayReport = $this->reportService->buildReportData($scope['ids'], $currentDate, $currentDate, $viewMode);

                $dailyData[] = [
                    'date' => $currentDate->toDateString(),
                    'day_of_week' => $currentDate->format('l'),
                    'summary' => $dayReport['summary'],
                ];

                $currentDate->addDay();
            }

            $rangeTotals = $this->reportService->initializeTotals();
            foreach ($dailyData as $day) {
                $summary = $day['summary'];
                $rangeTotals['quantity'] += $summary['quantity_sold'];
                $rangeTotals['gross_sales'] += $summary['gross_sales'];
                $rangeTotals['net_sales'] += $summary['net_sales'];
                $rangeTotals['fee_amount'] += $summary['fee_amount'];
                $rangeTotals['discount_amount'] += $summary['discount_amount'];
                $rangeTotals['tax_amount'] += $summary['tax_amount'];
                $rangeTotals['total_billed'] += $summary['total_billed'];
                $rangeTotals['grand_total'] += $summary['grand_total'];
                $rangeTotals['balance_due'] += $summary['balance_due'];
                $rangeTotals['collected_via_gateway'] += $summary['collected_via_gateway'];
                $rangeTotals['collected_via_gateway_net'] += $summary['collected_via_gateway_net'];
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'location' => [
                        'id' => $scope['id'],
                        'name' => $scope['name'],
                        'company_name' => $scope['company_name'],
                    ],
                    'date_range' => [
                        'start_date' => $startDate->toDateString(),
                        'end_date' => $endDate->toDateString(),
                        'total_days' => $startDate->diffInDays($endDate) + 1,
                    ],
                    'view_mode' => $viewMode,
                    'daily_data' => $dailyData,
                    'range_totals' => $this->reportService->formatTotals($rangeTotals),
                    'generated_at' => now()->toIso8601String(),
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Error generating accounting summary trend', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to generate summary trend',
                'error' => config('app.debug') ? $e->getMessage() : 'Server error',
            ], 500);
        }
    }

    public function exportReport(Request $request)
    {
        $request->validate([
            'location_id' => 'nullable',
            'start_date' => 'required|date',
            'end_date' => 'nullable|date|after_or_equal:start_date',
            'view_mode' => ['nullable', Rule::in(['booked_on', 'booked_for'])],
            'category_filter' => 'nullable|string',
            'format' => ['required', Rule::in(['json', 'csv'])],
            'receipts_group_by' => ['nullable', Rule::in(['location', 'item'])],
        ]);

        $startDate = Carbon::parse($request->start_date)->startOfDay();
        $endDate = $request->filled('end_date')
            ? Carbon::parse($request->end_date)->startOfDay()
            : $startDate->copy();
        $viewMode = $request->get('view_mode', 'booked_for');
        $format = $request->format;

        $scope = $this->resolveReportScope($request);

        if ($scope instanceof JsonResponse) {
            return $scope;
        }

        $reportData = $this->reportService->buildReportData($scope['ids'], $startDate, $endDate, $viewMode, [
            'category_filter' => $request->get('category_filter'),
        ]);
        $reportData['receipts'] = app(\App\Services\DailyReceiptsService::class)
            ->daily($scope['ids'], $startDate->toDateString(), $endDate->toDateString(), $request->get('receipts_group_by', 'location'));

        if ($format === 'json') {
            return response()->json([
                'success' => true,
                'data' => [
                    'location' => $scope['name'],
                    'start_date' => $startDate->toDateString(),
                    'end_date' => $endDate->toDateString(),
                    'view_mode' => $viewMode,
                    'report' => $reportData,
                ],
            ]);
        }

        $dateLabel = $startDate->eq($endDate)
            ? $startDate->format('Y-m-d')
            : $startDate->format('Y-m-d') . '_to_' . $endDate->format('Y-m-d');
        $filename = 'accounting_report_' . str_replace(['/', '\\', ' '], '_', $scope['name']) . '_' . $dateLabel . '.csv';

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
        ];

        $callback = function () use ($reportData, $scope, $startDate, $endDate, $viewMode) {
            $file = fopen('php://output', 'w');

            fputcsv($file, ['Accounting Report']);
            fputcsv($file, ['Location:', $scope['name']]);
            fputcsv($file, ['Start Date:', $startDate->toDateString()]);
            fputcsv($file, ['End Date:', $endDate->toDateString()]);
            fputcsv($file, ['View Mode:', $viewMode === 'booked_on' ? 'Created On' : 'Booked For']);
            fputcsv($file, ['Generated:', now()->format('Y-m-d H:i:s')]);
            fputcsv($file, []);

            $money = fn ($value) => ((float) $value < 0 ? '-$' : '$') . number_format(abs((float) $value), 2);
            $receipts = $reportData['receipts'];
            $showUnclassified = $receipts['has_unclassified'];
            $receiptHeader = [$receipts['group_by'] === 'item' ? 'Item' : 'Location', 'Online Revenue', 'In-Store Collected'];
            if ($showUnclassified) {
                $receiptHeader[] = 'Unclassified Receipts';
            }
            $receiptHeader[] = 'Total';
            $receiptCells = function (array $row) use ($money, $showUnclassified) {
                $cells = [$money($row['online']), $money($row['in_store'])];
                if ($showUnclassified) {
                    $cells[] = $money($row['unclassified']);
                }
                $cells[] = $money($row['total']);

                return $cells;
            };

            fputcsv($file, ['DAILY RECEIPTS (by the business day each payment or refund posts)']);
            fputcsv($file, array_merge(['Date'], $receiptHeader));
            foreach ($receipts['days'] as $day) {
                foreach ($day['rows'] as $row) {
                    fputcsv($file, array_merge([$day['date'], $row['label']], $receiptCells($row)));
                }
                fputcsv($file, array_merge([$day['date'], 'DAY TOTAL'], $receiptCells($day['totals'])));
            }
            fputcsv($file, array_merge(['', 'TOTAL'], $receiptCells($receipts['totals'])));
            fputcsv($file, []);

            fputcsv($file, ['SALES SUMMARY (' . ($viewMode === 'booked_on' ? 'Created On' : 'Booked For') . ')']);
            fputcsv($file, ['Metric', 'Value']);
            fputcsv($file, ['Quantity Sold', $reportData['summary']['quantity_sold']]);
            fputcsv($file, ['Gross Sales', '$' . number_format($reportData['summary']['gross_sales'], 2)]);
            fputcsv($file, ['Discounts', '$' . number_format($reportData['summary']['discount_amount'], 2)]);
            fputcsv($file, ['Customer Fees', '$' . number_format($reportData['summary']['fee_amount'], 2)]);
            fputcsv($file, ['Tax Charged', '$' . number_format($reportData['summary']['tax_amount'], 2)]);
            fputcsv($file, ['Total Billed', '$' . number_format($reportData['summary']['total_billed'], 2)]);
            fputcsv($file, ['Collected (incl. booking fees)', '$' . number_format($reportData['summary']['collected'] ?? $reportData['summary']['grand_total'], 2)]);
            fputcsv($file, ['Booking Fee', '$' . number_format($reportData['summary']['booking_fee'] ?? 0, 2)]);
            fputcsv($file, ['Deposits', '$' . number_format($reportData['summary']['deposits'] ?? 0, 2)]);
            fputcsv($file, ['Full Payments', '$' . number_format($reportData['summary']['full_payments'] ?? 0, 2)]);
            fputcsv($file, ['Balance Payments', '$' . number_format($reportData['summary']['balance_payments'] ?? 0, 2)]);
            fputcsv($file, ['Paid without a payment record', '$' . number_format($reportData['summary']['unlinked_paid'] ?? 0, 2)]);
            fputcsv($file, ['Open Balance', '$' . number_format($reportData['summary']['balance_due'], 2)]);
            fputcsv($file, []);

            foreach ($reportData['categories'] as $category) {
                fputcsv($file, [strtoupper($category['name'])]);
                fputcsv($file, ['Item', 'Sub-Category', 'Qty', 'Gross Sales', 'Discounts', 'Customer Fees', 'Tax Charged', 'Total Billed', 'Collected (before booking fee)', 'Open Balance']);

                $byLabel = [];

                foreach ($category['items'] as $item) {
                    $byLabel[$item['sub_category'] ?: 'Uncategorized'][] = $item;
                }

                ksort($byLabel);

                foreach ($byLabel as $label => $labelItems) {
                    foreach ($labelItems as $item) {
                        fputcsv($file, [
                            $item['name'],
                            $item['sub_category'],
                            $item['quantity_sold'],
                            '$' . number_format($item['gross_sales'], 2),
                            '$' . number_format($item['discount_amount'], 2),
                            '$' . number_format($item['fee_amount'], 2),
                            '$' . number_format($item['tax_amount'], 2),
                            '$' . number_format($item['total_billed'], 2),
                            '$' . number_format($item['grand_total'], 2),
                            '$' . number_format($item['balance_due'], 2),
                        ]);
                    }

                    if (count($byLabel) > 1) {
                        $sum = fn (string $key) => array_sum(array_column($labelItems, $key));

                        fputcsv($file, [
                            $label . ' TOTAL',
                            '',
                            $sum('quantity_sold'),
                            '$' . number_format($sum('gross_sales'), 2),
                            '$' . number_format($sum('discount_amount'), 2),
                            '$' . number_format($sum('fee_amount'), 2),
                            '$' . number_format($sum('tax_amount'), 2),
                            '$' . number_format($sum('total_billed'), 2),
                            '$' . number_format($sum('grand_total'), 2),
                            '$' . number_format($sum('balance_due'), 2),
                        ]);
                    }
                }

                fputcsv($file, [
                    'SUBTOTAL',
                    '',
                    $category['summary']['quantity_sold'],
                    '$' . number_format($category['summary']['gross_sales'], 2),
                    '$' . number_format($category['summary']['discount_amount'], 2),
                    '$' . number_format($category['summary']['fee_amount'], 2),
                    '$' . number_format($category['summary']['tax_amount'], 2),
                    '$' . number_format($category['summary']['total_billed'], 2),
                    '$' . number_format($category['summary']['grand_total'], 2),
                    '$' . number_format($category['summary']['balance_due'], 2),
                ]);

                fputcsv($file, []);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }
}
