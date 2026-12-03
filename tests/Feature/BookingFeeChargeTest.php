<?php

namespace Tests\Feature;

use App\Models\Attraction;
use App\Models\AttractionPurchase;
use App\Models\AuthorizeNetAccount;
use App\Models\Booking;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\FeeSupport;
use App\Models\Location;
use App\Models\Notification;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Room;
use App\Models\TicketOrder;
use App\Models\User;
use App\Services\Payments\AuthorizeNetGateway;
use App\Support\CheckoutToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use net\authorize\api\contract\v1 as AnetAPI;
use net\authorize\api\controller as AnetController;
use Tests\TestCase;

class BookingFeeChargeTest extends TestCase
{
    use RefreshDatabase;

    private BookingFeeGateway $gateway;

    private Company $company;

    private Location $taylor;

    private Location $canton;

    private Package $package;

    private Room $room;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'gmail.enabled' => false,
            'google_calendar.auto_sync' => false,
            'checkout.enforce_charge_within_due' => false,
        ]);
        $this->withoutMiddleware(ThrottleRequests::class);

        $this->gateway = new BookingFeeGateway();
        $this->app->instance(AuthorizeNetGateway::class, $this->gateway);

        $this->company = Company::create(['company_name' => 'Zap Zone', 'email' => 'owner@zapzone.test', 'phone' => '5551234567', 'address' => '1 Main St']);
        $this->taylor = $this->location('Taylor', '3.50');
        $this->canton = $this->location('Canton', '2.25');

        $this->room = Room::create(['location_id' => $this->taylor->id, 'name' => 'Party Room 1', 'capacity' => 30, 'is_available' => true]);
        $this->package = $this->package($this->taylor);
    }

    public function postJson($uri, array $data = [], array $headers = [], $options = 0)
    {
        $this->flushControllers();

        return parent::postJson($uri, $data, $headers, $options);
    }

    public function patchJson($uri, array $data = [], array $headers = [], $options = 0)
    {
        $this->flushControllers();

        return parent::patchJson($uri, $data, $headers, $options);
    }

    public function getJson($uri, array $headers = [], $options = 0)
    {
        $this->flushControllers();

        return parent::getJson($uri, $headers, $options);
    }

    private function flushControllers(): void
    {
        foreach ($this->app['router']->getRoutes() as $route) {
            $route->flushController();
        }
    }

    private function location(string $name, string $rate): Location
    {
        $location = Location::create([
            'company_id' => $this->company->id,
            'name' => $name,
            'address' => '9751 Telegraph Rd',
            'city' => $name,
            'state' => 'MI',
            'zip_code' => '48180',
            'phone' => '3132999690',
            'email' => strtolower($name) . '@zapzone.test',
            'timezone' => 'America/Detroit',
            'is_active' => true,
            'booking_fee_percent' => $rate,
        ]);

        AuthorizeNetAccount::create([
            'location_id' => $location->id,
            'api_login_id' => 'login-' . $name,
            'transaction_key' => 'key-' . $name,
            'public_client_key' => 'client-' . $name,
            'environment' => 'sandbox',
            'is_active' => true,
        ]);

        return $location;
    }

    private function fees(Location $location, string $entityType, int $entityId, array $fees): void
    {
        foreach ($fees as [$name, $type, $amount]) {
            FeeSupport::create([
                'company_id' => $this->company->id,
                'location_id' => $location->id,
                'fee_name' => $name,
                'charge_type' => $type,
                'fee_amount' => $amount,
                'fee_calculation_type' => 'fixed',
                'fee_application_type' => 'additive',
                'entity_type' => $entityType,
                'entity_ids' => [$entityId],
                'applies_to_all' => false,
                'is_active' => true,
            ]);
        }
    }

    private function package(Location $location): Package
    {
        $package = Package::create([
            'location_id' => $location->id,
            'name' => 'Birthday Blast',
            'description' => 'Party',
            'category' => 'Birthday Parties',
            'price' => 187.44,
            'pricing_type' => 'base',
            'min_participants' => 1,
            'max_participants' => 30,
            'duration' => 2,
            'duration_unit' => 'hours',
            'is_active' => true,
        ]);
        $this->fees($location, 'package', $package->id, [['Venue Fee', 'fee', 10.00], ['Sales Tax', 'tax', 11.25]]);

        return $package;
    }

    private function staff(Location $location): User
    {
        return User::create([
            'first_name' => 'Front',
            'last_name' => 'Desk',
            'email' => 'desk.' . uniqid() . '@zapzone.test',
            'password' => bcrypt('secret-password'),
            'role' => 'location_manager',
            'company_id' => $this->company->id,
            'location_id' => $location->id,
            'status' => 'active',
        ]);
    }

    private function feesOf(float $venueFee, float $tax, float $inclusiveTax = 0.0): array
    {
        $fees = [];

        if ($venueFee > 0) {
            $fees[] = ['fee_name' => 'Venue Fee', 'fee_amount' => $venueFee, 'fee_application_type' => 'additive'];
        }

        if ($tax > 0) {
            $fees[] = ['fee_name' => 'Sales Tax', 'fee_amount' => $tax, 'fee_application_type' => 'additive'];
        }

        if ($inclusiveTax > 0) {
            $fees[] = ['fee_name' => 'Sales Tax', 'fee_amount' => $inclusiveTax, 'fee_application_type' => 'inclusive'];
        }

        return $fees;
    }

    private function createBooking(float $total, array $fees, array $overrides = []): int
    {
        return (int) $this->postJson('/api/bookings', array_merge([
            'guest_name' => 'Pat Example',
            'guest_email' => 'guest' . uniqid() . '@example.com',
            'guest_phone' => '3135550100',
            'package_id' => $this->package->id,
            'location_id' => $this->taylor->id,
            'room_id' => $this->room->id,
            'type' => 'package',
            'booking_date' => now()->addDays(5)->toDateString(),
            'booking_time' => '14:00',
            'participants' => 10,
            'duration' => 2,
            'duration_unit' => 'hours',
            'total_amount' => $total,
            'amount_paid' => $total,
            'applied_fees' => $fees ?: null,
            'payment_method' => 'authorize.net',
            'send_email' => false,
        ], $overrides))->assertStatus(201)->json('data.id');
    }

    private function charge(int $payableId, float $amount, ?float $shownFee, string $type = Payment::TYPE_BOOKING, ?Location $location = null)
    {
        $payload = [
            'location_id' => ($location ?? $this->taylor)->id,
            'opaqueData' => ['dataDescriptor' => 'COMMON.ACCEPT.INAPP.PAYMENT', 'dataValue' => 'opaque-token'],
            'amount' => $amount,
            'order_id' => 'BF-' . $payableId,
            'payable_id' => $payableId,
            'payable_type' => $type,
            'send_email' => false,
            'customer' => ['first_name' => 'Pat', 'last_name' => 'Example', 'email' => 'pat@example.com', 'zip' => '48180'],
            'checkout_token' => CheckoutToken::for($type, $payableId),
        ];

        if ($shownFee !== null) {
            $payload['booking_fee'] = $shownFee;
        }

        return $this->postJson('/api/payments/charge', $payload);
    }

    private function approved(string $transId): AnetAPI\CreateTransactionResponse
    {
        $transaction = (new AnetAPI\TransactionResponseType())
            ->setResponseCode('1')
            ->setTransId($transId)
            ->setAuthCode('ABC123')
            ->setAvsResultCode('Y')
            ->setCvvResultCode('M')
            ->setAccountNumber('XXXX2020')
            ->setAccountType('Visa')
            ->setMessages([
                (new AnetAPI\TransactionResponseType\MessagesAType\MessageAType())
                    ->setCode('1')
                    ->setDescription('This transaction has been approved.'),
            ]);

        return (new AnetAPI\CreateTransactionResponse())
            ->setMessages((new AnetAPI\MessagesType())->setResultCode('Ok')->setMessage([
                (new AnetAPI\MessagesType\MessageAType())->setCode('I00001')->setText('Successful.'),
            ]))
            ->setTransactionResponse($transaction);
    }

    private function paymentFor(int $bookingId): Payment
    {
        return Payment::where('payable_type', Payment::TYPE_BOOKING)
            ->where('payable_id', $bookingId)
            ->where('status', 'completed')
            ->latest('id')
            ->firstOrFail();
    }

    public function test_a_guest_deposit_pays_the_fee_on_top_and_the_order_math_stays_before_the_fee(): void
    {
        $bookingId = $this->createBooking(208.69, $this->feesOf(10.00, 11.25));

        $this->gateway->replies[] = $this->approved('60300000001');
        $this->charge($bookingId, 50.00, 1.75)
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('booking_fee', 1.75)
            ->assertJsonPath('charged_amount', 51.75);

        $this->assertSame('51.75', $this->gateway->charged(), 'Authorize.Net is charged the $50.00 deposit plus the $1.75 booking fee');

        $payment = $this->paymentFor($bookingId);
        $this->assertSame('50.00', (string) $payment->amount, 'the payment keeps the deposit as its amount');
        $this->assertSame('1.75', (string) $payment->booking_fee);

        $booking = Booking::findOrFail($bookingId);
        $this->assertSame('208.69', number_format((float) $booking->total_amount, 2, '.', ''), 'the order total is not changed by the fee');
        $this->assertSame('50.00', number_format((float) $booking->amount_paid, 2, '.', ''), 'the fee is not counted as paying off the order');
        $this->assertSame('158.69', number_format((float) $booking->total_amount - (float) $booking->amount_paid, 2, '.', ''), 'the $158.69 balance is unchanged');

        $this->assertStringContainsString('$51.75 (including a $1.75 booking fee)', (string) Notification::where('title', 'Online Payment Received')->latest('id')->value('message'));
    }

    public function test_paid_in_full_uses_the_amount_before_tax_and_other_fees(): void
    {
        $plain = $this->createBooking(10.00, []);
        $this->gateway->replies[] = $this->approved('60300000011');
        $this->charge($plain, 10.00, 0.35)->assertOk()->assertJsonPath('charged_amount', 10.35);
        $this->assertSame('10.35', $this->gateway->charged(), 'a $10 activity paid in full at 3.5% is $10.35');
        $this->assertSame('0.35', (string) $this->paymentFor($plain)->booking_fee);

        $withFees = $this->createBooking(208.69, $this->feesOf(10.00, 11.25), ['booking_time' => '17:00']);
        $this->gateway->replies[] = $this->approved('60300000012');
        $this->charge($withFees, 208.69, 6.56)->assertOk();
        $this->assertSame('215.25', $this->gateway->charged(), 'the fee is 3.5% of $187.44, the order before the $10.00 venue fee and $11.25 tax');

        $inclusive = $this->createBooking(10.00, $this->feesOf(0, 0, 0.60), ['booking_time' => '20:00']);
        $this->gateway->replies[] = $this->approved('60300000013');
        $this->charge($inclusive, 10.00, 0.33)->assertOk();
        $this->assertSame('10.33', $this->gateway->charged(), 'tax already inside the price is left out of the base too');
    }

    public function test_a_later_online_balance_pays_the_fee_only_on_what_is_left_before_tax_and_fees(): void
    {
        $bookingId = $this->createBooking(208.69, $this->feesOf(10.00, 11.25));

        $this->gateway->replies[] = $this->approved('60300000021');
        $this->charge($bookingId, 50.00, 1.75)->assertOk();

        $this->gateway->replies[] = $this->approved('60300000022');
        $this->charge($bookingId, 158.69, 4.81)
            ->assertOk()
            ->assertJsonPath('booking_fee', 4.81);

        $this->assertSame('163.50', $this->gateway->charged(), '3.5% of the $137.44 of the order still unpaid before the venue fee and tax');

        $booking = Booking::findOrFail($bookingId);
        $this->assertSame('208.69', number_format((float) $booking->amount_paid, 2, '.', ''));
        $this->assertSame('paid', $booking->payment_status);
        $this->assertSame('6.56', number_format((float) Payment::where('payable_id', $bookingId)->where('payable_type', Payment::TYPE_BOOKING)->sum('booking_fee'), 2, '.', ''), 'the deposit and balance fees add up to the paid-in-full fee');
    }

    public function test_each_location_charges_its_own_rate_and_a_zero_rate_changes_nothing(): void
    {
        $cantonRoom = Room::create(['location_id' => $this->canton->id, 'name' => 'Canton Room', 'capacity' => 30, 'is_available' => true]);
        $cantonPackage = $this->package($this->canton);
        $cantonBooking = $this->createBooking(208.69, $this->feesOf(10.00, 11.25), [
            'package_id' => $cantonPackage->id,
            'location_id' => $this->canton->id,
            'room_id' => $cantonRoom->id,
        ]);

        $this->gateway->replies[] = $this->approved('60300000031');
        $this->charge($cantonBooking, 50.00, 1.13, Payment::TYPE_BOOKING, $this->canton)->assertOk();
        $this->assertSame('51.13', $this->gateway->charged(), 'Canton charges 2.25%: $50.00 -> $1.13');

        $this->taylor->update(['booking_fee_percent' => 0]);
        $taylorBooking = $this->createBooking(208.69, $this->feesOf(10.00, 11.25));
        $this->gateway->replies[] = $this->approved('60300000032');
        $this->charge($taylorBooking, 50.00, null)
            ->assertOk()
            ->assertJsonPath('booking_fee', 0)
            ->assertJsonPath('charged_amount', 50);
        $this->assertSame(50, $this->gateway->chargedRaw(), 'with the fee off, the exact amount sent is charged as before');
        $this->assertSame('0.00', (string) $this->paymentFor($taylorBooking)->booking_fee);
    }

    public function test_staff_desk_card_payments_never_get_the_fee(): void
    {
        $staff = $this->staff($this->taylor);
        $bookingId = $this->createBooking(208.69, $this->feesOf(10.00, 11.25));

        $this->gateway->replies[] = $this->approved('60300000041');
        $this->actingAs($staff, 'sanctum');
        $this->charge($bookingId, 50.00, null)->assertOk()->assertJsonPath('booking_fee', 0);
        $this->assertSame(50, $this->gateway->chargedRaw());
        $this->assertSame('0.00', (string) $this->paymentFor($bookingId)->booking_fee);

        $this->charge($bookingId, 25.00, 0.88)->assertStatus(422)->assertJsonPath('error_code', 'BOOKING_FEE_CHANGED');
        $this->assertCount(1, $this->gateway->sent, 'a fee a staff payment does not owe is refused before the card is touched');
    }

    public function test_a_guest_cannot_shrink_the_fee_by_claiming_extra_fees_at_checkout(): void
    {
        $forged = $this->createBooking(208.69, [['fee_name' => 'Service', 'fee_amount' => 208.69, 'fee_application_type' => 'inclusive']]);

        $stored = Booking::findOrFail($forged)->applied_fees;
        $this->assertSame([10.0, 11.25], array_map(fn ($fee) => (float) $fee['fee_amount'], $stored), 'the server keeps its own fee list, not the inflated one');

        $this->charge($forged, 50.00, 0)->assertStatus(422)->assertJsonPath('error_code', 'BOOKING_FEE_CHANGED')->assertJsonPath('booking_fee', 1.75);

        $honest = $this->createBooking(208.69, $this->feesOf(10.00, 11.25), ['booking_time' => '17:00']);
        $this->assertSame('Venue Fee', Booking::findOrFail($honest)->applied_fees[0]['fee_name'], 'an honest checkout keeps its own list');
    }

    public function test_a_staff_token_cannot_use_a_fee_mismatch_to_remove_someone_elses_booking(): void
    {
        $other = Company::create(['company_name' => 'Other Co', 'email' => 'o@other.test', 'phone' => '5550000000', 'address' => '9 Elm St']);
        $outsider = User::create([
            'first_name' => 'Other',
            'last_name' => 'Desk',
            'email' => 'desk@other.test',
            'password' => bcrypt('secret-password'),
            'role' => 'attendant',
            'company_id' => $other->id,
            'location_id' => Location::create(['company_id' => $other->id, 'name' => 'Flint', 'address' => '1 Elm', 'city' => 'Flint', 'state' => 'MI', 'zip_code' => '48501', 'phone' => '8105550000', 'email' => 'flint@other.test', 'timezone' => 'America/Detroit', 'is_active' => true])->id,
            'status' => 'active',
        ]);
        $bookingId = $this->createBooking(208.69, $this->feesOf(10.00, 11.25));

        $this->actingAs($outsider, 'sanctum')->postJson('/api/payments/charge', [
            'location_id' => $this->taylor->id,
            'opaqueData' => ['dataDescriptor' => 'x', 'dataValue' => 'x'],
            'amount' => 0.01,
            'payable_id' => $bookingId,
            'payable_type' => Payment::TYPE_BOOKING,
            'booking_fee' => 5,
        ])->assertStatus(422)->assertJsonPath('error_code', 'BOOKING_FEE_CHANGED');

        $this->assertNotNull(Booking::find($bookingId), 'only the guest\'s own fresh checkout is ever released on this path');
        $this->assertSame([], $this->gateway->sent);

        $this->gateway->replies[] = (new AnetAPI\CreateTransactionResponse())
            ->setMessages((new AnetAPI\MessagesType())->setResultCode('Error')->setMessage([
                (new AnetAPI\MessagesType\MessageAType())->setCode('E00027')->setText('The transaction was unsuccessful.'),
            ]))
            ->setTransactionResponse((new AnetAPI\TransactionResponseType())->setResponseCode('2')->setTransId('0')->setErrors([
                (new AnetAPI\TransactionResponseType\ErrorsAType\ErrorAType())->setErrorCode('2')->setErrorText('This transaction has been declined.'),
            ]));
        $this->actingAs($outsider, 'sanctum')->postJson('/api/payments/charge', [
            'location_id' => $this->taylor->id,
            'opaqueData' => ['dataDescriptor' => 'x', 'dataValue' => 'x'],
            'amount' => 0.01,
            'payable_id' => $bookingId,
            'payable_type' => Payment::TYPE_BOOKING,
        ])->assertStatus(400);

        $this->assertNotNull(Booking::find($bookingId), 'a declined charge by another company\'s staff no longer removes the booking');
    }

    public function test_a_fee_that_does_not_match_what_the_guest_saw_is_refused_before_the_card_is_charged(): void
    {
        $stale = $this->createBooking(208.69, $this->feesOf(10.00, 11.25));

        $this->charge($stale, 50.00, null)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'BOOKING_FEE_CHANGED')
            ->assertJsonPath('booking_fee', 1.75)
            ->assertJsonPath('message', 'The booking fee changed while you were checking out, so your card was not charged. Please review the new total and try again.');

        $this->charge($this->createBooking(208.69, $this->feesOf(10.00, 11.25), ['booking_time' => '17:00']), 50.00, 2.00)
            ->assertStatus(422)
            ->assertJsonPath('error_code', 'BOOKING_FEE_CHANGED');

        $this->assertSame([], $this->gateway->sent, 'nothing reaches Authorize.Net');
        $this->assertSame(0, Payment::count());
        $this->assertNull(Booking::find($stale), 'the unpaid checkout is released so the time is free again');

        $rounded = $this->createBooking(208.69, $this->feesOf(10.00, 11.25), ['booking_time' => '20:00']);
        $this->gateway->replies[] = $this->approved('60300000051');
        $this->charge($rounded, 50.00, 1.74)->assertOk()->assertJsonPath('booking_fee', 1.74);
        $this->assertSame('51.74', $this->gateway->charged(), 'a one-cent rounding difference charges what the guest was shown, never more');
    }

    public function test_attraction_purchases_use_the_attractions_location_and_order_before_fees(): void
    {
        $attraction = Attraction::create([
            'location_id' => $this->canton->id,
            'name' => 'Axe Throwing',
            'description' => 'Throw axes',
            'category' => 'Activities',
            'price' => 10,
            'duration' => 30,
            'max_capacity' => 20,
            'status' => 'active',
        ]);
        $this->fees($this->canton, 'attraction', $attraction->id, [['Sales Tax', 'tax', 1.20]]);

        $purchaseId = (int) $this->postJson('/api/attraction-purchases', [
            'attraction_id' => $attraction->id,
            'guest_name' => 'Axe Guest',
            'guest_email' => 'axes@example.com',
            'quantity' => 2,
            'total_amount' => 21.20,
            'amount_paid' => 21.20,
            'applied_fees' => $this->feesOf(0, 1.20),
            'purchase_date' => now()->toDateString(),
            'scheduled_date' => now()->addDay()->toDateString(),
            'scheduled_time' => '18:00',
            'payment_method' => 'authorize.net',
        ])->assertStatus(201)->json('data.id');

        $this->gateway->replies[] = $this->approved('60300000061');
        $this->charge($purchaseId, 21.20, 0.45, Payment::TYPE_ATTRACTION_PURCHASE, $this->canton)->assertOk();

        $this->assertSame('21.65', $this->gateway->charged(), '2.25% of the $20.00 before tax, at the attraction\'s location');
        $payment = Payment::where('payable_type', Payment::TYPE_ATTRACTION_PURCHASE)->where('payable_id', $purchaseId)->firstOrFail();
        $this->assertSame('21.20', (string) $payment->amount);
        $this->assertSame('0.45', (string) $payment->booking_fee);
        $this->assertSame('21.20', number_format((float) AttractionPurchase::findOrFail($purchaseId)->amount_paid, 2, '.', ''));
    }

    public function test_a_customers_purchase_notice_shows_the_total_the_card_was_charged(): void
    {
        $attraction = Attraction::create([
            'location_id' => $this->taylor->id,
            'name' => 'Laser Tag',
            'description' => 'Tag',
            'category' => 'Activities',
            'price' => 10,
            'duration' => 30,
            'max_capacity' => 20,
            'status' => 'active',
        ]);
        $customer = Customer::create([
            'first_name' => 'Casey',
            'last_name' => 'Customer',
            'email' => 'casey@example.com',
            'phone' => '7345550001',
            'password' => Hash::make('secret-password'),
            'status' => 'active',
        ]);
        $purchaseId = (int) $this->postJson('/api/attraction-purchases', [
            'attraction_id' => $attraction->id,
            'guest_name' => 'Casey Customer',
            'guest_email' => 'casey@example.com',
            'quantity' => 1,
            'total_amount' => 10,
            'amount_paid' => 10,
            'purchase_date' => now()->toDateString(),
            'scheduled_date' => now()->addDay()->toDateString(),
            'scheduled_time' => '18:00',
            'payment_method' => 'authorize.net',
        ])->assertStatus(201)->json('data.id');
        AttractionPurchase::whereKey($purchaseId)->update(['customer_id' => $customer->id]);

        $this->gateway->replies[] = $this->approved('60300000071');
        $this->charge($purchaseId, 10, 0.35, Payment::TYPE_ATTRACTION_PURCHASE)->assertOk();

        $this->assertSame('10.35', $this->gateway->charged());
        $this->assertStringContainsString(
            'Total: $10.35 (including a $0.35 booking fee)',
            (string) CustomerNotification::where('customer_id', $customer->id)->where('title', 'Attraction Purchase Confirmed')->value('message')
        );
    }

    public function test_cart_items_in_the_customer_portal_carry_their_share_of_the_order_booking_fee(): void
    {
        $customer = Customer::create([
            'first_name' => 'Pat',
            'last_name' => 'Cart',
            'email' => 'cart.portal@example.com',
            'phone' => '3135550111',
            'password' => Hash::make('secret-password'),
            'status' => 'active',
        ]);
        $order = TicketOrder::create([
            'reference_number' => 'ORD' . now()->format('Ymd') . 'SHARE1',
            'company_id' => $this->company->id,
            'location_id' => $this->taylor->id,
            'customer_id' => $customer->id,
            'guest_name' => 'Pat Cart',
            'guest_email' => 'cart.portal@example.com',
            'purchase_date' => now('America/Detroit')->toDateString(),
            'item_count' => 2,
            'ticket_count' => 3,
            'subtotal' => 46,
            'total_amount' => 46,
            'amount_paid' => 46,
            'payment_method' => 'authorize.net',
            'status' => 'confirmed',
        ]);
        $attraction = Attraction::create([
            'location_id' => $this->taylor->id,
            'name' => 'Axe Throwing',
            'description' => 'Throw axes',
            'category' => 'Activities',
            'price' => 10,
            'duration' => 30,
            'max_capacity' => 20,
            'status' => 'active',
        ]);
        $line = AttractionPurchase::create([
            'attraction_id' => $attraction->id,
            'customer_id' => $customer->id,
            'ticket_order_id' => $order->id,
            'guest_name' => 'Pat Cart',
            'guest_email' => 'cart.portal@example.com',
            'quantity' => 2,
            'total_amount' => 20,
            'amount_paid' => 20,
            'payment_method' => 'authorize.net',
            'status' => 'confirmed',
            'purchase_date' => now()->toDateString(),
        ]);
        $event = \App\Models\Event::create([
            'location_id' => $this->taylor->id,
            'name' => 'Glow Night',
            'date_type' => 'one_time',
            'start_date' => now()->addDay()->toDateString(),
            'time_start' => '18:00',
            'time_end' => '22:00',
            'interval_minutes' => 60,
            'price' => 26,
            'is_active' => true,
        ]);
        $eventLine = \App\Models\EventPurchase::create([
            'reference_number' => 'EV' . uniqid(),
            'event_id' => $event->id,
            'ticket_order_id' => $order->id,
            'customer_id' => $customer->id,
            'location_id' => $this->taylor->id,
            'guest_name' => 'Pat Cart',
            'guest_email' => 'cart.portal@example.com',
            'purchase_date' => now()->addDay()->toDateString(),
            'purchase_time' => '18:00',
            'quantity' => 1,
            'total_amount' => 26,
            'amount_paid' => 26,
            'payment_method' => 'authorize.net',
            'payment_status' => 'paid',
            'status' => 'confirmed',
        ]);
        Payment::create([
            'location_id' => $this->taylor->id,
            'amount' => 46,
            'booking_fee' => 1.58,
            'currency' => 'USD',
            'method' => 'authorize.net',
            'status' => 'completed',
            'transaction_id' => 'TXN-ORDER-SHARE',
            'payable_type' => Payment::TYPE_TICKET_ORDER,
            'payable_id' => $order->id,
            'paid_at' => now(),
        ]);
        $alone = AttractionPurchase::create([
            'attraction_id' => $attraction->id,
            'customer_id' => $customer->id,
            'guest_name' => 'Pat Cart',
            'guest_email' => 'cart.portal@example.com',
            'quantity' => 1,
            'total_amount' => 10,
            'amount_paid' => 10,
            'payment_method' => 'authorize.net',
            'status' => 'confirmed',
            'purchase_date' => now()->toDateString(),
        ]);

        $this->withHeader('Authorization', 'Bearer ' . $customer->createToken('portal')->plainTextToken);
        $attractions = collect($this->getJson('/api/attraction-purchases/customer')->assertOk()->json('data.purchases'))->keyBy('id');
        $events = collect($this->getJson('/api/event-purchases/customer')->assertOk()->json('data.purchases'))->keyBy('id');

        $this->assertEquals(0.69, $attractions[$line->id]['order_booking_fee'], 'the $20 item carries its share of the $1.58 order fee');
        $this->assertEquals(0.89, $events[$eventLine->id]['order_booking_fee'], 'the $26 item carries the rest');
        $this->assertArrayNotHasKey('order_booking_fee', $attractions[$alone->id], 'a purchase outside a cart keeps its own payments');
    }

    public function test_a_repeated_cart_checkout_reports_the_booking_fee_it_already_took(): void
    {
        $order = TicketOrder::create([
            'reference_number' => 'ORD' . now()->format('Ymd') . 'FEE409',
            'company_id' => $this->company->id,
            'location_id' => $this->taylor->id,
            'guest_name' => 'Pat Example',
            'guest_email' => 'repeat@example.com',
            'purchase_date' => now('America/Detroit')->toDateString(),
            'item_count' => 1,
            'ticket_count' => 2,
            'subtotal' => 40,
            'total_amount' => 40,
            'amount_paid' => 40,
            'payment_method' => 'authorize.net',
            'status' => 'confirmed',
        ]);
        Payment::create([
            'location_id' => $this->taylor->id,
            'amount' => 40,
            'booking_fee' => 1.40,
            'currency' => 'USD',
            'method' => 'authorize.net',
            'status' => 'completed',
            'transaction_id' => 'TXN-ORDER-409',
            'payable_type' => Payment::TYPE_TICKET_ORDER,
            'payable_id' => $order->id,
            'paid_at' => now(),
        ]);
        Cache::put('order-checkout:repeat-key-1', $order->id, now()->addHour());

        $this->postJson('/api/ticket-orders', [
            'items' => [['type' => 'attraction', 'id' => 1, 'quantity' => 2]],
            'guest_name' => 'Pat Example',
            'guest_email' => 'repeat@example.com',
            'payment_method' => 'authorize.net',
            'checkout_key' => 'repeat-key-1',
        ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'ALREADY_PURCHASED')
            ->assertJsonPath('data.id', $order->id)
            ->assertJsonPath('booking_fee', 1.4);
    }

    public function test_refunds_return_the_same_share_of_the_fee_and_a_void_returns_all_of_it(): void
    {
        $staff = $this->staff($this->taylor);

        $bookingId = $this->createBooking(208.69, $this->feesOf(10.00, 11.25));
        $this->gateway->replies[] = $this->approved('60300000071');
        $this->charge($bookingId, 50.00, 1.75)->assertOk();
        $payment = $this->paymentFor($bookingId);

        $voidBooking = $this->createBooking(208.69, $this->feesOf(10.00, 11.25), ['booking_time' => '17:00']);
        $this->gateway->replies[] = $this->approved('60300000081');
        $this->charge($voidBooking, 50.00, 1.75)->assertOk();
        $toVoid = $this->paymentFor($voidBooking);

        $this->actingAs($staff, 'sanctum');

        $this->gateway->replies[] = $this->approved('60300000072');
        $this->patchJson("/api/payments/{$payment->id}/refund", ['amount' => 25.00, 'cancel' => false])
            ->assertOk()
            ->assertJsonPath('refund_amount', 25)
            ->assertJsonPath('booking_fee_refunded', 0.88)
            ->assertJsonPath('card_refund_amount', 25.88);
        $this->assertSame('25.88', $this->gateway->charged(), 'half the deposit returns half the fee, rounded to the cent');
        $this->assertSame('refundTransaction', $this->gateway->lastType());

        $this->gateway->replies[] = $this->approved('60300000073');
        $this->patchJson("/api/payments/{$payment->id}/refund", ['amount' => 25.00, 'cancel' => false])
            ->assertOk()
            ->assertJsonPath('booking_fee_refunded', 0.87);
        $this->assertSame('25.87', $this->gateway->charged(), 'the last refund returns the rest of the fee, so the whole $1.75 comes back');

        $refunds = Payment::where('status', 'refunded')->where('reverses_payment_id', $payment->id)->get();
        $this->assertSame('50.00', number_format((float) $refunds->sum('amount'), 2, '.', ''));
        $this->assertSame('1.75', number_format((float) $refunds->sum('booking_fee'), 2, '.', ''));
        $this->assertStringContainsString('$25.88 (including a $0.88 booking fee)', (string) CustomerNotification::where('title', 'Partial Refund Processed')->orderBy('id')->value('message') . (string) Notification::where('title', 'Partial Refund Processed')->orderBy('id')->value('message'));

        $this->gateway->replies[] = $this->approved('60300000082');
        $this->patchJson("/api/payments/{$toVoid->id}/void")
            ->assertOk()
            ->assertJsonPath('booking_fee_voided', 1.75);
        $this->assertSame('voidTransaction', $this->gateway->lastType());

        $voidRow = Payment::where('status', 'voided')->where('reverses_payment_id', $toVoid->id)->firstOrFail();
        $this->assertSame('50.00', (string) $voidRow->amount);
        $this->assertSame('1.75', (string) $voidRow->booking_fee);
    }

    public function test_the_booking_site_reads_the_rate_and_staff_are_told_it_does_not_apply(): void
    {
        $this->getJson("/api/booking-fee?location_id={$this->taylor->id}")
            ->assertOk()
            ->assertJsonPath('data.percent', '3.50')
            ->assertJsonPath('data.applies', true);

        $this->getJson("/api/booking-fee?location_id={$this->canton->id}")
            ->assertJsonPath('data.percent', '2.25');

        $this->canton->update(['booking_fee_percent' => 0]);
        $this->getJson("/api/booking-fee?location_id={$this->canton->id}")
            ->assertJsonPath('data.percent', '0.00')
            ->assertJsonPath('data.applies', false);

        $this->actingAs($this->staff($this->taylor), 'sanctum');
        $this->getJson("/api/booking-fee?location_id={$this->taylor->id}")
            ->assertJsonPath('data.percent', '3.50')
            ->assertJsonPath('data.applies', false);

        $this->getJson('/api/booking-fee')->assertStatus(422);
    }
}

class BookingFeeGateway extends AuthorizeNetGateway
{
    public array $replies = [];

    public array $sent = [];

    public function execute(AnetController\base\ApiOperationBase $controller, string $environment)
    {
        $apiRequest = \Closure::bind(fn () => $this->apiRequest, $controller, AnetController\base\ApiOperationBase::class)();
        $transaction = method_exists($apiRequest, 'getTransactionRequest') ? $apiRequest->getTransactionRequest() : null;

        $this->sent[] = [
            'type' => $transaction?->getTransactionType(),
            'amount' => $transaction?->getAmount(),
            'ref' => $transaction?->getRefTransId(),
        ];

        if ($this->replies === []) {
            throw new \RuntimeException('The fake gateway was called with no reply queued');
        }

        return array_shift($this->replies);
    }

    public function charged(): string
    {
        return number_format((float) (end($this->sent)['amount'] ?? 0), 2, '.', '');
    }

    public function chargedRaw(): mixed
    {
        return end($this->sent)['amount'] ?? null;
    }

    public function lastType(): ?string
    {
        return end($this->sent)['type'] ?? null;
    }
}
