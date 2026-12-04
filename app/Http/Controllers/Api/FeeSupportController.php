<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureStaff;
use App\Models\ActivityLog;
use App\Models\Attraction;
use App\Models\Event;
use App\Models\FeeSupport;
use App\Models\Location;
use App\Models\Package;
use App\Models\User;
use App\Http\Traits\ScopesByAuthUser;
use App\Services\AddOnRuleService;
use App\Support\BookingFee;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class FeeSupportController extends Controller
{
    use ScopesByAuthUser;

    public function index(Request $request): JsonResponse
    {
        try {
            $perPage = min($request->get('per_page', 15), 500);

            $query = FeeSupport::with(['company:id,company_name', 'location:id,name']);

            $authUser = $this->resolveAuthUser($request);
            if ($authUser && $authUser->company_id) {
                $query->where('company_id', $authUser->company_id);
            }
            if ($authUser && in_array($authUser->role, ['location_manager', 'attendant'], true) && $authUser->location_id) {
                $query->where(function ($q) use ($authUser) {
                    $q->where('location_id', $authUser->location_id)
                      ->orWhereNull('location_id');
                });
            }

            if ($request->has('company_id')) {
                $query->byCompany($request->company_id);
            }

            if ($request->has('location_id')) {
                $query->byLocation($request->location_id);
            }

            if ($request->has('entity_type')) {
                $query->where('entity_type', $request->entity_type);
            }

            if ($request->has('fee_calculation_type')) {
                $query->where('fee_calculation_type', $request->fee_calculation_type);
            }

            if ($request->has('fee_application_type')) {
                $query->where('fee_application_type', $request->fee_application_type);
            }

            if ($request->has('is_active')) {
                $query->where('is_active', $request->boolean('is_active'));
            }

            if ($request->has('add_on_deposit') && FeeSupport::hasDepositColumn()) {
                $query->where('add_on_deposit', $request->boolean('add_on_deposit'));
            }

            if ($request->filled('search')) {
                $terms = preg_split('/\s+/', trim((string) $request->search), -1, PREG_SPLIT_NO_EMPTY);
                foreach ($terms as $term) {
                    $like = '%' . $term . '%';
                    $query->where(function ($q) use ($like) {
                        $q->where('fee_name', 'like', $like)
                          ->orWhere('entity_type', 'like', $like);
                    });
                }
            }

            $sortBy = $request->get('sort_by', 'fee_name');
            $sortOrder = strtolower((string) $request->get('sort_order', 'asc'));
            if (!in_array($sortOrder, ['asc', 'desc'], true)) {
                $sortOrder = 'asc';
            }

            $sortable = ['fee_name', 'fee_amount', 'fee_calculation_type', 'fee_application_type', 'entity_type', 'is_active', 'created_at', 'updated_at'];

            if (FeeSupport::hasDepositColumn()) {
                $sortable[] = 'add_on_deposit';
            }

            if (in_array($sortBy, $sortable)) {
                $query->orderBy($sortBy, $sortOrder);
            }

            $feeSupports = $query->paginate($perPage);

            return response()->json([
                'success' => true,
                'data' => [
                    'fee_supports' => $feeSupports->items(),
                    'pagination' => [
                        'current_page' => $feeSupports->currentPage(),
                        'last_page' => $feeSupports->lastPage(),
                        'per_page' => $feeSupports->perPage(),
                        'total' => $feeSupports->total(),
                        'from' => $feeSupports->firstItem(),
                        'to' => $feeSupports->lastItem(),
                    ],
                ],
            ]);
        } catch (\Exception $e) {
            Log::error('Error fetching fee supports', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch fee supports',
                'error' => config('app.debug') ? $e->getMessage() : 'Server error'
            ], 500);
        }
    }

    public function store(Request $request): JsonResponse
    {
        if ($denied = $this->denyFeeChanges($request)) {
            return $denied;
        }

        $companyId = (int) $request->user()->company_id;

        $validated = $request->validate([
            'location_id' => 'nullable|exists:locations,id',
            'fee_name' => 'required|string|max:255',
            'charge_type' => 'sometimes|in:fee,tax',
            'fee_amount' => 'required|numeric|min:0',
            'fee_calculation_type' => 'required|in:fixed,percentage',
            'fee_application_type' => 'required|in:additive,inclusive',
            'entity_ids' => ['nullable', 'array', function ($attribute, $value, $fail) use ($request) {
                if (! $request->boolean('applies_to_all') && empty($value)) {
                    $fail('Select at least one item, or enable "Apply to all".');
                }
            }],
            'entity_ids.*' => 'integer',
            'entity_type' => 'required|in:package,attraction,event,membership',
            'applies_to_all' => 'boolean',
            'add_on_deposit' => 'sometimes|boolean',
            'is_active' => 'boolean',
        ], $this->depositMessages($request->boolean('add_on_deposit')));

        $validated['add_on_deposit'] = filter_var($validated['add_on_deposit'] ?? false, FILTER_VALIDATE_BOOLEAN);

        $this->assertOwnLocation($validated['location_id'] ?? null, $companyId);
        $this->assertDepositFeeRules($validated + ['charge_type' => FeeSupport::CHARGE_FEE]);

        $validated['company_id'] = $companyId;
        $validated = $this->withoutMissingDepositColumn($validated);

        $feeSupport = FeeSupport::create($validated);
        $feeSupport->load(['company:id,company_name', 'location:id,name']);

        $currentUser = $request->user();
        ActivityLog::log(
            action: 'Fee Support Created',
            category: 'create',
            description: "Fee support '{$feeSupport->fee_name}' created",
            userId: $currentUser?->id,
            locationId: $feeSupport->location_id,
            entityType: 'fee_support',
            entityId: $feeSupport->id,
            metadata: [
                'created_by' => [
                    'user_id' => $currentUser?->id,
                    'name' => $currentUser ? $currentUser->first_name . ' ' . $currentUser->last_name : null,
                    'email' => $currentUser?->email,
                ],
                'fee_support_details' => $feeSupport->toArray(),
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Fee support created successfully',
            'data' => $feeSupport,
        ], 201);
    }

    public function show(Request $request, FeeSupport $feeSupport): JsonResponse
    {
        if (! $this->ownsFee($request, $feeSupport)) {
            return $this->feeNotFound();
        }

        $feeSupport->load(['company:id,company_name', 'location:id,name']);

        return response()->json([
            'success' => true,
            'data' => $feeSupport,
        ]);
    }

    public function update(Request $request, $id): JsonResponse
    {
        if ($denied = $this->denyFeeChanges($request)) {
            return $denied;
        }

        $companyId = (int) $request->user()->company_id;
        $feeSupport = FeeSupport::where('company_id', $companyId)->find($id);

        if (! $feeSupport) {
            return $this->feeNotFound();
        }

        $originalName = $feeSupport->fee_name;
        $originalData = $feeSupport->toArray();

        $addsOnDeposit = $request->has('add_on_deposit')
            ? $request->boolean('add_on_deposit')
            : (bool) $feeSupport->add_on_deposit;

        $validated = $request->validate([
            'location_id' => 'sometimes|nullable|exists:locations,id',
            'fee_name' => 'sometimes|string|max:255',
            'charge_type' => 'sometimes|in:fee,tax',
            'fee_amount' => 'sometimes|numeric|min:0',
            'fee_calculation_type' => 'sometimes|in:fixed,percentage',
            'fee_application_type' => 'sometimes|in:additive,inclusive',
            'entity_ids' => 'sometimes|array',
            'entity_ids.*' => 'integer',
            'entity_type' => 'sometimes|in:package,attraction,event,membership',
            'applies_to_all' => 'sometimes|boolean',
            'add_on_deposit' => 'sometimes|boolean',
            'is_active' => 'sometimes|boolean',
        ], $this->depositMessages($addsOnDeposit));

        if (array_key_exists('location_id', $validated)) {
            $this->assertOwnLocation($validated['location_id'], $companyId);
        }

        $this->assertDepositFeeRules(array_merge([
            'charge_type' => $feeSupport->charge_type ?? FeeSupport::CHARGE_FEE,
            'fee_amount' => $feeSupport->fee_amount,
            'fee_calculation_type' => $feeSupport->fee_calculation_type,
            'fee_application_type' => $feeSupport->fee_application_type,
            'entity_type' => $feeSupport->entity_type,
            'add_on_deposit' => (bool) $feeSupport->add_on_deposit,
        ], $validated));

        $feeSupport->update($this->withoutMissingDepositColumn($validated));
        $feeSupport->refresh();
        $feeSupport->load(['company:id,company_name', 'location:id,name']);

        $currentUser = $request->user();
        ActivityLog::log(
            action: 'Fee Support Updated',
            category: 'update',
            description: "Fee support '{$originalName}' updated",
            userId: $currentUser?->id,
            locationId: $feeSupport->location_id,
            entityType: 'fee_support',
            entityId: $feeSupport->id,
            metadata: [
                'updated_by' => [
                    'user_id' => $currentUser?->id,
                    'name' => $currentUser ? $currentUser->first_name . ' ' . $currentUser->last_name : null,
                    'email' => $currentUser?->email,
                ],
                'original' => $originalData,
                'updated' => $feeSupport->toArray(),
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Fee support updated successfully',
            'data' => $feeSupport,
        ]);
    }

    public function destroy(Request $request, FeeSupport $feeSupport): JsonResponse
    {
        if ($denied = $this->denyFeeChanges($request)) {
            return $denied;
        }

        if (! $this->ownsFee($request, $feeSupport)) {
            return $this->feeNotFound();
        }

        $feeName = $feeSupport->fee_name;

        $currentUser = $request->user();
        ActivityLog::log(
            action: 'Fee Support Deleted',
            category: 'delete',
            description: "Fee support '{$feeName}' deleted",
            userId: $currentUser?->id,
            locationId: $feeSupport->location_id,
            entityType: 'fee_support',
            entityId: $feeSupport->id,
            metadata: [
                'deleted_by' => [
                    'user_id' => $currentUser?->id,
                    'name' => $currentUser ? $currentUser->first_name . ' ' . $currentUser->last_name : null,
                    'email' => $currentUser?->email,
                ],
                'fee_support_details' => $feeSupport->toArray(),
            ]
        );

        $feeSupport->delete();

        return response()->json([
            'success' => true,
            'message' => 'Fee support deleted successfully',
        ]);
    }

    public function toggleStatus(Request $request, FeeSupport $feeSupport): JsonResponse
    {
        if ($denied = $this->denyFeeChanges($request)) {
            return $denied;
        }

        if (! $this->ownsFee($request, $feeSupport)) {
            return $this->feeNotFound();
        }

        $feeSupport->is_active = !$feeSupport->is_active;
        $feeSupport->save();

        $status = $feeSupport->is_active ? 'activated' : 'deactivated';

        $currentUser = $request->user();
        ActivityLog::log(
            action: "Fee Support {$status}",
            category: 'update',
            description: "Fee support '{$feeSupport->fee_name}' {$status}",
            userId: $currentUser?->id,
            locationId: $feeSupport->location_id,
            entityType: 'fee_support',
            entityId: $feeSupport->id,
            metadata: [
                'toggled_by' => [
                    'user_id' => $currentUser?->id,
                    'name' => $currentUser ? $currentUser->first_name . ' ' . $currentUser->last_name : null,
                    'email' => $currentUser?->email,
                ],
                'is_active' => $feeSupport->is_active,
            ]
        );

        return response()->json([
            'success' => true,
            'message' => "Fee support {$status} successfully",
            'data' => $feeSupport,
        ]);
    }

    public function getByLocation(Request $request, $locationId): JsonResponse
    {
        $feeSupports = FeeSupport::where('company_id', $request->user()->company_id)
        ->where(function ($q) use ($locationId) {
            $q->where('location_id', $locationId)
              ->orWhereNull('location_id');
        })
        ->when(FeeSupport::hasDepositColumn(), fn ($q) => $q->where('add_on_deposit', false))
        ->active()
        ->get();

        return response()->json([
            'success' => true,
            'data' => $feeSupports,
        ]);
    }

    public function getForEntity(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'entity_type' => 'required|in:package,attraction,event,membership',
            'entity_id' => 'required|integer',
            'base_price' => 'required|numeric|min:0',
            'location_id' => 'nullable|integer|exists:locations,id',
        ]);

        $fees = FeeSupport::getFeesForEntity(
            $validated['entity_type'],
            $validated['entity_id'],
            $validated['location_id'] ?? null
        );

        $breakdown = FeeSupport::getFullPriceBreakdown(
            $validated['entity_type'],
            $validated['entity_id'],
            (float) $validated['base_price'],
            $validated['location_id'] ?? null
        );

        $paymentFees = BookingFee::ratesFor(
            $validated['entity_type'],
            (int) $validated['entity_id'],
            $this->entityLocationId($validated['entity_type'], (int) $validated['entity_id']) ?? ($validated['location_id'] ?? null)
        );

        return response()->json([
            'success' => true,
            'data' => $breakdown + [
                'payment_fees' => $paymentFees,
                'payment_fees_apply' => ! app(AddOnRuleService::class)->isStaff($request->user('sanctum')) && $paymentFees !== [],
            ],
        ]);
    }

    public function bulkDelete(Request $request): JsonResponse
    {
        if ($denied = $this->denyFeeChanges($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'ids' => 'required|array|min:1',
            'ids.*' => 'integer|exists:fee_supports,id',
        ]);

        $companyId = (int) $request->user()->company_id;

        if (FeeSupport::whereIn('id', $validated['ids'])->where('company_id', '!=', $companyId)->exists()) {
            return response()->json([
                'success' => false,
                'message' => 'Some of those fees are not part of your company, so nothing was deleted.',
            ], 403);
        }

        $count = FeeSupport::whereIn('id', $validated['ids'])->where('company_id', $companyId)->delete();

        $currentUser = $request->user();
        ActivityLog::log(
            action: 'Fee Supports Bulk Deleted',
            category: 'delete',
            description: "{$count} fee support(s) deleted",
            userId: $currentUser?->id,
            metadata: [
                'deleted_by' => [
                    'user_id' => $currentUser?->id,
                    'name' => $currentUser ? $currentUser->first_name . ' ' . $currentUser->last_name : null,
                    'email' => $currentUser?->email,
                ],
                'deleted_count' => $count,
                'deleted_ids' => $validated['ids'],
            ]
        );

        return response()->json([
            'success' => true,
            'message' => "{$count} fee support(s) deleted successfully",
        ]);
    }

    private function denyFeeChanges(Request $request): ?JsonResponse
    {
        $user = $request->user();

        if ($user instanceof User && in_array(EnsureStaff::effectiveRole($user), ['company_admin', 'admin'], true)) {
            return null;
        }

        return response()->json([
            'success' => false,
            'message' => 'Only company admins can add or change fees.',
        ], 403);
    }

    private function ownsFee(Request $request, FeeSupport $feeSupport): bool
    {
        $user = $request->user();

        return $user instanceof User
            && $user->company_id !== null
            && (int) $feeSupport->company_id === (int) $user->company_id;
    }

    private function feeNotFound(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => 'That fee could not be found.',
        ], 404);
    }

    private function assertOwnLocation($locationId, int $companyId): void
    {
        if ($locationId === null) {
            return;
        }

        if ((int) Location::whereKey($locationId)->value('company_id') !== $companyId) {
            throw ValidationException::withMessages([
                'location_id' => 'That location is not part of your company.',
            ]);
        }
    }

    private function depositMessages(bool $addsOnDeposit): array
    {
        return $addsOnDeposit ? ['fee_amount.min' => 'Enter a percentage above 0.'] : [];
    }

    private function assertDepositFeeRules(array $fee): void
    {
        if (! filter_var($fee['add_on_deposit'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return;
        }

        $errors = [];

        if (($fee['fee_calculation_type'] ?? null) !== FeeSupport::CALCULATION_PERCENTAGE) {
            $errors['fee_calculation_type'] = 'A fee added on the deposit must be a percentage.';
        }

        if (($fee['fee_application_type'] ?? null) !== FeeSupport::APPLICATION_ADDITIVE) {
            $errors['fee_application_type'] = 'A fee added on the deposit is added on top of the price, not included in it.';
        }

        if (($fee['charge_type'] ?? FeeSupport::CHARGE_FEE) === FeeSupport::CHARGE_TAX) {
            $errors['charge_type'] = "A tax can't be added on the deposit.";
        }

        if (! in_array($fee['entity_type'] ?? null, FeeSupport::PAYMENT_FEE_ENTITY_TYPES, true)) {
            $errors['entity_type'] = 'Fees added on the deposit apply to packages, attractions and events only.';
        }

        $amount = trim((string) ($fee['fee_amount'] ?? ''));

        if (! is_numeric($amount) || (float) $amount <= 0) {
            $errors['fee_amount'] = 'Enter a percentage above 0.';
        } elseif ((float) $amount > BookingFee::MAX_PERCENT) {
            $errors['fee_amount'] = 'A fee added on the deposit can be at most ' . BookingFee::MAX_PERCENT . '%.';
        } elseif (! preg_match('/^\d*(\.\d{0,2})?$/', $amount)) {
            $errors['fee_amount'] = 'Use at most two decimals, like 3.5 or 3.25.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function withoutMissingDepositColumn(array $validated): array
    {
        if (FeeSupport::hasDepositColumn()) {
            return $validated;
        }

        if (! empty($validated['add_on_deposit'])) {
            throw ValidationException::withMessages([
                'add_on_deposit' => 'Fees added on the deposit are not available yet. Please try again in a few minutes.',
            ]);
        }

        unset($validated['add_on_deposit']);

        return $validated;
    }

    private function entityLocationId(string $entityType, int $entityId): ?int
    {
        $locationId = match ($entityType) {
            FeeSupport::ENTITY_PACKAGE => Package::whereKey($entityId)->value('location_id'),
            FeeSupport::ENTITY_ATTRACTION => Attraction::whereKey($entityId)->value('location_id'),
            FeeSupport::ENTITY_EVENT => Event::whereKey($entityId)->value('location_id'),
            default => null,
        };

        return $locationId !== null ? (int) $locationId : null;
    }
}
