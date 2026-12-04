<?php

namespace Tests\Feature;

use App\Models\Attraction;
use App\Models\AttractionPurchase;
use App\Models\Booking;
use App\Models\Company;
use App\Models\Event;
use App\Models\EventPurchase;
use App\Models\Location;
use App\Models\Package;
use App\Models\Payment;
use App\Models\TicketOrder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\TestCase;

class AccountingCardsTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Location $location;

    private User $admin;

    private string $today;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ThrottleRequests::class);
        $this->company = Company::create(['company_name' => 'Zap Zone', 'email' => 'owner@zapzone.test', 'phone' => '5551234567', 'address' => '1 Main St']);
        $this->location = Location::create([
            'company_id' => $this->company->id,
            'name' => 'Taylor',
            'address' => '9751 Telegraph Rd',
            'city' => 'Taylor',
            'state' => 'MI',
            'zip_code' => '48180',
            'phone' => '3132999690',
            'email' => 'taylor@zapzone.test',
            'timezone' => 'America/Detroit',
            'is_active' => true,
        ]);
        $this->admin = $this->staff('owner@zapzone.test', 'company_admin');
        $this->today = now('America/Detroit')->toDateString();
    }

    private function staff(string $email, string $role): User
    {
        return User::create([
            'first_name' => 'Staff',
            'last_name' => ucfirst(strtok($email, '@')),
            'email' => $email,
            'password' => bcrypt('secret-password'),
            'role' => $role,
            'company_id' => $this->company->id,
            'location_id' => $this->location->id,
            'status' => 'active',
        ]);
    }

    private function package(string $category, bool $escapeRoom = false, bool $active = true): Package
    {
        return Package::create([
            'location_id' => $this->location->id,
            'name' => $category . ' Package ' . uniqid(),
            'description' => 'Package',
            'category' => $category,
            'price' => 100,
            'pricing_type' => 'base',
            'min_participants' => 1,
            'max_participants' => 30,
            'duration' => 2,
            'duration_unit' => 'hours',
            'is_active' => $active,
            'is_escape_room' => $escapeRoom,
        ]);
    }

    private function booking(Package $package, float $total, float $paid, string $method = 'authorize.net'): Booking
    {
        return Booking::create([
            'reference_number' => 'BK' . uniqid(),
            'package_id' => $package->id,
            'booking_date' => now('America/Detroit')->addWeek()->toDateString(),
            'booking_time' => '14:00',
            'duration' => 2,
            'duration_unit' => 'hours',
            'location_id' => $this->location->id,
            'participants' => 10,
            'total_amount' => $total,
            'amount_paid' => $paid,
            'status' => 'confirmed',
            'payment_method' => $method,
            'guest_name' => 'Pat Example',
            'guest_email' => 'pat' . uniqid() . '@example.test',
            'guest_phone' => '3135550100',
        ]);
    }

    private function pay(string $type, int $id, float $amount, float $fee = 0, string $method = 'authorize.net', ?string $paidAt = null, string $status = 'completed', ?int $reverses = null, ?string $notes = null): Payment
    {
        return Payment::create([
            'location_id' => $this->location->id,
            'payable_type' => $type,
            'payable_id' => $id,
            'amount' => $amount,
            'booking_fee' => $fee,
            'currency' => 'USD',
            'method' => $method,
            'status' => $status,
            'transaction_id' => 'TX' . uniqid(),
            'reverses_payment_id' => $reverses,
            'notes' => $notes,
            'paid_at' => $paidAt ?? now(),
            'refunded_at' => $status === 'completed' ? null : now(),
        ]);
    }

    private function report(?User $user = null, array $params = []): array
    {
        return $this->actingAs($user ?? $this->admin, 'sanctum')
            ->getJson('/api/accounting-analytics/report?' . http_build_query(array_merge([
                'location_id' => $this->location->id,
                'start_date' => $this->today,
                'view_mode' => 'booked_on',
            ], $params)))
            ->assertOk()
            ->json('data.primary');
    }

    private function detail(string $card, array $params = []): array
    {
        return $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/accounting-analytics/card-detail?' . http_build_query(array_merge([
                'card' => $card,
                'location_id' => $this->location->id,
                'start_date' => $this->today,
                'view_mode' => 'booked_on',
            ], $params)))
            ->assertOk()
            ->json('data');
    }

    private function card(array $primary, string $name): ?array
    {
        return collect($primary['category_cards'])->firstWhere('name', $name);
    }

    public function test_a_50_deposit_with_a_175_fee_shows_once_in_deposits_booking_fee_and_collected(): void
    {
        $booking = $this->booking($this->package('Birthday Parties'), 208.69, 50);
        $this->pay(Payment::TYPE_BOOKING, $booking->id, 50, 1.75);

        $summary = $this->report()['summary'];

        $this->assertEquals(50.00, $summary['deposits']);
        $this->assertEquals(1.75, $summary['booking_fee']);
        $this->assertEquals(51.75, $summary['collected']);
        $this->assertEquals(0.0, $summary['full_payments']);
        $this->assertEquals(0.0, $summary['balance_payments']);
        $this->assertEquals(0.0, $summary['unlinked_paid']);
        $this->assertSame(1, $summary['payment_count']);
        $this->assertEquals(50.00, $summary['grand_total'], 'the old base-only figure is still in the data');
        $this->assertEquals(51.75, $summary['collected_via_gateway'], 'Authorize Payment matches what Authorize.Net took, fee included');
        $this->assertArrayHasKey('gross_sales', $summary, 'removed cards keep their data');
        $this->assertArrayHasKey('fee_amount', $summary);

        $deposits = $this->detail('deposits');
        $this->assertEquals(50.00, $deposits['value']);
        $this->assertCount(1, $deposits['payments']);
        $this->assertSame('deposit', $deposits['payments'][0]['kind']);
        $this->assertEquals(1.75, $deposits['payments'][0]['booking_fee']);
        $this->assertSame(1, $deposits['totals']['payment_count']);

        $collected = $this->detail('collected');
        $this->assertEquals(51.75, $collected['value']);
        $this->assertEquals(51.75, $collected['totals']['collected']);
        $this->assertEquals(1.75, $collected['totals']['booking_fee_charged']);

        $csv = $this->actingAs($this->admin, 'sanctum')
            ->get('/api/accounting-analytics/export?format=csv&view_mode=booked_on&start_date=' . $this->today . '&location_id=' . $this->location->id)
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString('"Collected (incl. booking fees)",$51.75', $csv);
        $this->assertStringContainsString('"Booking Fee",$1.75', $csv);
        $this->assertStringContainsString('Deposits,$50.00', $csv);
        $this->assertStringContainsString('"Gross Sales"', $csv, 'the export keeps the historical rows');
    }

    public function test_the_gateway_net_detail_shows_the_tax_and_fees_that_bring_card_payments_down_to_the_card(): void
    {
        $booking = $this->booking($this->package('Birthday Parties'), 208.69, 50);
        $booking->update(['applied_fees' => [
            ['fee_name' => 'Venue Fee', 'fee_amount' => 10, 'charge_type' => \App\Models\FeeSupport::CHARGE_FEE],
            ['fee_name' => 'Sales Tax', 'fee_amount' => 11.25, 'charge_type' => \App\Models\FeeSupport::CHARGE_TAX],
        ]]);
        $this->pay(Payment::TYPE_BOOKING, $booking->id, 50, 1.75);

        $this->assertEquals(28.75, round((float) $this->report()['summary']['collected_via_gateway_net'], 2));

        $net = $this->detail('collected_via_gateway_net');
        $this->assertEquals(28.75, round((float) $net['value'], 2));
        $this->assertEquals(50.00, $net['totals']['deposits']);
        $this->assertEquals(21.25, $net['totals']['gateway_deductions']);
        $this->assertEquals(
            round((float) $net['value'], 2),
            round($net['totals']['deposits'] + $net['totals']['full_payments'] + $net['totals']['balance_payments'] - $net['totals']['gateway_deductions'], 2),
            'card payments minus the deductions shown add up to the card'
        );
        $this->assertArrayNotHasKey('gateway_deductions', $this->detail('collected_via_gateway')['totals']);
    }

    public function test_paid_in_full_is_not_a_deposit_and_escape_rooms_get_their_own_card(): void
    {
        $escape = $this->package('Birthday Parties', escapeRoom: true);
        $booking = $this->booking($escape, 10.00, 10.00);
        $this->pay(Payment::TYPE_BOOKING, $booking->id, 10.00, 0.35);

        $primary = $this->report();

        $this->assertEquals(0.0, $primary['summary']['deposits'], 'a paid-in-full activity is not a deposit');
        $this->assertEquals(10.00, $primary['summary']['full_payments']);
        $this->assertEquals(10.35, $primary['summary']['collected']);
        $this->assertEquals(10.35, $this->card($primary, 'Escape Room')['collected'], 'escape room bookings belong in Escape Room');

        $detail = $this->detail('category:Escape Room');
        $this->assertCount(1, $detail['records']);
        $this->assertSame('Escape Room', $detail['records'][0]['category']);
        $this->assertSame('full', $detail['payments'][0]['kind']);
    }

    public function test_mixed_categories_and_a_split_cart_order_add_up_to_collected_both_ways(): void
    {
        $party = $this->booking($this->package('Birthday Parties'), 208.69, 208.69);
        $this->pay(Payment::TYPE_BOOKING, $party->id, 50, 1.75, paidAt: now()->subHour());
        $this->pay(Payment::TYPE_BOOKING, $party->id, 158.69, 0, 'card');

        $attraction = Attraction::create(['location_id' => $this->location->id, 'name' => 'Axe Throwing', 'description' => 'Axes', 'category' => 'Activities', 'price' => 20, 'duration' => 30, 'max_capacity' => 20, 'status' => 'active', 'is_active' => true]);
        $event = Event::create(['location_id' => $this->location->id, 'name' => 'Glow Night', 'date_type' => 'one_time', 'start_date' => now()->addDay()->toDateString(), 'time_start' => '18:00', 'time_end' => '22:00', 'interval_minutes' => 60, 'price' => 15, 'is_active' => true]);

        $order = TicketOrder::create([
            'reference_number' => 'ORD' . uniqid(),
            'company_id' => $this->company->id,
            'location_id' => $this->location->id,
            'guest_name' => 'Order Guest',
            'guest_email' => 'order@example.test',
            'purchase_date' => $this->today,
            'item_count' => 2,
            'ticket_count' => 3,
            'subtotal' => 50,
            'total_amount' => 50,
            'amount_paid' => 50,
            'payment_method' => 'authorize.net',
            'status' => 'confirmed',
        ]);
        $line = AttractionPurchase::create(['attraction_id' => $attraction->id, 'ticket_order_id' => $order->id, 'line_position' => 1, 'guest_name' => 'Order Guest', 'guest_email' => 'order@example.test', 'quantity' => 1, 'total_amount' => 20, 'amount_paid' => 20, 'payment_method' => 'authorize.net', 'status' => 'confirmed', 'purchase_date' => $this->today]);
        EventPurchase::create(['reference_number' => 'EV' . uniqid(), 'event_id' => $event->id, 'ticket_order_id' => $order->id, 'line_position' => 2, 'location_id' => $this->location->id, 'guest_name' => 'Order Guest', 'guest_email' => 'order@example.test', 'purchase_date' => now()->addDay()->toDateString(), 'purchase_time' => '18:00', 'quantity' => 2, 'total_amount' => 30, 'amount_paid' => 30, 'payment_method' => 'authorize.net', 'payment_status' => 'paid', 'status' => 'confirmed']);
        $this->pay(Payment::TYPE_TICKET_ORDER, $order->id, 50, 1.75);

        $primary = $this->report();
        $summary = $primary['summary'];

        $this->assertEquals(208.69 + 50 + 3.50, $summary['collected']);
        $this->assertEquals(3.50, $summary['booking_fee']);
        $this->assertEquals(50.00, $summary['deposits']);
        $this->assertEquals(158.69, $summary['balance_payments']);
        $this->assertEquals(50.00, $summary['full_payments'], 'the order was paid in full');
        $this->assertSame(3, $summary['payment_count'], 'unique payment ids: one order payment counts once although it covers two lines');

        $this->assertEqualsWithDelta(
            $summary['collected'],
            $summary['deposits'] + $summary['full_payments'] + $summary['balance_payments'] + $summary['unlinked_paid'] + $summary['booking_fee'],
            0.001,
            'payment-type view adds up to Collected'
        );
        $this->assertEqualsWithDelta($summary['collected'], array_sum(array_column($primary['category_cards'], 'collected')), 0.001, 'category view adds up to Collected');

        $this->assertEquals(20.70, $this->card($primary, 'Activities')['collected'], 'the $1.75 order fee is split 40/60 across the lines');
        $this->assertEquals(31.05, $this->card($primary, 'Events')['collected']);
        $this->assertEquals(210.44, $this->card($primary, 'Birthday Parties')['collected']);

        $activities = $this->detail('category:Activities');
        $this->assertCount(1, $activities['records']);
        $this->assertSame($line->id, $activities['records'][0]['id']);
        $this->assertEquals(20.00, $activities['payments'][0]['in_report_amount']);
        $this->assertEquals(0.70, $activities['payments'][0]['in_report_fee']);
        $this->assertEquals(50.00, $activities['payments'][0]['amount']);
        $this->assertSame($order->reference_number, $activities['payments'][0]['reference']);
    }

    public function test_a_cart_item_without_a_payment_fee_gets_none_of_the_order_fee(): void
    {
        $attraction = Attraction::create(['location_id' => $this->location->id, 'name' => 'Axe Throwing', 'description' => 'Axes', 'category' => 'Activities', 'price' => 20, 'duration' => 30, 'max_capacity' => 20, 'status' => 'active', 'is_active' => true]);
        $event = Event::create(['location_id' => $this->location->id, 'name' => 'Glow Night', 'date_type' => 'one_time', 'start_date' => now()->addDay()->toDateString(), 'time_start' => '18:00', 'time_end' => '22:00', 'interval_minutes' => 60, 'price' => 15, 'is_active' => true]);

        $order = TicketOrder::create([
            'reference_number' => 'ORD' . uniqid(),
            'company_id' => $this->company->id,
            'location_id' => $this->location->id,
            'guest_name' => 'Order Guest',
            'guest_email' => 'order@example.test',
            'purchase_date' => $this->today,
            'item_count' => 2,
            'ticket_count' => 3,
            'subtotal' => 50,
            'total_amount' => 50,
            'amount_paid' => 50,
            'payment_method' => 'authorize.net',
            'status' => 'confirmed',
        ]);
        $line = AttractionPurchase::create(['attraction_id' => $attraction->id, 'ticket_order_id' => $order->id, 'line_position' => 1, 'guest_name' => 'Order Guest', 'guest_email' => 'order@example.test', 'quantity' => 1, 'total_amount' => 20, 'amount_paid' => 20, 'payment_method' => 'authorize.net', 'status' => 'confirmed', 'purchase_date' => $this->today]);
        EventPurchase::create(['reference_number' => 'EV' . uniqid(), 'event_id' => $event->id, 'ticket_order_id' => $order->id, 'line_position' => 2, 'location_id' => $this->location->id, 'guest_name' => 'Order Guest', 'guest_email' => 'order@example.test', 'purchase_date' => now()->addDay()->toDateString(), 'purchase_time' => '18:00', 'quantity' => 2, 'total_amount' => 30, 'amount_paid' => 30, 'payment_method' => 'authorize.net', 'payment_status' => 'paid', 'status' => 'confirmed']);
        $payment = $this->pay(Payment::TYPE_TICKET_ORDER, $order->id, 50, 0.70);
        $payment->update(['booking_fee_lines' => [['fee_support_id' => 1, 'fee_name' => 'Booking Fee', 'percent' => '3.50', 'amount' => 0.70, 'by_line' => ["attraction_purchase:{$line->id}" => 0.70]]]]);

        $primary = $this->report();

        $this->assertEquals(0.70, $primary['summary']['booking_fee']);
        $this->assertEquals(50.70, $primary['summary']['collected']);
        $this->assertEquals(0.70, $this->card($primary, 'Activities')['booking_fee'], 'the 3.5% fee was charged on the attraction only');
        $this->assertEquals(20.70, $this->card($primary, 'Activities')['collected']);
        $this->assertEquals(0.0, $this->card($primary, 'Events')['booking_fee'], 'the event had no payment fee, so Events gets none of the order fee');
        $this->assertEquals(30.00, $this->card($primary, 'Events')['collected']);
        $this->assertEqualsWithDelta($primary['summary']['collected'], array_sum(array_column($primary['category_cards'], 'collected')), 0.001, 'category view still adds up to Collected');

        $gateway = collect($primary['categories'])->keyBy('name');
        $this->assertEquals(20.70, $gateway['Attractions']['summary']['collected_via_gateway']);
        $this->assertEquals(30.00, $gateway['Events']['summary']['collected_via_gateway']);

        $events = $this->detail('category:Events');
        $this->assertEquals(30.00, $events['payments'][0]['in_report_amount']);
        $this->assertEquals(0.0, $events['payments'][0]['in_report_fee']);
        $this->assertEquals(0.0, $events['totals']['booking_fee']);

        $this->pay(Payment::TYPE_TICKET_ORDER, $order->id, 25, 0.35, status: 'refunded', reverses: $payment->id, notes: "Refund from Payment #{$payment->id} ");

        $refunded = $this->report();
        $this->assertEquals(0.35, $this->card($refunded, 'Activities')['booking_fee'], 'a refund takes the fee back from the item that paid it');
        $this->assertEquals(0.0, $this->card($refunded, 'Events')['booking_fee']);
    }

    public function test_refunds_return_fee_shares_and_voided_payments_drop_out(): void
    {
        $booking = $this->booking($this->package('Birthday Parties'), 208.69, 25);
        $deposit = $this->pay(Payment::TYPE_BOOKING, $booking->id, 50, 1.75);
        $this->pay(Payment::TYPE_BOOKING, $booking->id, 25, 0.88, status: 'refunded', reverses: $deposit->id, notes: "Refund from Payment #{$deposit->id} ");

        $voided = $this->booking($this->package('Birthday Parties'), 100, 0);
        $original = $this->pay(Payment::TYPE_BOOKING, $voided->id, 50, 1.75, status: 'voided');
        $this->pay(Payment::TYPE_BOOKING, $voided->id, 50, 1.75, status: 'voided', reverses: $original->id, notes: "Void of Payment #{$original->id}");

        $summary = $this->report()['summary'];
        $this->assertEquals(25.00, $summary['deposits'], 'the refunded half no longer counts');
        $this->assertEquals(0.87, $summary['booking_fee']);
        $this->assertEquals(25.87, $summary['collected']);
        $this->assertEquals(25.87, $summary['collected_via_gateway']);

        $detail = $this->detail('collected');
        $byId = collect($detail['payments'])->keyBy('id');
        $this->assertSame('refund', $byId[$deposit->id]['reversals'][0]['kind']);
        $this->assertEquals(0.88, $byId[$deposit->id]['reversals'][0]['booking_fee']);
        $this->assertSame('void', $byId[$original->id]['reversals'][0]['kind']);
        $this->assertEquals(1.75 + 0.88, $detail['totals']['booking_fee_refunded']);
        $this->assertEquals(25 + 0.88 + 50 + 1.75, $detail['totals']['reversals']);
        $this->assertEquals(0.87, $detail['totals']['booking_fee']);
    }

    public function test_category_cards_follow_the_configured_categories_and_the_same_filters(): void
    {
        $this->package('Birthday Parties');
        $this->package('Retired', active: false);
        Attraction::create(['location_id' => $this->location->id, 'name' => 'Laser Tag', 'description' => 'Tag', 'category' => 'Activities', 'price' => 12, 'duration' => 20, 'max_capacity' => 20, 'status' => 'active', 'is_active' => true]);

        $names = array_column($this->report()['category_cards'], 'name');
        $this->assertContains('Birthday Parties', $names, 'configured categories show even with no sales yet');
        $this->assertContains('Activities', $names);
        $this->assertNotContains('Retired', $names, 'an inactive package does not add a card');

        $booking = $this->booking($this->package('Birthday Parties'), 100, 100);
        $this->pay(Payment::TYPE_BOOKING, $booking->id, 100, 3.50);

        $filtered = $this->report(params: ['category_filter' => 'Activities']);
        $this->assertEquals(0.0, $filtered['summary']['collected'], 'the category filter applies to the new cards too');
        $this->assertEquals(0.0, $this->detail('collected', ['category_filter' => 'Activities'])['totals']['collected']);
    }

    public function test_a_payment_keeps_its_type_when_the_order_changes_later(): void
    {
        $booking = $this->booking($this->package('Birthday Parties'), 100, 100);
        $full = $this->pay(Payment::TYPE_BOOKING, $booking->id, 100, 3.50, paidAt: now()->subHour());
        $this->assertSame('full', $full->fresh()->payment_kind);

        $booking->update(['total_amount' => 120, 'amount_paid' => 120]);
        $balance = $this->pay(Payment::TYPE_BOOKING, $booking->id, 20, 0, 'cash');
        $this->assertSame('balance', $balance->fresh()->payment_kind);

        $summary = $this->report()['summary'];
        $this->assertEquals(100.00, $summary['full_payments'], 'the paid-in-full checkout stays a full payment after staff add to the order');
        $this->assertEquals(20.00, $summary['balance_payments']);
        $this->assertEquals(0.0, $summary['deposits']);
    }

    public function test_events_follow_the_category_filter_and_flagged_smash_rooms_keep_their_name(): void
    {
        $event = Event::create(['location_id' => $this->location->id, 'name' => 'Glow Night', 'date_type' => 'one_time', 'start_date' => now()->addDay()->toDateString(), 'time_start' => '18:00', 'time_end' => '22:00', 'interval_minutes' => 60, 'price' => 15, 'is_active' => true]);
        $tickets = EventPurchase::create(['reference_number' => 'EV' . uniqid(), 'event_id' => $event->id, 'location_id' => $this->location->id, 'guest_name' => 'Event Guest', 'guest_email' => 'event@example.test', 'purchase_date' => now()->addDay()->toDateString(), 'purchase_time' => '18:00', 'quantity' => 2, 'total_amount' => 30, 'amount_paid' => 30, 'payment_method' => 'authorize.net', 'payment_status' => 'paid', 'status' => 'confirmed']);
        $this->pay(Payment::TYPE_EVENT_PURCHASE, $tickets->id, 30, 1.05);

        $smash = $this->booking($this->package('Smash Room', escapeRoom: true), 40, 40);
        $this->pay(Payment::TYPE_BOOKING, $smash->id, 40, 1.40);

        $all = $this->report();
        $this->assertEquals(31.05, $this->card($all, 'Events')['collected']);
        $this->assertEquals(41.40, $this->card($all, 'Smash Room')['collected'], 'a flagged smash room is not counted as an escape room, as on the dashboard');
        $this->assertNull($this->card($all, 'Escape Room') && $this->card($all, 'Escape Room')['collected'] > 0 ? 'escape room has money' : null);

        $filtered = $this->report(params: ['category_filter' => 'Smash Room']);
        $this->assertEquals(41.40, $filtered['summary']['collected'], 'events stay out of another category\'s filter');
        $this->assertSame(['Smash Room'], array_column($filtered['category_cards'], 'name'));

        $eventsOnly = $this->report(params: ['category_filter' => 'Events']);
        $this->assertEquals(31.05, $eventsOnly['summary']['collected']);
    }

    public function test_card_choices_are_per_user_and_never_change_the_figures(): void
    {
        $manager = $this->staff('lead@zapzone.test', 'location_manager');
        $booking = $this->booking($this->package('Birthday Parties'), 208.69, 50);
        $this->pay(Payment::TYPE_BOOKING, $booking->id, 50, 1.75);

        $before = [$this->report($this->admin)['summary'], $this->report($manager)['summary']];

        $this->actingAs($this->admin, 'sanctum')->putJson('/api/accounting-analytics/card-preferences', ['hidden' => ['deposits', 'category:Birthday Parties']])
            ->assertOk()
            ->assertJsonPath('data.hidden', ['deposits', 'category:Birthday Parties']);

        $this->actingAs($this->admin, 'sanctum')->getJson('/api/accounting-analytics/card-preferences')->assertJsonPath('data.hidden', ['deposits', 'category:Birthday Parties']);
        $this->actingAs($manager, 'sanctum')->getJson('/api/accounting-analytics/card-preferences')->assertJsonPath('data.hidden', []);

        $this->assertEquals($before, [$this->report($this->admin)['summary'], $this->report($manager)['summary']], 'hiding cards changes nobody\'s totals');

        $this->actingAs($this->admin, 'sanctum')->putJson('/api/accounting-analytics/card-preferences', ['hidden' => []])->assertJsonPath('data.hidden', []);
        $this->actingAs($this->admin, 'sanctum')->putJson('/api/accounting-analytics/card-preferences', ['hidden' => 'deposits'])->assertStatus(422);
        $this->actingAs($this->admin, 'sanctum')->getJson('/api/accounting-analytics/card-detail?card=bogus&start_date=' . $this->today)->assertStatus(422);
    }
}
