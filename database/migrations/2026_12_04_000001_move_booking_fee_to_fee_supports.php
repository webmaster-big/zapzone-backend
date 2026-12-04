<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('fee_supports') && ! Schema::hasColumn('fee_supports', 'add_on_deposit')) {
            Schema::table('fee_supports', function (Blueprint $table) {
                $table->boolean('add_on_deposit')->default(false)->after('applies_to_all');
            });
        }

        if (Schema::hasTable('payments') && ! Schema::hasColumn('payments', 'booking_fee_lines')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->json('booking_fee_lines')->nullable()->after('booking_fee');
            });
        }

        if (! Schema::hasTable('locations') || ! Schema::hasColumn('locations', 'booking_fee_percent')
            || ! Schema::hasTable('fee_supports') || ! Schema::hasColumn('fee_supports', 'add_on_deposit')) {
            return;
        }

        $converted = [];
        $locations = DB::table('locations')
            ->where('booking_fee_percent', '>', 0)
            ->orderBy('id')
            ->get(['id', 'company_id', 'booking_fee_percent']);

        foreach ($locations as $location) {
            foreach (['package', 'attraction', 'event'] as $entityType) {
                $alreadyMoved = DB::table('fee_supports')
                    ->where('location_id', $location->id)
                    ->where('entity_type', $entityType)
                    ->where('add_on_deposit', true)
                    ->exists();

                if ($alreadyMoved) {
                    continue;
                }

                DB::table('fee_supports')->insert([
                    'company_id' => $location->company_id,
                    'location_id' => $location->id,
                    'fee_name' => 'Booking Fee',
                    'charge_type' => 'fee',
                    'fee_amount' => $location->booking_fee_percent,
                    'fee_calculation_type' => 'percentage',
                    'fee_application_type' => 'additive',
                    'entity_ids' => json_encode([]),
                    'entity_type' => $entityType,
                    'applies_to_all' => true,
                    'add_on_deposit' => true,
                    'is_active' => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $converted[] = ['location_id' => (int) $location->id, 'percent' => (string) $location->booking_fee_percent];
        }

        Log::info('Location booking fees moved to Fee Supports as fees added on the deposit', ['converted' => $converted]);

        Schema::table('locations', function (Blueprint $table) {
            $table->dropColumn('booking_fee_percent');
        });
    }

    public function down(): void
    {
        if (Schema::hasTable('locations') && ! Schema::hasColumn('locations', 'booking_fee_percent')) {
            Schema::table('locations', function (Blueprint $table) {
                $table->decimal('booking_fee_percent', 5, 2)->default(0)->after('show_on_main_page');
            });
        }

        if (Schema::hasTable('payments') && Schema::hasColumn('payments', 'booking_fee_lines')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->dropColumn('booking_fee_lines');
            });
        }

        if (Schema::hasTable('fee_supports') && Schema::hasColumn('fee_supports', 'add_on_deposit')) {
            $depositFees = DB::table('fee_supports')
                ->where('add_on_deposit', true)
                ->get(['id', 'company_id', 'location_id', 'entity_type', 'fee_name', 'fee_amount', 'is_active']);

            if ($depositFees->isNotEmpty()) {
                Log::warning('Fees added on the deposit removed so they are not charged as order fees after the rollback', ['fees' => $depositFees->map(fn ($fee) => (array) $fee)->all()]);
                DB::table('fee_supports')->whereIn('id', $depositFees->pluck('id'))->delete();
            }

            Schema::table('fee_supports', function (Blueprint $table) {
                $table->dropColumn('add_on_deposit');
            });
        }
    }
};
