<?php

namespace Tests\Support;

use App\Models\FeeSupport;
use App\Models\Location;

trait DepositFees
{
    protected function depositFees(Location $location, string|float $percent, array $entityTypes = ['package', 'attraction', 'event'], array $overrides = []): array
    {
        return array_map(fn (string $entityType) => FeeSupport::create(array_merge([
            'company_id' => $location->company_id,
            'location_id' => $location->id,
            'fee_name' => 'Booking Fee',
            'charge_type' => FeeSupport::CHARGE_FEE,
            'fee_amount' => $percent,
            'fee_calculation_type' => FeeSupport::CALCULATION_PERCENTAGE,
            'fee_application_type' => FeeSupport::APPLICATION_ADDITIVE,
            'entity_type' => $entityType,
            'entity_ids' => [],
            'applies_to_all' => true,
            'add_on_deposit' => true,
            'is_active' => true,
        ], $overrides)), $entityTypes);
    }
}
