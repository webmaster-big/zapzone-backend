<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const BOOKING_TOTAL = '<span style="color: #111827; font-weight: 600; float: right;">{{booking_total}}</span>';

    private const PURCHASE_TOTAL = '<span style="color: #111827; font-weight: 600; float: right;">{{purchase_total}}</span>';

    private const EVENT_TOTAL = '<span style="color: #111827; float: right;">{{event_total}}</span>';

    private function patches(): array
    {
        return [
            'booking_confirmation_customer' => [self::BOOKING_TOTAL, '{{booking_fee_note}}'],
            'booking_confirmation_staff' => [self::BOOKING_TOTAL, '{{booking_fee_note}}'],
            'purchase_confirmation_customer' => [self::PURCHASE_TOTAL, '{{purchase_booking_fee_note}}'],
            'event_confirmation_customer' => [self::EVENT_TOTAL, '{{event_booking_fee_note}}'],
        ];
    }

    private function rows(string $key)
    {
        return DB::table('email_notifications')->where('default_key', $key)->orderBy('id')->get(['id', 'body', 'default_body']);
    }

    private function ready(): bool
    {
        return Schema::hasTable('email_notifications') && Schema::hasColumn('email_notifications', 'default_key');
    }

    public function up(): void
    {
        if (! $this->ready()) {
            return;
        }

        foreach ($this->patches() as $key => [$needle, $note]) {
            foreach ($this->rows($key) as $row) {
                $pristine = $row->body !== null && $row->default_body !== null && $row->body === $row->default_body;
                $changes = [];

                if ($row->default_body && ! str_contains($row->default_body, $note) && substr_count($row->default_body, $needle) === 1) {
                    $changes['default_body'] = str_replace($needle, $needle . $note, $row->default_body);
                }

                if ($pristine && ! str_contains($row->body, $note) && substr_count($row->body, $needle) === 1) {
                    $changes['body'] = str_replace($needle, $needle . $note, $row->body);
                }

                if ($changes !== []) {
                    DB::table('email_notifications')->where('id', $row->id)->update($changes);
                }
            }
        }
    }

    public function down(): void
    {
        if (! $this->ready()) {
            return;
        }

        foreach ($this->patches() as $key => [$needle, $note]) {
            foreach ($this->rows($key) as $row) {
                $changes = [];

                foreach (['default_body', 'body'] as $column) {
                    if ($row->{$column} && str_contains($row->{$column}, $needle . $note)) {
                        $changes[$column] = str_replace($needle . $note, $needle, $row->{$column});
                    }
                }

                if ($changes !== []) {
                    DB::table('email_notifications')->where('id', $row->id)->update($changes);
                }
            }
        }
    }
};
