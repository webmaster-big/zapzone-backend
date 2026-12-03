<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Traits\ScopesByAuthUser;
use App\Models\ActivityLog;
use App\Models\DayOffChangeLog;
use App\Models\Location;
use App\Models\User;
use App\Support\CacheGroups;
use App\Support\DataUriImage;
use App\Support\LocationSlug;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

class LocationController extends Controller
{
    use ScopesByAuthUser;

    public function index(): JsonResponse
    {
        $authUser = auth()->user();
        $companyKey = $authUser?->company_id ?? 'all';
        $locKey = ($authUser && in_array($authUser->role, ['location_manager', 'attendant'], true) && $authUser->location_id)
            ? $authUser->location_id
            : 'all';

        $locations = \App\Support\CacheGroups::remember(
            [\App\Support\CacheGroups::LOCATIONS],
            "locations:index:{$companyKey}:{$locKey}",
            \App\Support\CacheGroups::TTL_CATALOG,
            function () use ($authUser) {
                $query = Location::with(['company', 'packages'])->active();
                if ($authUser) {
                    if ($authUser->company_id) {
                        $query->where('company_id', $authUser->company_id);
                    }
                    if (in_array($authUser->role, ['location_manager', 'attendant'], true) && $authUser->location_id) {
                        $query->where('id', $authUser->location_id);
                    }
                }
                return $query->orderBy('name')->get();
            }
        );

        return response()->json([
            'success' => true,
            'data' => $locations,
        ]);
    }

