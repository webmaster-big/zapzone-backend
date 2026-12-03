<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('locations') && ! Schema::hasColumn('locations', 'booking_fee_percent')) {
            Schema::table('locations', function (Blueprint $table) {
                $table->decimal('booking_fee_percent', 5, 2)->default(0)->after('show_on_main_page');
            });
        }

        if (Schema::hasTable('payments') && ! Schema::hasColumn('payments', 'booking_fee')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->decimal('booking_fee', 10, 2)->default(0)->after('amount');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('payments') && Schema::hasColumn('payments', 'booking_fee')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->dropColumn('booking_fee');
            });
        }

        if (Schema::hasTable('locations') && Schema::hasColumn('locations', 'booking_fee_percent')) {
            Schema::table('locations', function (Blueprint $table) {
                $table->dropColumn('booking_fee_percent');
            });
        }
    }
};
