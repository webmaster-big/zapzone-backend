<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Location;
use App\Services\AddOnRuleService;
use App\Support\BookingFee;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BookingFeeController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'location_id' => 'required|integer|min:1',
        ]);

        $percent = BookingFee::percentFor(Location::find($validated['location_id']));
        $staff = app(AddOnRuleService::class)->isStaff($request->user('sanctum'));

        return response()->json([
            'success' => true,
            'data' => [
                'location_id' => (int) $validated['location_id'],
                'percent' => $percent,
                'applies' => ! $staff && (float) $percent > 0,
            ],
        ]);
    }
}