    public function storefront(): JsonResponse
    {
        $locations = CacheGroups::remember(
            [CacheGroups::LOCATIONS],
            'locations:storefront',
            CacheGroups::TTL_CATALOG,
            function () {
                $columns = ['id', 'name', 'slug', 'address', 'city', 'state', 'zip_code', 'phone', 'email'];

                // Coordinates arrived in a later migration than the endpoint. Asking for a column
                // that does not exist yet is a fatal query on MySQL, which would take the whole
                // storefront down in the window between code deploying and migrations running.
                foreach (['latitude', 'longitude', 'logo_path', 'show_on_main_page'] as $optional) {
                    if (Schema::hasColumn('locations', $optional)) {
                        $columns[] = $optional;
                    }
                }

                return Location::active()
                    ->whereNotNull('slug')
                    ->orderBy('name')
                    ->get($columns)
                    ->values();
            }
        );

        return response()->json([
            'success' => true,
            'data' => $locations,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $authUser = $request->user();

        if (!$authUser || $authUser->role !== 'company_admin') {
            return response()->json([
                'success' => false,
                'message' => 'Forbidden: only company admins may create locations',
            ], 403);
        }

        $validated = $request->validate([
            'company_id' => 'sometimes|exists:companies,id',
            'name' => 'required|string|max:255',
            'slug' => [
                'sometimes',
                'nullable',
                'string',
                'max:' . LocationSlug::MAX_LENGTH,
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::notIn(LocationSlug::RESERVED),
                'unique:locations,slug',
            ],
            'latitude' => 'sometimes|nullable|numeric|between:-90,90',
            'longitude' => 'sometimes|nullable|numeric|between:-180,180',
            'address' => 'required|string',
            'city' => 'required|string|max:255',
            'state' => 'required|string|max:255',
            'zip_code' => 'required|string|max:20',
            'phone' => 'required|string|max:20',
            'email' => 'required|email|unique:locations',
            'review_url' => 'sometimes|nullable|url:http,https|max:500',
            'logo_path' => 'sometimes|nullable|string|max:28311552',
            'timezone' => 'string|max:50',
            'is_active' => 'boolean',
            'show_on_main_page' => 'sometimes|required|boolean',
        ], [
            'review_url.url' => 'Enter the full review link, starting with https://',
        ]);

        if (!\App\Support\SchemaSupport::hasColumn('locations', 'review_url')) {
            unset($validated['review_url']);
        }

        if (!\App\Support\SchemaSupport::hasColumn('locations', 'show_on_main_page')) {
            unset($validated['show_on_main_page']);
        }

        if (array_key_exists('logo_path', $validated) && $validated['logo_path'] !== null) {
            try {
                $validated['logo_path'] = $this->storeLogo($validated['logo_path']);
            } catch (\Throwable $e) {
                Log::error('Location logo upload failed', ['error' => $e->getMessage()]);

                return response()->json([
                    'success' => false,
                    'message' => 'Logo upload failed: ' . $e->getMessage(),
                ], 422);
            }
        }

        if ($authUser->company_id) {
            if (isset($validated['company_id']) && (int) $validated['company_id'] !== (int) $authUser->company_id) {
                return response()->json([
                    'success' => false,
                    'message' => 'Forbidden: cannot create a location for another company',
                ], 403);
            }
            $validated['company_id'] = $authUser->company_id;
        } elseif (empty($validated['company_id'])) {
            return response()->json([
                'success' => false,
                'message' => 'company_id is required',
                'errors'  => ['company_id' => ['Required.']],
            ], 422);
        }

        $location = Location::create($validated);
        $location->load(['company', 'packages']);

        return response()->json([
            'success' => true,
            'message' => 'Location created successfully',
            'data' => $location,
        ], 201);
    }

    public function show(Location $location): JsonResponse
    {
        if (!$this->authorizeRecordScope($location, locationCol: 'id', companyCol: 'company_id')) {
            return response()->json(['success' => false, 'message' => 'Forbidden'], 403);
        }

        $location->load(['company', 'packages', 'users']);

        return response()->json([
            'success' => true,
            'data' => $location,
        ]);
    }

    public function update(Request $request, Location $location): JsonResponse
    {
        if (!$this->authorizeRecordScope($location, locationCol: 'id', companyCol: 'company_id')) {
            return response()->json(['success' => false, 'message' => 'Forbidden'], 403);
        }

        $authUser = $request->user();

        if ($authUser && $authUser->role === 'attendant') {
            return response()->json(['success' => false, 'message' => 'Forbidden'], 403);
        }

        $validated = $request->validate([
            'company_id' => 'sometimes|exists:companies,id',
            'name' => 'sometimes|string|max:255',
            'slug' => [
                'sometimes',
                'nullable',
                'string',
                'max:' . LocationSlug::MAX_LENGTH,
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::notIn(LocationSlug::RESERVED),
                'unique:locations,slug,' . $location->id,
            ],
            'latitude' => 'sometimes|nullable|numeric|between:-90,90',
            'longitude' => 'sometimes|nullable|numeric|between:-180,180',
            'address' => 'sometimes|string',
            'city' => 'sometimes|string|max:255',
            'state' => 'sometimes|string|max:255',
            'zip_code' => 'sometimes|string|max:20',
            'phone' => 'sometimes|string|max:20',
            'email' => 'sometimes|email|unique:locations,email,' . $location->id,
            'review_url' => 'sometimes|nullable|url:http,https|max:500',
            'logo_path' => 'sometimes|nullable|string|max:28311552',
            'timezone' => 'sometimes|string|max:50',
            'is_active' => 'boolean',
            'show_on_main_page' => 'sometimes|required|boolean',
            'booking_fee_percent' => 'sometimes|required|numeric|min:0|max:' . \App\Support\BookingFee::MAX_PERCENT . '|decimal:0,2',
        ], [
            'review_url.url' => 'Enter the full review link, starting with https://',
            'booking_fee_percent.max' => 'The booking fee can be at most ' . \App\Support\BookingFee::MAX_PERCENT . '%.',
            'booking_fee_percent.decimal' => 'Use at most two decimals for the booking fee, like 3.5 or 3.25.',
        ]);

        if (array_key_exists('booking_fee_percent', $validated) && ! in_array(\App\Http\Middleware\EnsureStaff::effectiveRole($authUser), ['company_admin', 'admin'], true)) {
            return response()->json(['success' => false, 'message' => 'Only a company admin can change the booking fee.'], 403);
        }

        if (!\App\Support\SchemaSupport::hasColumn('locations', 'booking_fee_percent')) {
            unset($validated['booking_fee_percent']);
        }

        if (!\App\Support\SchemaSupport::hasColumn('locations', 'review_url')) {
            unset($validated['review_url']);
        }

        if (!\App\Support\SchemaSupport::hasColumn('locations', 'show_on_main_page')) {
            unset($validated['show_on_main_page']);
        }

        if (array_key_exists('logo_path', $validated)) {
            try {
                $validated['logo_path'] = $validated['logo_path'] === null
                    ? null
                    : $this->storeLogo($validated['logo_path']);
            } catch (\Throwable $e) {
                Log::error('Location logo upload failed', ['location_id' => $location->id, 'error' => $e->getMessage()]);

                return response()->json([
                    'success' => false,
                    'message' => 'Logo upload failed: ' . $e->getMessage(),
                ], 422);
            }

            $previousLogoPath = $location->logo_path;
        }

        $trackFields = ['name', 'slug', 'address', 'city', 'state', 'zip_code', 'latitude', 'longitude', 'phone', 'email', 'review_url', 'logo_path', 'timezone', 'is_active', 'show_on_main_page', 'booking_fee_percent'];
        $oldValues = array_intersect_key($location->toArray(), array_flip($trackFields));

        // A coordinate typed in by a person is recorded as manual, so the geocoder's own
        // "how exact is this pin" note is never left claiming something it did not produce,
        // and a later run does not quietly replace a correction someone made on purpose.
        if (array_key_exists('latitude', $validated) || array_key_exists('longitude', $validated)) {
            $movedLatitude = array_key_exists('latitude', $validated)
                && (string) $validated['latitude'] !== (string) $location->latitude;
            $movedLongitude = array_key_exists('longitude', $validated)
                && (string) $validated['longitude'] !== (string) $location->longitude;

            if ($movedLatitude || $movedLongitude) {
                $bothCleared = ($validated['latitude'] ?? null) === null
                    && ($validated['longitude'] ?? null) === null;

                $location->geocode_precision = $bothCleared ? null : 'manual';
                $location->geocoded_at = $bothCleared ? null : now();
            }
        }

        $location->update($validated);

        if (isset($previousLogoPath)) {
            $this->discardReplacedLogo($previousLogoPath, $location->logo_path);
        }

        $location->load(['company', 'packages']);

        $newValues = array_intersect_key($location->fresh()->toArray(), array_flip($trackFields));
        $changedFields = array_filter($newValues, fn($v, $k) => ($oldValues[$k] ?? null) != $v, ARRAY_FILTER_USE_BOTH);

        ActivityLog::log(
            action: 'Location Updated',
            category: 'configuration',
            description: "Location '{$location->name}' was updated",
            userId: auth()->id(),
            locationId: $location->id,
            entityType: 'location',
            entityId: $location->id,
            metadata: [
                'updated_by' => [
                    'user_id' => auth()->id(),
                    'name' => $authUser ? $authUser->first_name . ' ' . $authUser->last_name : null,
                    'email' => $authUser?->email,
                ],
                'updated_at' => now()->toIso8601String(),
                'changed_fields' => array_keys($changedFields),
                'previous_values' => array_intersect_key($oldValues, $changedFields),
                'new_values' => $changedFields,
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Location updated successfully',
            'data' => $location,
        ]);
    }

    public function destroy(Location $location): JsonResponse
    {
        if (!$this->authorizeRecordScope($location, locationCol: 'id', companyCol: 'company_id')) {
            return response()->json(['success' => false, 'message' => 'Forbidden'], 403);
        }

        $locationName = $location->name;
        $locationId = $location->id;
        $companyId = $location->company_id;
        $currentUser = auth()->user();

        DB::transaction(function () use ($location, $locationId, $locationName, $currentUser) {
            DayOffChangeLog::recordLocationRemoval(
                [(int) $locationId],
                "the location {$locationName} was deleted",
                $currentUser instanceof User ? $currentUser : null,
                request()->ip(),
            );

            $location->delete();
        });

        ActivityLog::log(
            action: 'Location Deleted',
            category: 'delete',
            description: "Location '{$locationName}' was deleted",
            userId: auth()->id(),
            locationId: null,
            entityType: 'location',
            entityId: $locationId,
            metadata: [
                'deleted_by' => [
                    'user_id' => auth()->id(),
                    'name' => $currentUser ? $currentUser->first_name . ' ' . $currentUser->last_name : null,
                    'email' => $currentUser?->email,
                ],
                'deleted_at' => now()->toIso8601String(),
                'location_details' => [
                    'location_id' => $locationId,
                    'name' => $locationName,
                    'company_id' => $companyId,
                ],
            ]
        );

        return response()->json([
            'success' => true,
            'message' => 'Location deleted successfully',
        ]);
    }

    public function getByCompany(int $companyId): JsonResponse
    {
        if ($scopeError = $this->guardCompanyAccess(null, $companyId)) {
            return $scopeError;
        }

        $query = Location::with(['packages'])
            ->byCompany($companyId)
            ->active();

        $authUser = auth()->user();
        if ($authUser && in_array($authUser->role, ['location_manager', 'attendant'], true) && $authUser->location_id) {
            $query->where('id', $authUser->location_id);
        }

        $locations = $query->orderBy('name')->get();

        return response()->json([
            'success' => true,
            'data' => $locations,
        ]);
    }

    public function toggleStatus(Location $location): JsonResponse
    {
        if (!$this->authorizeRecordScope($location, locationCol: 'id', companyCol: 'company_id')) {
            return response()->json(['success' => false, 'message' => 'Forbidden'], 403);
        }

        $location->update(['is_active' => !$location->is_active]);

        return response()->json([
            'success' => true,
            'message' => 'Location status updated successfully',
            'data' => $location,
        ]);
    }

    public function statistics(Location $location): JsonResponse
    {
        if (!$this->authorizeRecordScope($location, locationCol: 'id', companyCol: 'company_id')) {
            return response()->json(['success' => false, 'message' => 'Forbidden'], 403);
        }

        $stats = [
            'total_packages' => $location->packages()->count(),
            'active_packages' => $location->packages()->where('is_active', true)->count(),
            'total_bookings' => $location->packages()->withCount('bookings')->get()->sum('bookings_count'),
            'recent_bookings' => $location->packages()->whereHas('bookings', function ($query) {
                $query->where('created_at', '>=', now()->subDays(30));
            })->withCount('bookings')->get()->sum('bookings_count'),
        ];

        return response()->json([
            'success' => true,
            'data' => $stats,
        ]);
    }

    public function updateLogo(Request $request, Location $location): JsonResponse
    {
        if (!$this->authorizeRecordScope($location, locationCol: 'id', companyCol: 'company_id')) {
            return response()->json(['success' => false, 'message' => 'Forbidden'], 403);
        }

        $validated = $request->validate([
            'logo_path' => 'present|nullable|string|max:28311552',
        ]);

        try {
            $newLogoPath = $validated['logo_path'] === null
                ? null
                : $this->storeLogo($validated['logo_path']);
        } catch (\Throwable $e) {
            Log::error('Location logo upload failed', ['location_id' => $location->id, 'error' => $e->getMessage()]);

            return response()->json([
                'success' => false,
                'message' => 'Logo upload failed: ' . $e->getMessage(),
            ], 422);
        }

        $previousLogoPath = $location->logo_path;
        $location->update(['logo_path' => $newLogoPath]);
        $this->discardReplacedLogo($previousLogoPath, $newLogoPath);
        $location->load(['company', 'packages']);

        $authUser = $request->user();
        ActivityLog::log(
            action: $newLogoPath === null ? 'Location Logo Removed' : 'Location Logo Updated',
            category: 'configuration',
            description: $newLogoPath === null
                ? "Logo for location '{$location->name}' was removed"
                : "Logo for location '{$location->name}' was updated",
            userId: auth()->id(),
            locationId: $location->id,
            entityType: 'location',
            entityId: $location->id,
            metadata: [
                'updated_by' => [
                    'user_id' => auth()->id(),
                    'name' => $authUser ? $authUser->first_name . ' ' . $authUser->last_name : null,
                    'email' => $authUser?->email,
                ],
                'updated_at' => now()->toIso8601String(),
                'previous_logo_path' => $previousLogoPath,
                'new_logo_path' => $newLogoPath,
            ]
        );

        return response()->json([
            'success' => true,
            'message' => $newLogoPath === null ? 'Location logo removed successfully' : 'Location logo updated successfully',
            'data' => $location,
        ]);
    }

    private function storeLogo(string $image): string
    {
        if (DataUriImage::isDataUri($image)) {
            return DataUriImage::store($image, 'images/location-logos');
        }

        if (strlen($image) > (int) config('media.max_path_length', 2048)) {
            throw new \InvalidArgumentException('Logo must be a base64 image data URI or a stored file path');
        }

        return $image;
    }

    private function discardReplacedLogo(?string $previous, ?string $current): void
    {
        if (!$previous || $previous === $current) {
            return;
        }

        if (!str_starts_with($previous, 'images/location-logos/')) {
            return;
        }

        if (Location::where('logo_path', $previous)->exists()) {
            return;
        }

        $fullPath = storage_path('app/public/' . $previous);
        if (is_file($fullPath)) {
            @unlink($fullPath);
        }
    }
}
