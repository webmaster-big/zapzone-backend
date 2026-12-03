<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Company;
use App\Models\EmailNotification;
use App\Models\Location;
use App\Models\TicketOrder;
use App\Services\EmailNotificationService;
use Database\Seeders\DefaultEmailNotificationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Symfony\Component\Mime\Part\DataPart;
use Tests\TestCase;

class EmailQrInBodyTest extends TestCase
{
    use RefreshDatabase;

    private const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    private Company $company;

    private Location $location;

    private array $written = [];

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

        $this->company = Company::create([
            'company_name' => 'QR Test Co',
            'email' => 'owner@qrtest.test',
            'phone' => '5551234567',
            'address' => '123 Main St',
        ]);
        $this->location = Location::create([
            'company_id' => $this->company->id,
            'name' => 'Taylor | Zap Zone',
            'address' => '9751 Telegraph Rd',
            'city' => 'Taylor',
            'state' => 'MI',
            'zip_code' => '48180',
            'phone' => '3132999690',
            'email' => 'taylor@qrtest.test',
        ]);
        DefaultEmailNotificationSeeder::seedForCompany($this->company);
    }

    protected function tearDown(): void
    {
        foreach ($this->written as $path) {
            @unlink($path);
        }

        parent::tearDown();
    }

    private function storeQr(string $name): string
    {
        $relative = 'qrcodes/' . $name . '_' . uniqid() . '.png';
        $full = storage_path('app/public/' . $relative);
        @mkdir(dirname($full), 0755, true);
        file_put_contents($full, base64_decode(self::PNG));
        $this->written[] = $full;

        return $relative;
    }

    private function booking(?string $qrPath): Booking
    {
        return Booking::create([
            'reference_number' => 'QR' . uniqid(),
            'booking_date' => now('America/Detroit')->addWeek()->toDateString(),
            'booking_time' => '14:00',
            'duration' => 60,
            'duration_unit' => 'minutes',
            'location_id' => $this->location->id,
            'participants' => 4,
            'total_amount' => 120,
            'status' => 'confirmed',
            'guest_name' => 'Test Guest',
            'guest_email' => 'guest@example.test',
            'guest_phone' => '2485550100',
            'qr_code_path' => $qrPath,
        ]);
    }

    private function sentTo(string $email): array
    {
        return Http::recorded(fn (Request $request) => $request->url() === 'https://api.resend.com/emails'
            && in_array($email, $request->data()['to'] ?? [], true))
            ->map(fn (array $pair) => $pair[0]->data())
            ->values()
            ->all();
    }

    private function assertQrInBody(array $payload, string $contentId, string $filename): void
    {
        preg_match_all('/src="cid:([^"]+)"/', $payload['html'], $matches);
        $this->assertContains($contentId, $matches[1], 'the body shows the QR by its content id');

        $attachments = $payload['attachments'] ?? [];
        $contentIds = array_column(array_filter($attachments, fn (array $file) => isset($file['content_id'])), 'content_id');
        foreach ($matches[1] as $cid) {
            $this->assertContains($cid, $contentIds, "cid:{$cid} in the body has an embedded part with exactly that content id");
        }

        $inline = array_values(array_filter($attachments, fn (array $file) => ($file['content_id'] ?? null) === $contentId));
        $this->assertCount(1, $inline);
        $this->assertSame(self::PNG, $inline[0]['content'], 'the embedded part is the stored QR image');
        $this->assertSame('image/png', $inline[0]['content_type']);

        $fallback = array_values(array_filter($attachments, fn (array $file) => ! isset($file['content_id']) && $file['filename'] === $filename));
        $this->assertCount(1, $fallback, 'the PNG is still attached as a fallback');
        $this->assertSame(self::PNG, $fallback[0]['content']);

        $this->assertStringNotContainsString('/storage/qrcodes', $payload['html']);
    }

    public function test_the_booking_confirmation_shows_the_qr_in_the_body_with_a_matching_content_id(): void
    {
        $booking = $this->booking($this->storeQr('qr'));

        app(EmailNotificationService::class)->triggerBookingNotification($booking, EmailNotification::TRIGGER_BOOKING_CONFIRMED);

        $sent = $this->sentTo('guest@example.test');
        $this->assertCount(1, $sent);
        $this->assertQrInBody($sent[0], "booking-qr-{$booking->id}@zapzone", 'booking-qrcode.png');
        $this->assertStringContainsString('alt="Booking QR Code"', $sent[0]['html']);
    }

    public function test_a_template_without_the_qr_gets_the_png_once_and_no_hidden_inline_copy(): void
    {
        EmailNotification::where('company_id', $this->company->id)->where('default_key', 'booking_confirmation_customer')
            ->update(['body' => '<p>See you soon, {{customer_name}}.</p>']);
        $booking = $this->booking($this->storeQr('qr'));

        app(EmailNotificationService::class)->triggerBookingNotification($booking, EmailNotification::TRIGGER_BOOKING_CONFIRMED);

        $sent = $this->sentTo('guest@example.test');
        $this->assertCount(1, $sent);
        $qrFiles = array_values(array_filter($sent[0]['attachments'] ?? [], fn (array $file) => $file['filename'] === 'booking-qrcode.png'));
        $this->assertCount(1, $qrFiles, 'one PNG, not a second unreferenced inline copy');
        $this->assertArrayNotHasKey('content_id', $qrFiles[0]);
    }

    public function test_a_booking_whose_qr_file_is_missing_gets_no_broken_image(): void
    {
        $booking = $this->booking('qrcodes/never-saved.png');

        app(EmailNotificationService::class)->triggerBookingNotification($booking, EmailNotification::TRIGGER_BOOKING_CONFIRMED);

        $sent = $this->sentTo('guest@example.test');
        $this->assertCount(1, $sent);
        $this->assertStringNotContainsString('Booking QR Code', $sent[0]['html']);
        $this->assertStringNotContainsString("cid:booking-qr-{$booking->id}", $sent[0]['html']);
        $this->assertSame([], array_values(array_filter($sent[0]['attachments'] ?? [], fn (array $file) => $file['filename'] === 'booking-qrcode.png')));
    }

    public function test_the_ticket_order_receipt_shows_its_qr_by_content_id_instead_of_a_data_uri(): void
    {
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
            'qr_code' => self::PNG,
        ]);

        app(EmailNotificationService::class)->triggerOrderNotification($order);

        $sent = $this->sentTo('order@example.test');
        $this->assertCount(1, $sent);
        $this->assertQrInBody($sent[0], "order-qr-{$order->id}@zapzone", 'order-qrcode.png');
        $this->assertStringNotContainsString('data:image/png;base64', $sent[0]['html']);
    }

    public function test_without_resend_the_plain_mailer_embeds_the_qr_under_the_same_content_id(): void
    {
        config(['services.resend.enabled' => false, 'mail.default' => 'array']);
        $booking = $this->booking($this->storeQr('qr'));

        app(EmailNotificationService::class)->triggerBookingNotification($booking, EmailNotification::TRIGGER_BOOKING_CONFIRMED);

        $messages = collect(app('mailer')->getSymfonyTransport()->messages())
            ->map(fn ($sent) => $sent->getOriginalMessage())
            ->filter(fn ($email) => collect($email->getTo())->contains(fn ($address) => $address->getAddress() === 'guest@example.test'))
            ->values();
        $this->assertCount(1, $messages);
        $email = $messages[0];
        $contentId = "booking-qr-{$booking->id}@zapzone";

        $this->assertStringContainsString('src="cid:' . $contentId . '"', $email->getHtmlBody());

        $parts = collect($email->getAttachments());
        $inline = $parts->filter(fn (DataPart $part) => $part->hasContentId() && $part->getContentId() === $contentId)->values();
        $this->assertCount(1, $inline);
        $this->assertSame('inline', $inline[0]->getPreparedHeaders()->getHeaderBody('Content-Disposition'));
        $this->assertSame(base64_decode(self::PNG), $inline[0]->getBody());

        $fallback = $parts->filter(fn (DataPart $part) => $part->getPreparedHeaders()->getHeaderBody('Content-Disposition') === 'attachment'
            && $part->getFilename() === 'booking-qrcode.png')->values();
        $this->assertCount(1, $fallback);
    }
}
