<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\SmsNotificationController;
use App\Models\Booking;
use App\Models\Company;
use App\Models\Location;
use App\Models\SmsNotification;
use App\Models\User;
use App\Models\Waiver;
use App\Models\WaiverTemplate;
use App\Services\SmsNotificationService;
use App\Services\SmsService;
use App\Services\WaiverService;
use Database\Seeders\DefaultSmsNotificationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class WaiverTextTemplateTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Location $waterford;

    private Location $brighton;

    private User $admin;

    private WaiverTemplate $template;

    private array $texts = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'gmail.enabled' => false,
            'services.resend.enabled' => false,
            'app.frontend_url' => 'https://book.zapzone.test',
            'twilio.sid' => 'AC' . str_repeat('2', 32),
            'twilio.auth_token' => 'test-token',
            'twilio.from_number' => '+18559245172',
        ]);
        Mail::fake();
        $this->withoutMiddleware(ThrottleRequests::class);

        $this->company = Company::create([
            'company_name' => 'Zap Zone',
            'email' => 'admin@zapzone.test',
            'phone' => '5551234567',
            'address' => '123 Main St',
        ]);
        $this->waterford = $this->location('Waterford');
        $this->brighton = $this->location('Brighton');
        $this->admin = $this->user('admin@zapzone.test', 'company_admin', $this->waterford);
        $this->template = WaiverTemplate::create([
            'company_id' => $this->company->id,
            'title' => 'General Activity Waiver',
            'status' => WaiverTemplate::STATUS_ACTIVE,
            'is_default' => true,
            'body_text' => '<p>I release {{company_name}} for {{visit_date}}.</p>',
            'kind' => WaiverTemplate::KIND_STANDARD,
            'assigned_package_ids' => [],
            'electronic_consent_enabled' => true,
        ]);
        app(WaiverService::class)->syncVersion($this->template);
        DefaultSmsNotificationSeeder::seedForCompany($this->company);

        $sms = \Mockery::mock(SmsService::class);
        $sms->shouldReceive('sendSms')->andReturnUsing(function (string $to, string $message) {
            $this->texts[] = ['to' => $to, 'message' => $message];

            return 'SM' . str_repeat('0', 32);
        });
        $service = new SmsNotificationService();
        (new \ReflectionProperty(SmsNotificationService::class, 'smsService'))->setValue($service, $sms);
        $this->app->instance(SmsNotificationService::class, $service);
        $this->app->instance(SmsService::class, $sms);
    }

    private function location(string $name): Location
    {
        return Location::create([
            'company_id' => $this->company->id,
            'name' => $name,
            'address' => '1 Test Way',
            'city' => $name,
            'state' => 'MI',
            'zip_code' => '48327',
            'phone' => '2485551234',
            'email' => strtolower($name) . '@zapzone.test',
            'timezone' => 'America/Detroit',
            'is_active' => true,
        ]);
    }

    private function user(string $email, string $role, Location $location, ?Company $company = null): User
    {
        return User::create([
            'first_name' => 'Staff',
            'last_name' => ucfirst(strtok($email, '@')),
            'email' => $email,
            'password' => bcrypt('secret-password'),
            'role' => $role,
            'company_id' => ($company ?? $this->company)->id,
            'location_id' => $location->id,
            'status' => 'active',
        ]);
    }

    private function waiverText(): SmsNotification
    {
        return SmsNotification::where('company_id', $this->company->id)
            ->where('default_key', SmsNotification::DEFAULT_WAIVER_STAFF_SENT_CUSTOMER)
            ->whereNull('location_id')
            ->firstOrFail();
    }

    private function sendWaiverAt(Location $location, string $phone): array
    {
        $this->texts = [];
        $waiver = Waiver::create([
            'company_id' => $this->company->id,
            'location_id' => $location->id,
            'waiver_template_id' => $this->template->id,
            'waiver_template_version_id' => app(WaiverService::class)->currentVersion($this->template)->id,
            'status' => Waiver::STATUS_PENDING,
            'selected_date' => now()->addDays(3)->toDateString(),
            'adult_phone' => $phone,
            'source' => Waiver::SOURCE_STAFF_SENT,
        ]);

        app(SmsNotificationService::class)->triggerWaiverNotification($waiver, SmsNotification::TRIGGER_WAIVER_STAFF_SENT);

        return $this->texts;
    }

    public function test_a_waiver_text_cannot_be_saved_without_its_link_or_the_business_name(): void
    {
        $text = $this->waiverText();
        $before = $text->body;

        $refused = $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/sms-notifications/{$text->id}", ['body' => 'Please sign your waiver before you come.'])
            ->assertStatus(422);
        $this->assertCount(2, $refused->json('errors.body'));
        $this->assertSame($before, $text->fresh()->body, 'nothing was saved');

        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/sms-notifications/{$text->id}", ['body' => 'Sign before you come: {{waiver_link}}'])
            ->assertStatus(422)
            ->assertJsonPath('errors.body.0', 'Keep {{company_name}} in the message so guests and phone carriers can tell who the text is from.');

        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/sms-notifications/{$text->id}", ['body' => 'Hi from {{ company_name }}! Sign here: {{waiver_link}}'])
            ->assertOk();
        $this->assertSame('Hi from {{ company_name }}! Sign here: {{waiver_link}}', $text->fresh()->body);

        $this->actingAs($this->admin, 'sanctum')->postJson("/api/sms-notifications/{$text->id}/reset-default")->assertOk();
        $this->assertNull($text->fresh()->body);
        $this->assertStringContainsString('{{waiver_link}}', $text->fresh()->getEffectiveBody(), 'the known working default is back');

        $booking = SmsNotification::where('company_id', $this->company->id)->where('default_key', SmsNotification::DEFAULT_BOOKING_CONFIRMATION_CUSTOMER)->firstOrFail();
        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/sms-notifications/{$booking->id}", ['body' => 'See you soon!'])
            ->assertOk();
    }

    public function test_the_preview_shows_the_text_exactly_as_it_will_be_sent_without_sending_it(): void
    {
        $preview = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/sms-notifications/preview', [
                'trigger_type' => SmsNotification::TRIGGER_WAIVER_STAFF_SENT,
                'body' => '{{company_name}}: please sign <b>before</b> your visit: {{waiver_link}}',
            ])
            ->assertOk();

        $sampleLink = 'https://book.zapzone.test/waiver/' . SmsNotificationController::SAMPLE_WAIVER_TOKEN;
        $this->assertSame('Zap Zone: please sign before your visit: ' . $sampleLink, $preview->json('data.message'));
        $this->assertSame(strlen(Waiver::generateUniqueToken()), strlen(SmsNotificationController::SAMPLE_WAIVER_TOKEN), 'the sample link is as long as a real waiver link');
        $this->assertSame(mb_strlen('Zap Zone: please sign before your visit: ' . $sampleLink), $preview->json('data.characters'));
        $this->assertSame(1, $preview->json('data.segments'));
        $this->assertFalse($preview->json('data.unicode'));
        $this->assertSame([], $preview->json('data.problems'));

        $fancy = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/sms-notifications/preview', [
                'trigger_type' => SmsNotification::TRIGGER_WAIVER_STAFF_SENT,
                'body' => '{{company_name}} 🎉 sign here',
            ])
            ->assertOk();
        $this->assertTrue($fancy->json('data.unicode'));
        $this->assertSame(['Keep {{waiver_link}} in the message. It is the link guests tap to sign.'], $fancy->json('data.problems'));

        $this->assertSame([], $this->texts, 'a preview never sends a text');
    }

    public function test_a_location_version_replaces_the_company_text_at_that_location_only(): void
    {
        $text = $this->waiverText();

        $version = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/sms-notifications/{$text->id}/location-versions", ['location_id' => $this->brighton->id])
            ->assertCreated()
            ->assertJsonPath('data.location.name', 'Brighton')
            ->json('data');
        $this->assertSame($text->getEffectiveBody(), $version['body'], 'a new version starts from the company wording');

        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/sms-notifications/{$version['id']}", ['body' => 'Brighton crew: {{company_name}} waiver here {{waiver_link}}'])
            ->assertOk()
            ->assertJsonPath('data.location.name', 'Brighton');

        $brighton = $this->sendWaiverAt($this->brighton, '2485550101');
        $this->assertCount(1, $brighton, 'one text, not one per template');
        $this->assertStringStartsWith('Brighton crew: Zap Zone waiver here https://book.zapzone.test/', $brighton[0]['message']);

        $waterford = $this->sendWaiverAt($this->waterford, '2485550102');
        $this->assertCount(1, $waterford);
        $this->assertStringNotContainsString('Brighton crew', $waterford[0]['message']);
        $this->assertStringContainsString('please complete your waiver before your visit', $waterford[0]['message']);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/sms-notifications/{$text->id}/location-versions", ['location_id' => $this->brighton->id])
            ->assertStatus(409);

        $this->actingAs($this->admin, 'sanctum')->deleteJson("/api/sms-notifications/{$version['id']}")->assertOk();
        $again = $this->sendWaiverAt($this->brighton, '2485550101');
        $this->assertCount(1, $again);
        $this->assertStringContainsString('please complete your waiver before your visit', $again[0]['message'], 'deleting the version brings the company wording back');
    }

    public function test_staff_can_only_make_a_version_for_a_location_they_work_at(): void
    {
        $text = $this->waiverText();
        $manager = $this->user('lead@zapzone.test', 'location_manager', $this->waterford);

        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/sms-notifications/{$text->id}/location-versions", ['location_id' => $this->brighton->id])
            ->assertForbidden();
        $this->actingAs($manager, 'sanctum')
            ->postJson("/api/sms-notifications/{$text->id}/location-versions", ['location_id' => $this->waterford->id])
            ->assertCreated();

        $other = Company::create(['company_name' => 'Other Co', 'email' => 'o@other.test', 'phone' => '5550000000', 'address' => '9 Elm St']);
        $theirs = Location::create(['company_id' => $other->id, 'name' => 'Elsewhere', 'address' => '9 Elm St', 'city' => 'Flint', 'state' => 'MI', 'zip_code' => '48501', 'phone' => '8105550000', 'email' => 'e@other.test', 'timezone' => 'America/Detroit', 'is_active' => true]);
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/sms-notifications/{$text->id}/location-versions", ['location_id' => $theirs->id])
            ->assertStatus(422);

        $booking = SmsNotification::where('company_id', $this->company->id)->where('default_key', SmsNotification::DEFAULT_BOOKING_CONFIRMATION_CUSTOMER)->firstOrFail();
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/sms-notifications/{$booking->id}/location-versions", ['location_id' => $this->brighton->id])
            ->assertStatus(422);

        $options = $this->actingAs($manager, 'sanctum')->getJson('/api/sms-notifications/options')->assertOk();
        $this->assertSame(['Waterford'], array_column($options->json('data.locations'), 'name'));
    }

    public function test_a_location_version_can_only_be_changed_by_staff_at_that_location_and_can_be_restored(): void
    {
        $text = $this->waiverText();
        $version = SmsNotification::findOrFail($this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/sms-notifications/{$text->id}/location-versions", ['location_id' => $this->brighton->id])
            ->assertCreated()
            ->json('data.id'));
        $manager = $this->user('lead@zapzone.test', 'location_manager', $this->waterford);
        $attendant = $this->user('desk@zapzone.test', 'attendant', $this->waterford);
        $wording = 'Hi from {{company_name}}! Sign here: {{waiver_link}}';

        foreach ([$manager, $attendant] as $outsider) {
            $this->actingAs($outsider, 'sanctum')->putJson("/api/sms-notifications/{$version->id}", ['body' => $wording])->assertForbidden();
            $this->actingAs($outsider, 'sanctum')->patchJson("/api/sms-notifications/{$version->id}/toggle-status")->assertForbidden();
            $this->actingAs($outsider, 'sanctum')->deleteJson("/api/sms-notifications/{$version->id}")->assertForbidden();
            $this->actingAs($outsider, 'sanctum')->postJson("/api/sms-notifications/{$version->id}/reset-default")->assertForbidden();
        }
        $this->assertNotNull(SmsNotification::find($version->id), 'another location\'s version is untouched');

        $this->actingAs($this->admin, 'sanctum')->putJson("/api/sms-notifications/{$version->id}", ['body' => $wording, 'location_id' => $this->waterford->id, 'trigger_type' => SmsNotification::TRIGGER_BOOKING_CONFIRMED])->assertOk();
        $version->refresh();
        $this->assertSame($wording, $version->body);
        $this->assertSame($this->brighton->id, (int) $version->location_id, 'a version cannot be moved to another location');
        $this->assertSame($text->trigger_type, $version->trigger_type, 'or turned into another kind of text');

        $listed = collect($this->actingAs($this->admin, 'sanctum')->getJson('/api/sms-notifications')->assertOk()->json('data.data'))->firstWhere('id', $version->id);
        $this->assertTrue($listed['is_body_customized'], 'the page offers Restore for an edited location version');

        $this->actingAs($this->admin, 'sanctum')->postJson("/api/sms-notifications/{$version->id}/reset-default")->assertOk();
        $this->assertSame($version->default_body, $version->fresh()->getEffectiveBody(), 'restore brings back the known working default');
    }

    public function test_changing_only_the_trigger_still_checks_the_waiver_link(): void
    {
        $custom = $this->actingAs($this->admin, 'sanctum')->postJson('/api/sms-notifications', [
            'name' => 'See you soon',
            'trigger_type' => SmsNotification::TRIGGER_BOOKING_CONFIRMED,
            'entity_type' => 'all',
            'body' => 'See you soon!',
            'recipient_types' => ['customer'],
        ])->assertCreated()->json('data.id');

        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/sms-notifications/{$custom}", ['trigger_type' => SmsNotification::TRIGGER_WAIVER_STAFF_SENT])
            ->assertStatus(422)
            ->assertJsonPath('errors.body.0', 'Keep {{waiver_link}} in the message. It is the link guests tap to sign.');
    }

    public function test_the_test_text_fills_in_a_sample_waiver_link(): void
    {
        $text = $this->waiverText();

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/sms-notifications/{$text->id}/send-test", ['phone' => '2485550103'])
            ->assertOk();

        $this->assertCount(1, $this->texts);
        $this->assertStringContainsString('https://book.zapzone.test/waiver/' . SmsNotificationController::SAMPLE_WAIVER_TOKEN, $this->texts[0]['message']);
        $this->assertStringNotContainsString('{{waiver_link}}', $this->texts[0]['message']);
    }

    public function test_a_staff_sent_waiver_without_its_own_location_uses_the_version_for_its_booking_location(): void
    {
        $text = $this->waiverText();
        $version = $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/sms-notifications/{$text->id}/location-versions", ['location_id' => $this->brighton->id])
            ->assertCreated()
            ->json('data');
        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/sms-notifications/{$version['id']}", ['body' => 'Brighton crew: {{company_name}} waiver here {{waiver_link}}'])
            ->assertOk();

        $booking = Booking::create([
            'reference_number' => 'BK' . now()->format('Ymd') . 'WVLOC1',
            'booking_date' => now('America/Detroit')->addDays(3)->toDateString(),
            'booking_time' => '14:00',
            'duration' => 60,
            'duration_unit' => 'minutes',
            'location_id' => $this->brighton->id,
            'participants' => 6,
            'total_amount' => 120,
            'status' => 'confirmed',
            'guest_name' => 'Party Parent',
            'guest_email' => 'parent@example.test',
            'guest_phone' => '2485550110',
        ]);
        $versionId = app(WaiverService::class)->currentVersion($this->template)->id;

        $linked = Waiver::create([
            'company_id' => $this->company->id,
            'location_id' => null,
            'booking_id' => $booking->id,
            'waiver_template_id' => $this->template->id,
            'waiver_template_version_id' => $versionId,
            'status' => Waiver::STATUS_PENDING,
            'selected_date' => now()->addDays(3)->toDateString(),
            'adult_phone' => '2485550111',
            'source' => Waiver::SOURCE_STAFF_SENT,
        ]);
        $this->texts = [];
        app(SmsNotificationService::class)->triggerWaiverNotification($linked, SmsNotification::TRIGGER_WAIVER_STAFF_SENT);
        $this->assertCount(1, $this->texts);
        $this->assertStringStartsWith('Brighton crew: Zap Zone waiver here https://book.zapzone.test/', $this->texts[0]['message'], 'the booking decides the location when the company-wide template gives none');

        $unlinked = Waiver::create([
            'company_id' => $this->company->id,
            'location_id' => null,
            'waiver_template_id' => $this->template->id,
            'waiver_template_version_id' => $versionId,
            'status' => Waiver::STATUS_PENDING,
            'selected_date' => now()->addDays(3)->toDateString(),
            'adult_phone' => '2485550112',
            'source' => Waiver::SOURCE_STAFF_SENT,
        ]);
        $this->texts = [];
        app(SmsNotificationService::class)->triggerWaiverNotification($unlinked, SmsNotification::TRIGGER_WAIVER_STAFF_SENT);
        $this->assertCount(1, $this->texts);
        $this->assertStringNotContainsString('Brighton crew', $this->texts[0]['message'], 'a waiver tied to no location keeps the company wording');
    }

    public function test_a_waiver_link_hidden_inside_angle_brackets_or_a_link_tag_is_refused(): void
    {
        $text = $this->waiverText();
        $message = 'Put {{waiver_link}} on its own, not inside < > or a link tag. Texts are sent as plain text, so anything inside < > is removed and guests would get no link.';

        foreach (['{{company_name}}: sign here <{{waiver_link}}>', '{{company_name}}: <a href="{{waiver_link}}">Sign here</a>'] as $body) {
            $this->actingAs($this->admin, 'sanctum')
                ->putJson("/api/sms-notifications/{$text->id}", ['body' => $body])
                ->assertStatus(422)
                ->assertJsonPath('errors.body.0', $message);

            $this->actingAs($this->admin, 'sanctum')
                ->postJson('/api/sms-notifications/preview', ['trigger_type' => SmsNotification::TRIGGER_WAIVER_STAFF_SENT, 'body' => $body])
                ->assertOk()
                ->assertJsonPath('data.problems.0', $message);
        }

        $this->actingAs($this->admin, 'sanctum')
            ->putJson("/api/sms-notifications/{$text->id}", ['body' => '{{company_name}} waiver:<br>{{waiver_link}}'])
            ->assertOk();
        $sent = $this->sendWaiverAt($this->waterford, '2485550113');
        $this->assertCount(1, $sent);
        $this->assertStringContainsString("Zap Zone waiver:\nhttps://book.zapzone.test/", $sent[0]['message']);
    }

    public function test_every_default_text_previews_with_every_placeholder_filled(): void
    {
        $texts = SmsNotification::where('company_id', $this->company->id)->whereNull('location_id')->get();
        $this->assertNotEmpty($texts);

        foreach ($texts as $text) {
            $preview = $this->actingAs($this->admin, 'sanctum')
                ->postJson('/api/sms-notifications/preview', ['trigger_type' => $text->trigger_type, 'body' => $text->getEffectiveBody()])
                ->assertOk();

            $this->assertStringNotContainsString('{{', (string) $preview->json('data.message'), "{$text->default_key} previews without a raw placeholder");
        }

        $booking = SmsNotification::where('company_id', $this->company->id)->where('default_key', SmsNotification::DEFAULT_BOOKING_CONFIRMATION_CUSTOMER)->firstOrFail();
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/sms-notifications/preview', ['trigger_type' => $booking->trigger_type, 'body' => $booking->getEffectiveBody()])
            ->assertOk()
            ->assertJsonPath('data.message', fn (string $message) => str_contains($message, 'please complete your waiver before you arrive: https://book.zapzone.test/waiver/' . SmsNotificationController::SAMPLE_WAIVER_TOKEN));
    }
}
