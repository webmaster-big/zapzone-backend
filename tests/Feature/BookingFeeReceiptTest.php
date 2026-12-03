<?php

namespace Tests\Feature;

use App\Mail\AttractionPurchaseReceipt;
use App\Models\Attraction;
use App\Models\AttractionPurchase;
use App\Models\Booking;
use App\Models\Company;
use App\Models\Contact;
use App\Models\EmailNotification;
use App\Models\Event;
use App\Models\EventPurchase;
use App\Models\Location;
use App\Models\Payment;
use App\Models\SmsNotification;
use App\Models\TicketOrder;
use App\Services\EmailNotificationService;
use App\Services\SmsNotificationService;
use App\Services\SmsService;
use Database\Seeders\DefaultEmailNotificationSeeder;
use Database\Seeders\DefaultSmsNotificationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\TestCase;

class BookingFeeReceiptTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Location $location;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'gmail.sender_email' => 'bookings@zap-zone.com',
            'gmail.enabled' => false,
            'services.resend.enabled' => true,
            'services.resend.key' => 're_test_key',
            'services.resend.from_address' => null,
            'services.resend.bulk_per_second' => 0,
        ]);
        Http::preventStrayRequests();
        Http::fake(['api.resend.com/*' => Http::response(['id' => 'email-1'], 200)]);
        Sleep::fake();

        $this->company = Company::create(['company_name' => 'Zap Zone', 'email' => 'owner@zapzone.test', 'phone' => '5551234567', 'address' => '1 Main St']);
        $this->location = Location::create([
            'company_id' => $this->company->id,
            'name' => 'Taylor | Zap Zone',
            'address' => '9751 Telegraph Rd',
            'city' => 'Taylor',
            'state' => 'MI',
            'zip_code' => '48180',
            'phone' => '3132999690',
            'email' => 'taylor@zapzone.test',
            'booking_fee_percent' => '3.50',
        ]);
        DefaultEmailNotificationSeeder::seedForCompany($this->company);
    }

    private function sentTo(string $email): array
    {
        return Http::recorded(fn (Request $request) => $request->url() === 'https://api.resend.com/emails'
            && in_array($email, $request->data()['to'] ?? [], true))
            ->map(fn (array $pair) => $pair[0]->data()['html'])
            ->values()
            ->all();
    }

    private function pay(string $type, int $id, float $amount, float $fee, string $status = 'completed', ?int $reverses = null): Payment
    {
        return Payment::create([
            'location_id' => $this->location->id,
            'amount' => $amount,
            'booking_fee' => $fee,
            'currency' => 'USD',
            'method' => 'authorize.net',
            'status' => $status,
            'transaction_id' => 'TXN' . uniqid(),
            'payable_type' => $type,
            'payable_id' => $id,
            'reverses_payment_id' => $reverses,
            'notes' => $reverses ? "Refund from Payment #{$reverses} " : null,
            'paid_at' => now(),
        ]);
    }

    private function booking(string $email, float $paid): Booking
    {
        return Booking::create([
            'reference_number' => 'BK' . uniqid(),
            'booking_date' => now('America/Detroit')->addWeek()->toDateString(),
            'booking_time' => '14:00',
            'duration' => 120,
            'duration_unit' => 'minutes',
            'location_id' => $this->location->id,
            'participants' => 10,
            'total_amount' => 208.69,
            'amount_paid' => $paid,
            'status' => 'confirmed',
            'payment_method' => 'authorize.net',
            'guest_name' => 'Pat Example',
            'guest_email' => $email,
            'guest_phone' => '3135550100',
        ]);
    }

    public function test_the_booking_confirmation_shows_the_fee_and_what_was_paid_with_it(): void
    {
        $booking = $this->booking('fee@example.test', 50);
        $this->pay(Payment::TYPE_BOOKING, $booking->id, 50, 1.75);

        app(EmailNotificationService::class)->triggerBookingNotification($booking, EmailNotification::TRIGGER_BOOKING_CONFIRMED);

        $html = $this->sentTo('fee@example.test')[0];
        $this->assertStringContainsString('$208.69', $html, 'the order total is unchanged');
        $this->assertMatchesRegularExpression('/Booking fee<span[^>]*>\$1\.75</', $html);
        $this->assertMatchesRegularExpression('/Total with booking fee<span[^>]*>\$210\.44</', $html, 'the receipt shows the same total as checkout');
        $this->assertMatchesRegularExpression('/Amount paid \(incl\. booking fee\)<span[^>]*>\$51\.75</', $html);
        $this->assertStringNotContainsString('{{', $html);

        $plain = $this->booking('nofee@example.test', 50);
        $this->pay(Payment::TYPE_BOOKING, $plain->id, 50, 0);
        app(EmailNotificationService::class)->triggerBookingNotification($plain, EmailNotification::TRIGGER_BOOKING_CONFIRMED);

        $plainHtml = $this->sentTo('nofee@example.test')[0];
        $this->assertStringNotContainsString('Booking fee', $plainHtml, 'no fee, no fee lines');
        $this->assertStringNotContainsString('{{', $plainHtml);
    }

    public function test_an_edited_confirmation_without_the_fee_placeholder_still_shows_the_fee(): void
    {
        $row = EmailNotification::where('company_id', $this->company->id)->where('default_key', 'booking_confirmation_customer')->firstOrFail();
        $row->update(['body' => '<p>Thanks {{customer_name}}! Your total is {{booking_total}}.</p>']);

        $booking = $this->booking('edited@example.test', 50);
        $this->pay(Payment::TYPE_BOOKING, $booking->id, 50, 1.75);
        app(EmailNotificationService::class)->triggerBookingNotification($booking, EmailNotification::TRIGGER_BOOKING_CONFIRMED);

        $html = $this->sentTo('edited@example.test')[0];
        $this->assertStringContainsString('Your total is $208.69', $html);
        $this->assertMatchesRegularExpression('/\$208\.69<div[^>]*>Booking fee<span[^>]*>\$1\.75</', $html, 'the fee lines go right after the total the venue chose to show');
        $this->assertMatchesRegularExpression('/Total with booking fee<span[^>]*>\$210\.44</', $html);
        $this->assertMatchesRegularExpression('/Amount paid \(incl\. booking fee\)<span[^>]*>\$51\.75</', $html);

        $plain = $this->booking('edited-nofee@example.test', 50);
        $this->pay(Payment::TYPE_BOOKING, $plain->id, 50, 0);
        app(EmailNotificationService::class)->triggerBookingNotification($plain, EmailNotification::TRIGGER_BOOKING_CONFIRMED);
        $this->assertStringNotContainsString('Booking fee', $this->sentTo('edited-nofee@example.test')[0]);
    }

    public function test_refunded_fee_shares_are_taken_off_what_the_receipt_says_was_paid(): void
    {
        $booking = $this->booking('refunded@example.test', 25);
        $original = $this->pay(Payment::TYPE_BOOKING, $booking->id, 50, 1.75);
        $this->pay(Payment::TYPE_BOOKING, $booking->id, 25, 0.88, 'refunded', $original->id);
        $this->pay(Payment::TYPE_BOOKING, $booking->id, 50, 1.75, 'voided');

        app(EmailNotificationService::class)->triggerBookingNotification($booking, EmailNotification::TRIGGER_BOOKING_CONFIRMED);

        $html = $this->sentTo('refunded@example.test')[0];
        $this->assertMatchesRegularExpression('/Booking fee<span[^>]*>\$0\.87</', $html, 'only the fee still kept is shown; voided rows never count');
        $this->assertMatchesRegularExpression('/Amount paid \(incl\. booking fee\)<span[^>]*>\$25\.87</', $html);
    }

    public function test_the_attraction_and_cart_receipts_show_the_fee_and_the_amount_paid_with_it(): void
    {
        $attraction = Attraction::create([
            'location_id' => $this->location->id,
            'name' => 'Axe Throwing',
            'description' => 'Throw axes',
            'category' => 'Activities',
            'price' => 10,
            'duration' => 30,
            'max_capacity' => 20,
            'status' => 'active',
        ]);
        $purchase = AttractionPurchase::create([
            'attraction_id' => $attraction->id,
            'guest_name' => 'Axe Guest',
            'guest_email' => 'axes@example.test',
            'quantity' => 1,
            'total_amount' => 10,
            'amount_paid' => 10,
            'payment_method' => 'authorize.net',
            'status' => 'confirmed',
            'purchase_date' => now()->toDateString(),
        ]);
        $this->pay(Payment::TYPE_ATTRACTION_PURCHASE, $purchase->id, 10, 0.35);

        $receipt = (new AttractionPurchaseReceipt($purchase))->render();
        $this->assertStringContainsString('Total Amount: $10.00', $receipt);
        $this->assertMatchesRegularExpression('/Booking fee<\/td>\s*<td[^>]*>\$0\.35</', $receipt);
        $this->assertMatchesRegularExpression('/Total with booking fee<\/td>\s*<td[^>]*>\$10\.35</', $receipt, 'the $10 activity receipt shows the $10.35 checkout total');
        $this->assertMatchesRegularExpression('/Amount paid \(incl\. booking fee\)<\/td>\s*<td[^>]*>\$10\.35</', $receipt);

        $order = TicketOrder::create([
            'reference_number' => 'ORD' . uniqid(),
            'company_id' => $this->company->id,
            'location_id' => $this->location->id,
            'guest_name' => 'Order Guest',
            'guest_email' => 'order@example.test',
            'purchase_date' => now('America/Detroit')->toDateString(),
            'item_count' => 1,
            'ticket_count' => 2,
            'subtotal' => 40,
            'total_amount' => 40,
            'amount_paid' => 40,
            'payment_method' => 'authorize.net',
            'status' => 'confirmed',
        ]);
        $this->pay(Payment::TYPE_TICKET_ORDER, $order->id, 40, 1.40);

        app(EmailNotificationService::class)->triggerOrderNotification($order);

        $html = $this->sentTo('order@example.test')[0];
        $this->assertMatchesRegularExpression('/Booking fee<\/td>\s*<td[^>]*>\$1\.40</', $html);
        $this->assertMatchesRegularExpression('/Total with booking fee<\/td>\s*<td[^>]*>\$41\.40</', $html);
        $this->assertMatchesRegularExpression('/Amount paid \(incl\. booking fee\)<\/td>\s*<td[^>]*>\$41\.40</', $html);
    }

    public function test_the_purchase_and_cart_order_texts_show_what_the_card_was_charged(): void
    {
        config([
            'twilio.sid' => 'AC' . str_repeat('2', 32),
            'twilio.auth_token' => 'test-token',
            'twilio.from_number' => '+18559245172',
        ]);
        $texts = [];
        $sms = \Mockery::mock(SmsService::class);
        $sms->shouldReceive('sendSms')->andReturnUsing(function (string $to, string $message) use (&$texts) {
            $texts[] = $message;

            return 'SM' . str_repeat('0', 32);
        });
        $service = new SmsNotificationService();
        (new \ReflectionProperty(SmsNotificationService::class, 'smsService'))->setValue($service, $sms);
        $this->app->instance(SmsNotificationService::class, $service);
        $this->app->instance(SmsService::class, $sms);
        DefaultSmsNotificationSeeder::seedForCompany($this->company);

        $attraction = Attraction::create([
            'location_id' => $this->location->id,
            'name' => 'Axe Throwing',
            'description' => 'Throw axes',
            'category' => 'Activities',
            'price' => 10,
            'duration' => 30,
            'max_capacity' => 20,
            'status' => 'active',
        ]);
        $purchase = AttractionPurchase::create([
            'attraction_id' => $attraction->id,
            'guest_name' => 'Axe Guest',
            'guest_email' => 'axes-text@example.test',
            'guest_phone' => '3135550101',
            'quantity' => 1,
            'total_amount' => 10,
            'amount_paid' => 10,
            'payment_method' => 'authorize.net',
            'status' => 'confirmed',
            'purchase_date' => now()->toDateString(),
        ]);
        $this->pay(Payment::TYPE_ATTRACTION_PURCHASE, $purchase->id, 10, 0.35);

        $service->triggerPurchaseNotification($purchase, SmsNotification::TRIGGER_PURCHASE_CONFIRMED);
        $this->assertNotEmpty($texts, 'the purchase confirmation text went out');
        $this->assertStringContainsString('total $10.35', $texts[0], 'the text shows what the card was charged');

        $texts = [];
        SmsNotification::where('company_id', $this->company->id)
            ->where('trigger_type', SmsNotification::TRIGGER_PURCHASE_CONFIRMED)
            ->update(['body' => 'Paid {{purchase_amount_paid}} plus a {{purchase_booking_fee}} booking fee, total {{purchase_total}}']);
        $service->triggerPurchaseNotification($purchase, SmsNotification::TRIGGER_PURCHASE_CONFIRMED);
        $this->assertNotEmpty($texts);
        $this->assertStringContainsString('Paid $10.00 plus a $0.35 booking fee, total $10.35', $texts[0], 'the amount paid keeps its meaning before the fee, so the fee is never counted twice');

        $texts = [];
        $order = TicketOrder::create([
            'reference_number' => 'ORD' . uniqid(),
            'company_id' => $this->company->id,
            'location_id' => $this->location->id,
            'guest_name' => 'Order Guest',
            'guest_email' => 'order-text@example.test',
            'guest_phone' => '3135550102',
            'purchase_date' => now('America/Detroit')->toDateString(),
            'item_count' => 1,
            'ticket_count' => 2,
            'subtotal' => 40,
            'total_amount' => 40,
            'amount_paid' => 40,
            'payment_method' => 'authorize.net',
            'status' => 'confirmed',
        ]);
        Contact::create([
            'company_id' => $this->company->id,
            'location_id' => $this->location->id,
            'email' => 'order-text@example.test',
            'first_name' => 'Order',
            'last_name' => 'Guest',
            'sms_consent' => true,
        ]);
        $this->pay(Payment::TYPE_TICKET_ORDER, $order->id, 40, 1.40);

        $service->triggerOrderNotification($order);
        $this->assertCount(1, $texts);
        $this->assertStringContainsString(', $41.40. Show this reference', $texts[0]);
    }

    public function test_the_event_confirmation_shows_the_fee(): void
    {
        $event = Event::create([
            'location_id' => $this->location->id,
            'name' => 'Glow Night',
            'date_type' => 'one_time',
            'start_date' => now()->addDay()->toDateString(),
            'time_start' => '18:00',
            'time_end' => '22:00',
            'interval_minutes' => 60,
            'price' => 15,
            'is_active' => true,
        ]);
        $purchase = EventPurchase::create([
            'reference_number' => 'EV' . uniqid(),
            'event_id' => $event->id,
            'location_id' => $this->location->id,
            'guest_name' => 'Event Guest',
            'guest_email' => 'event@example.test',
            'purchase_date' => now()->addDay()->toDateString(),
            'purchase_time' => '18:00',
            'quantity' => 2,
            'total_amount' => 30,
            'amount_paid' => 30,
            'payment_method' => 'authorize.net',
            'payment_status' => 'paid',
            'status' => 'confirmed',
        ]);
        $this->pay(Payment::TYPE_EVENT_PURCHASE, $purchase->id, 30, 1.05);

        app(EmailNotificationService::class)->triggerEventNotification($purchase, EmailNotification::TRIGGER_EVENT_CONFIRMED);

        $html = $this->sentTo('event@example.test')[0];
        $this->assertMatchesRegularExpression('/Booking fee<span[^>]*>\$1\.05</', $html);
        $this->assertMatchesRegularExpression('/Total with booking fee<span[^>]*>\$31\.05</', $html);
        $this->assertMatchesRegularExpression('/Amount paid \(incl\. booking fee\)<span[^>]*>\$31\.05</', $html);
    }

    public function test_the_staff_invoice_shows_the_fee_and_the_card_total(): void
    {
        $booking = $this->booking('invoice@example.test', 50);
        $payment = $this->pay(Payment::TYPE_BOOKING, $booking->id, 50, 1.75);

        $html = view('exports.payment-invoice', [
            'payment' => $payment,
            'payable' => $booking,
            'customer' => null,
            'location' => $this->location,
            'company' => $this->company,
            'companyName' => 'Zap Zone',
            'timezone' => 'America/Detroit',
        ])->render();

        $this->assertMatchesRegularExpression('/Booking fee<\/span>\s*<span[^>]*>\$1\.75</', $html);
        $this->assertMatchesRegularExpression('/Charged to card<\/span>\s*<span[^>]*>\$51\.75</', $html);
    }

    public function test_existing_unedited_templates_get_the_fee_note_and_edited_ones_are_left_alone(): void
    {
        $notes = [
            'booking_confirmation_customer' => '{{booking_fee_note}}',
            'booking_confirmation_staff' => '{{booking_fee_note}}',
            'purchase_confirmation_customer' => '{{purchase_booking_fee_note}}',
            'event_confirmation_customer' => '{{event_booking_fee_note}}',
        ];

        foreach ($notes as $key => $note) {
            $row = DB::table('email_notifications')->where('company_id', $this->company->id)->where('default_key', $key)->first();
            $this->assertNotNull($row, $key);
            $this->assertSame(1, substr_count($row->default_body, $note), "new companies get the note in {$key}");
            $old = str_replace($note, '', $row->default_body);
            DB::table('email_notifications')->where('id', $row->id)->update(['default_body' => $old, 'body' => $old]);
        }

        $edited = DB::table('email_notifications')->where('company_id', $this->company->id)->where('default_key', 'booking_confirmation_customer')->first();
        DB::table('email_notifications')->where('id', $edited->id)->update(['body' => $edited->body . '<p>Our own words</p>']);

        $migration = require database_path('migrations/2026_12_03_000002_add_booking_fee_note_to_receipt_emails.php');
        $migration->up();
        $migration->up();

        foreach ($notes as $key => $note) {
            $row = DB::table('email_notifications')->where('company_id', $this->company->id)->where('default_key', $key)->first();
            $this->assertSame(1, substr_count($row->default_body, $note), "{$key} default body gets the note once");

            if ($key === 'booking_confirmation_customer') {
                $this->assertStringNotContainsString($note, $row->body, 'a template the venue edited is not touched');
                $this->assertStringContainsString('<p>Our own words</p>', $row->body);
            } else {
                $this->assertSame(1, substr_count($row->body, $note), "{$key} unedited body gets the note once");
            }
        }

        $migration->down();

        foreach ($notes as $key => $note) {
            $row = DB::table('email_notifications')->where('company_id', $this->company->id)->where('default_key', $key)->first();
            $this->assertStringNotContainsString($note, $row->default_body);
            $this->assertStringNotContainsString($note, (string) $row->body);
        }
    }
}
