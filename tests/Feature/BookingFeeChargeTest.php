<?php

namespace Tests\Feature;

use App\Models\Attraction;
use App\Models\AttractionPurchase;
use App\Models\AuthorizeNetAccount;
use App\Models\Booking;
use App\Models\Company;
use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\Event;
use App\Models\EventPurchase;
use App\Models\FeeSupport;
use App\Models\Location;
use App\Models\Notification;
use App\Models\Package;
use App\Models\Payment;
use App\Models\Room;
use App\Models\TicketOrder;
use App\Models\User;
use App\Services\Payments\AuthorizeNetGateway;
use App\Support\BookingFee;
use App\Support\CheckoutToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use net\authorize\api\contract\v1 as AnetAPI;
use net\authorize\api\controller as AnetController;
use Tests\Support\DepositFees;
use Tests\TestCase;

class BookingFeeChargeTest extends TestCase
{
    use DepositFees;
    use RefreshDatabase;

    private BookingFeeGateway $gateway;

    private Company $company;

    private Location $taylor;

    private Location $canton;

    private array $taylorFees;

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
        $this->taylor = $this->location('Taylor');
        $this->canton = $this->location('Canton');
        $this->taylorFees = $this->depositFees($this->taylor, '3.50');
        $this->depositFees($this->canton, '2.25');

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

    private function location(string $name, ?Company $company = null): Location
    {
        $location = Location::create([
            'company_id' => ($company ?? $this->company)->id,
            'name' => $name,
            'address' => '9751 Telegraph Rd',
            'city' => $name,
            'state' => 'MI',
            'zip_code' => '48180',
            'phone' => '3132999690',
            'email' => strtolower($name) . '@zapzone.test',
            'timezone' => 'America/Detroit',
            'is_active' => true,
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
        $this->assertEquals([['fee_support_id' => $this->taylorFees[0]->id, 'fee_name' => 'Booking Fee', 'percent' => '3.50', 'amount' => 1.75]], $payment->booking_fee_lines, 'the fee is stored under its own name');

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

    public function test_each_location_charges_its_own_rate_and_an_inactive_fee_changes_nothing(): void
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

        FeeSupport::whereKey(array_map(fn (FeeSupport $fee) => $fee->id, $this->taylorFees))->update(['is_active' => false]);
        $taylorBooking = $this->createBooking(208.69, $this->feesOf(10.00, 11.25));
        $this->gateway->replies[] = $this->approved('60300000032');
        $this->charge($taylorBooking, 50.00, null)
            ->assertOk()
            ->assertJsonPath('booking_fee', 0)
            ->assertJsonPath('charged_amount', 50);
        $this->assertSame(50, $this->gateway->chargedRaw(), 'with the fee off, the exact amount sent is charged as before');
        $this->assertSame('0.00', (string) $this->paymentFor($taylorBooking)->booking_fee);
        $this->assertNull($this->paymentFor($taylorBooking)->booking_fee_lines);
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
        $this->assertEquals(
            [['fee_support_id' => $this->taylorFees[1]->id, 'fee_name' => 'Booking Fee', 'percent' => '3.50', 'amount' => 0.35]],
            Payment::where('payable_type', Payment::TYPE_ATTRACTION_PURCHASE)->where('payable_id', $purchaseId)->firstOrFail()->booking_fee_lines
        );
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

    private function venuePackage(Location $location): Package
    {
        $package = Package::create([
            'location_id' => $location->id,
            'name' => 'Ultimate Party',
            'description' => 'Party',
            'category' => 'Birthday Parties',
            'price' => 198.75,
            'pricing_type' => 'base',
            'min_participants' => 1,
            'max_participants' => 30,
            'duration' => 2,
            'duration_unit' => 'hours',
            'is_active' => true,
        ]);

        FeeSupport::create([
            'company_id' => $location->company_id,
            'location_id' => $location->id,
            'fee_name' => 'Venue Fee',
            'charge_type' => 'fee',
            'fee_amount' => 5,
            'fee_calculation_type' => 'percentage',
            'fee_application_type' => 'additive',
            'entity_type' => 'package',
            'entity_ids' => [$package->id],
            'applies_to_all' => false,
            'is_active' => true,
        ]);

        return $package;
    }

    private function forEntity(string $type, int $id, float $basePrice, Location $location)
    {
        return $this->getJson('/api/fee-supports/for-entity?' . http_build_query([
            'entity_type' => $type,
            'entity_id' => $id,
            'base_price' => $basePrice,
            'location_id' => $location->id,
        ]));
    }

    private function storedLines(Payment $payment): array
    {
        return array_map(fn (array $line) => [$line['fee_name'], $line['percent'], number_format((float) $line['amount'], 2, '.', '')], $payment->booking_fee_lines ?? []);
    }

    private function customer(string $email): Customer
    {
        return Customer::create([
            'first_name' => 'Pat',
            'last_name' => 'Cart',
            'email' => $email,
            'phone' => '3135550111',
            'password' => Hash::make('secret-password'),
            'status' => 'active',
        ]);
    }

    private function cartOrder(Location $location, Customer $customer, string $reference): array
    {
        $order = TicketOrder::create([
            'reference_number' => 'ORD' . now()->format('Ymd') . $reference,
            'company_id' => $this->company->id,
            'location_id' => $location->id,
            'customer_id' => $customer->id,
            'guest_name' => 'Pat Cart',
            'guest_email' => $customer->email,
            'purchase_date' => now('America/Detroit')->toDateString(),
            'item_count' => 2,
            'ticket_count' => 3,
            'subtotal' => 46,
            'total_amount' => 46,
            'amount_paid' => 0,
            'payment_method' => 'authorize.net',
            'status' => 'pending',
        ]);
        $attraction = Attraction::create([
            'location_id' => $location->id,
            'name' => 'Axe Throwing',
            'description' => 'Throw axes',
            'category' => 'Activities',
            'price' => 10,
            'duration' => 30,
            'max_capacity' => 20,
            'is_active' => true,
        ]);
        $line = AttractionPurchase::create([
            'attraction_id' => $attraction->id,
            'customer_id' => $customer->id,
            'ticket_order_id' => $order->id,
            'guest_name' => 'Pat Cart',
            'guest_email' => $customer->email,
            'quantity' => 2,
            'total_amount' => 20,
            'amount_paid' => 0,
            'payment_method' => 'authorize.net',
            'status' => 'pending',
            'purchase_date' => now()->toDateString(),
        ]);
        $event = Event::create([
            'location_id' => $location->id,
            'name' => 'Glow Night',
            'date_type' => 'one_time',
            'start_date' => now()->addDay()->toDateString(),
            'time_start' => '18:00',
            'time_end' => '22:00',
            'interval_minutes' => 60,
            'price' => 26,
            'is_active' => true,
        ]);
        $eventLine = EventPurchase::create([
            'reference_number' => 'EV' . uniqid(),
            'event_id' => $event->id,
            'ticket_order_id' => $order->id,
            'customer_id' => $customer->id,
            'location_id' => $location->id,
            'guest_name' => 'Pat Cart',
            'guest_email' => $customer->email,
            'purchase_date' => now()->addDay()->toDateString(),
            'purchase_time' => '18:00',
            'quantity' => 1,
            'total_amount' => 26,
            'amount_paid' => 0,
            'payment_method' => 'authorize.net',
            'payment_status' => 'pending',
            'status' => 'pending',
        ]);

        return [$order, $line, $eventLine];
    }

    private function portalShares(Customer $customer): array
    {
        $this->withHeader('Authorization', 'Bearer ' . $customer->createToken('portal')->plainTextToken);

        return [
            collect($this->getJson('/api/attraction-purchases/customer')->assertOk()->json('data.purchases'))->pluck('order_booking_fee', 'id')->all(),
            collect($this->getJson('/api/event-purchases/customer')->assertOk()->json('data.purchases'))->pluck('order_booking_fee', 'id')->all(),
        ];
    }

    public function test_the_requirement_example_with_a_five_percent_venue_fee(): void
    {
        $package = $this->venuePackage($this->taylor);

        $this->forEntity('package', $package->id, 198.75, $this->taylor)
            ->assertOk()
            ->assertJsonPath('data.total', 208.69)
            ->assertJsonCount(1, 'data.fees')
            ->assertJsonPath('data.fees.0.fee_name', 'Venue Fee')
            ->assertJsonPath('data.fees.0.fee_amount', 9.94)
            ->assertJsonPath('data.payment_fees', [['fee_support_id' => $this->taylorFees[0]->id, 'fee_name' => 'Booking Fee', 'percent' => '3.50']])
            ->assertJsonPath('data.payment_fees_apply', true);

        $bookingId = $this->createBooking(208.69, [['fee_name' => 'Venue Fee', 'fee_amount' => 9.94, 'fee_application_type' => 'additive']], ['package_id' => $package->id]);

        $this->gateway->replies[] = $this->approved('60300000091');
        $this->charge($bookingId, 50.00, 1.75)
            ->assertOk()
            ->assertJsonPath('booking_fee', 1.75)
            ->assertJsonPath('charged_amount', 51.75)
            ->assertJsonPath('payment.booking_fee_lines.0.fee_name', 'Booking Fee');

        $this->assertSame('51.75', $this->gateway->charged(), '$50.00 deposit plus the $1.75 fee');

        $payment = $this->paymentFor($bookingId);
        $this->assertSame('1.75', (string) $payment->booking_fee);
        $this->assertSame([['Booking Fee', '3.50', '1.75']], $this->storedLines($payment));

        $booking = Booking::findOrFail($bookingId);
        $this->assertSame('208.69', number_format((float) $booking->total_amount, 2, '.', ''));
        $this->assertSame('210.44', number_format((float) $booking->total_amount + (float) $payment->booking_fee, 2, '.', ''), 'the total with the fee is $210.44');
        $this->assertSame('158.69', number_format((float) $booking->total_amount - (float) $booking->amount_paid, 2, '.', ''), '$158.69 remains');
    }

    public function test_two_venues_charge_their_own_percent(): void
    {
        $brighton = $this->location('Brighton');
        $this->depositFees($brighton, '2.00');
        $brightonRoom = Room::create(['location_id' => $brighton->id, 'name' => 'Brighton Room', 'capacity' => 30, 'is_available' => true]);
        $brightonPackage = $this->package($brighton);

        $taylorBooking = $this->createBooking(208.69, $this->feesOf(10.00, 11.25));
        $brightonBooking = $this->createBooking(208.69, $this->feesOf(10.00, 11.25), [
            'package_id' => $brightonPackage->id,
            'location_id' => $brighton->id,
            'room_id' => $brightonRoom->id,
        ]);

        $this->gateway->replies[] = $this->approved('60300000101');
        $this->charge($taylorBooking, 50.00, 1.75)->assertOk();
        $this->assertSame('51.75', $this->gateway->charged(), 'Taylor charges 3.5%');

        $this->gateway->replies[] = $this->approved('60300000102');
        $this->charge($brightonBooking, 50.00, 1.00, Payment::TYPE_BOOKING, $brighton)->assertOk();
        $this->assertSame('51.00', $this->gateway->charged(), 'Brighton charges 2%');
        $this->assertSame([['Booking Fee', '2.00', '1.00']], $this->storedLines($this->paymentFor($brightonBooking)));
    }

    public function test_two_fees_added_on_the_deposit_are_charged_and_stored_as_two_lines(): void
    {
        $cardFee = $this->depositFees($this->taylor, '1.00', ['package'], ['fee_name' => 'Card Fee'])[0];

        $this->forEntity('package', $this->package->id, 187.44, $this->taylor)
            ->assertJsonCount(2, 'data.payment_fees')
            ->assertJsonPath('data.payment_fees.1.fee_support_id', $cardFee->id);

        $bookingId = $this->createBooking(208.69, $this->feesOf(10.00, 11.25));

        $this->charge($bookingId, 50.00, 1.75)->assertStatus(422)->assertJsonPath('booking_fee', 2.25);
        $this->assertSame([], $this->gateway->sent, 'showing only one of the two fees is refused before the card is touched');

        $bookingId = $this->createBooking(208.69, $this->feesOf(10.00, 11.25), ['booking_time' => '17:00']);
        $this->gateway->replies[] = $this->approved('60300000111');
        $this->charge($bookingId, 50.00, 2.25)->assertOk()->assertJsonPath('booking_fee', 2.25);

        $this->assertSame('52.25', $this->gateway->charged());
        $payment = $this->paymentFor($bookingId);
        $this->assertSame('2.25', (string) $payment->booking_fee);
        $this->assertSame([['Booking Fee', '3.50', '1.75'], ['Card Fee', '1.00', '0.50']], $this->storedLines($payment));
    }

    public function test_a_fee_shown_one_cent_lower_is_taken_off_the_last_stored_line(): void
    {
        $this->depositFees($this->taylor, '1.00', ['package'], ['fee_name' => 'Card Fee']);
        $bookingId = $this->createBooking(208.69, $this->feesOf(10.00, 11.25));

        $this->gateway->replies[] = $this->approved('60300000121');
        $this->charge($bookingId, 50.00, 2.24)->assertOk()->assertJsonPath('booking_fee', 2.24);

        $this->assertSame('52.24', $this->gateway->charged());
        $payment = $this->paymentFor($bookingId);
        $this->assertSame('2.24', (string) $payment->booking_fee);
        $this->assertSame([['Booking Fee', '3.50', '1.75'], ['Card Fee', '1.00', '0.49']], $this->storedLines($payment), 'the lines add up to exactly what was charged');
    }

    public function test_a_cart_order_shares_the_payment_between_its_lines_before_each_fee(): void
    {
        $brighton = $this->location('Brighton');
        [$attractionFee] = $this->depositFees($brighton, '3.50', ['attraction']);
        [$eventFee] = $this->depositFees($brighton, '2.00', ['event'], ['fee_name' => 'Event Booking Fee']);
        $customer = $this->customer('cart.split@example.com');

        $order = TicketOrder::create([
            'reference_number' => 'ORD' . now()->format('Ymd') . 'SPLIT1',
            'company_id' => $this->company->id,
            'location_id' => $brighton->id,
            'customer_id' => $customer->id,
            'guest_name' => 'Pat Cart',
            'guest_email' => 'cart.split@example.com',
            'purchase_date' => now('America/Detroit')->toDateString(),
            'item_count' => 2,
            'ticket_count' => 3,
            'subtotal' => 46,
            'total_amount' => 46,
            'amount_paid' => 0,
            'payment_method' => 'authorize.net',
            'status' => 'pending',
        ]);
        $attraction = Attraction::create([
            'location_id' => $brighton->id,
            'name' => 'Axe Throwing',
            'description' => 'Throw axes',
            'category' => 'Activities',
            'price' => 10,
            'duration' => 30,
            'max_capacity' => 20,
            'is_active' => true,
        ]);
        $line = AttractionPurchase::create([
            'attraction_id' => $attraction->id,
            'customer_id' => $customer->id,
            'ticket_order_id' => $order->id,
            'guest_name' => 'Pat Cart',
            'guest_email' => 'cart.split@example.com',
            'quantity' => 2,
            'total_amount' => 20,
            'amount_paid' => 0,
            'payment_method' => 'authorize.net',
            'status' => 'pending',
            'purchase_date' => now()->toDateString(),
        ]);
        $event = Event::create([
            'location_id' => $brighton->id,
            'name' => 'Glow Night',
            'date_type' => 'one_time',
            'start_date' => now()->addDay()->toDateString(),
            'time_start' => '18:00',
            'time_end' => '22:00',
            'interval_minutes' => 60,
            'price' => 26,
            'is_active' => true,
        ]);
        $eventLine = EventPurchase::create([
            'reference_number' => 'EV' . uniqid(),
            'event_id' => $event->id,
            'ticket_order_id' => $order->id,
            'customer_id' => $customer->id,
            'location_id' => $brighton->id,
            'guest_name' => 'Pat Cart',
            'guest_email' => 'cart.split@example.com',
            'purchase_date' => now()->addDay()->toDateString(),
            'purchase_time' => '18:00',
            'quantity' => 1,
            'total_amount' => 26,
            'amount_paid' => 0,
            'payment_method' => 'authorize.net',
            'payment_status' => 'pending',
            'status' => 'pending',
        ]);

        $this->gateway->replies[] = $this->approved('60300000131');
        $this->charge($order->id, 46.00, 1.22, Payment::TYPE_TICKET_ORDER, $brighton)
            ->assertOk()
            ->assertJsonPath('booking_fee', 1.22);

        $this->assertSame('47.22', $this->gateway->charged(), '3.5% of the $20.00 attraction plus 2% of the $26.00 event');
        $payment = Payment::where('payable_type', Payment::TYPE_TICKET_ORDER)->where('payable_id', $order->id)->firstOrFail();
        $this->assertSame('1.22', (string) $payment->booking_fee);
        $this->assertSame([$attractionFee->id, $eventFee->id], array_column($payment->booking_fee_lines, 'fee_support_id'));
        $this->assertSame([['Booking Fee', '3.50', '0.70'], ['Event Booking Fee', '2.00', '0.52']], $this->storedLines($payment));
        $this->assertEquals([["attraction_purchase:{$line->id}" => 0.70], ["event_purchase:{$eventLine->id}" => 0.52]], array_column($payment->booking_fee_lines, 'by_line'), 'each fee is stored against the item it was charged on');
        $this->assertSame('46.00', number_format((float) $payment->amount, 2, '.', ''), 'the order is paid in full and the fee is on top');

        [$attractions, $events] = $this->portalShares($customer);
        $this->assertEquals(0.70, $attractions[$line->id], 'the attraction shows its own 3.5% fee, not a share of $1.22 by price');
        $this->assertEquals(0.52, $events[$eventLine->id], 'the event shows its own 2% fee');
    }

    public function test_a_cart_item_without_a_payment_fee_carries_none_of_the_order_fee(): void
    {
        $brighton = $this->location('Brighton');
        [$attractionFee] = $this->depositFees($brighton, '3.50', ['attraction']);
        $customer = $this->customer('cart.nofee@example.com');
        [$order, $line, $eventLine] = $this->cartOrder($brighton, $customer, 'NOFEE1');

        $this->gateway->replies[] = $this->approved('60300000151');
        $this->charge($order->id, 46.00, 0.70, Payment::TYPE_TICKET_ORDER, $brighton)
            ->assertOk()
            ->assertJsonPath('booking_fee', 0.7);

        $this->assertSame('46.70', $this->gateway->charged(), '3.5% of the $20.00 attraction; the $26.00 event has no payment fee');
        $payment = Payment::where('payable_type', Payment::TYPE_TICKET_ORDER)->where('payable_id', $order->id)->firstOrFail();
        $this->assertSame('0.70', (string) $payment->booking_fee);
        $this->assertSame([$attractionFee->id], array_column($payment->booking_fee_lines, 'fee_support_id'));
        $this->assertEquals(["attraction_purchase:{$line->id}" => 0.70], $payment->booking_fee_lines[0]['by_line'], 'the fee is stored against the attraction only');

        [$attractions, $events] = $this->portalShares($customer);
        $this->assertEquals(0.70, $attractions[$line->id], 'the attraction carries the whole fee');
        $this->assertEquals(0, $events[$eventLine->id], 'the event has no payment fee, so it carries none of the order fee');

        $today = now('America/Detroit')->toDateString();
        $byItem = app(\App\Services\DailyReceiptsService::class)->daily([$brighton->id], $today, $today, 'item');
        $rows = collect(collect($byItem['days'])->firstWhere('date', $today)['rows'] ?? []);
        $collected = fn (?array $row) => $row === null ? null : round(($row['online'] ?? 0) + ($row['in_store'] ?? 0) + ($row['unclassified'] ?? 0), 2);
        $this->assertEquals(20.70, $collected($rows->firstWhere('type', 'Attraction')), 'daily receipts by item put the whole fee on the attraction');
        $this->assertEquals(26.00, $collected($rows->firstWhere('type', 'Event')), 'and none of it on the event');
    }

    public function test_an_older_cart_payment_without_stored_fee_lines_is_still_split_by_item_price(): void
    {
        $customer = $this->customer('cart.older@example.com');
        [$order, $line, $eventLine] = $this->cartOrder($this->taylor, $customer, 'OLDER1');
        $attractionKey = "attraction_purchase:{$line->id}";
        $eventKey = "event_purchase:{$eventLine->id}";

        Payment::create([
            'location_id' => $this->taylor->id,
            'amount' => 23,
            'booking_fee' => 0.81,
            'currency' => 'USD',
            'method' => 'authorize.net',
            'status' => 'completed',
            'transaction_id' => 'TXN-ORDER-OLDER',
            'payable_type' => Payment::TYPE_TICKET_ORDER,
            'payable_id' => $order->id,
            'paid_at' => now()->subDay(),
        ]);

        $this->assertNull(Payment::where('transaction_id', 'TXN-ORDER-OLDER')->firstOrFail()->booking_fee_lines);
        $this->assertEquals([$order->id => [$attractionKey => 35, $eventKey => 46]], BookingFee::orderFeeWeights([$order->id]), 'the $0.81 is split by item price, $20.00 and $26.00, as before');

        [$attractions, $events] = $this->portalShares($customer);
        $this->assertEquals(0.35, $attractions[$line->id]);
        $this->assertEquals(0.46, $events[$eventLine->id]);

        Payment::create([
            'location_id' => $this->taylor->id,
            'amount' => 23,
            'booking_fee' => 0.46,
            'booking_fee_lines' => [['fee_support_id' => $this->taylorFees[2]->id, 'fee_name' => 'Booking Fee', 'percent' => '3.50', 'amount' => 0.46, 'by_line' => [$eventKey => 0.46]]],
            'currency' => 'USD',
            'method' => 'authorize.net',
            'status' => 'completed',
            'transaction_id' => 'TXN-ORDER-NEWER',
            'payable_type' => Payment::TYPE_TICKET_ORDER,
            'payable_id' => $order->id,
            'paid_at' => now(),
        ]);

        $this->assertEquals([$order->id => [$attractionKey => 35, $eventKey => 92]], BookingFee::orderFeeWeights([$order->id]), 'a newer payment adds the fee it stored for each item; the older one keeps its split by price');

        [$attractions, $events] = $this->portalShares($customer);
        $this->assertEquals(0.35, $attractions[$line->id]);
        $this->assertEquals(0.92, $events[$eventLine->id]);
    }

    public function test_a_company_wide_fee_applies_at_every_location_of_its_company_only(): void
    {
        [$companyWide] = $this->depositFees($this->taylor, '1.00', ['package'], ['location_id' => null, 'fee_name' => 'Online Fee']);

        $cantonRoom = Room::create(['location_id' => $this->canton->id, 'name' => 'Canton Room', 'capacity' => 30, 'is_available' => true]);
        $cantonPackage = $this->package($this->canton);

        $this->forEntity('package', $this->package->id, 187.44, $this->taylor)
            ->assertJsonPath('data.payment_fees.1.fee_support_id', $companyWide->id);
        $this->forEntity('package', $cantonPackage->id, 187.44, $this->canton)
            ->assertJsonPath('data.payment_fees.1.fee_support_id', $companyWide->id);

        $cantonBooking = $this->createBooking(208.69, $this->feesOf(10.00, 11.25), [
            'package_id' => $cantonPackage->id,
            'location_id' => $this->canton->id,
            'room_id' => $cantonRoom->id,
        ]);
        $this->gateway->replies[] = $this->approved('60300000141');
        $this->charge($cantonBooking, 50.00, 1.63, Payment::TYPE_BOOKING, $this->canton)->assertOk();
        $this->assertSame('51.63', $this->gateway->charged(), 'Canton 2.25% ($1.13) plus the company-wide 1% ($0.50)');
        $this->assertSame([['Booking Fee', '2.25', '1.13'], ['Online Fee', '1.00', '0.50']], $this->storedLines($this->paymentFor($cantonBooking)));

        $other = Company::create(['company_name' => 'Other Co', 'email' => 'o@other.test', 'phone' => '5550000000', 'address' => '9 Elm St']);
        $flint = $this->location('Flint', $other);
        $flintAttraction = Attraction::create([
            'location_id' => $flint->id,
            'name' => 'Laser Tag',
            'description' => 'Tag',
            'category' => 'Activities',
            'price' => 10,
            'duration' => 30,
            'max_capacity' => 20,
            'is_active' => true,
        ]);
        FeeSupport::create([
            'company_id' => $this->company->id,
            'location_id' => null,
            'fee_name' => 'Online Fee',
            'charge_type' => 'fee',
            'fee_amount' => 1,
            'fee_calculation_type' => 'percentage',
            'fee_application_type' => 'additive',
            'entity_type' => 'attraction',
            'entity_ids' => [],
            'applies_to_all' => true,
            'add_on_deposit' => true,
            'is_active' => true,
        ]);

        $this->forEntity('attraction', $flintAttraction->id, 10, $flint)
            ->assertJsonPath('data.payment_fees', [])
            ->assertJsonPath('data.payment_fees_apply', false);

        $purchaseId = (int) $this->postJson('/api/attraction-purchases', [
            'attraction_id' => $flintAttraction->id,
            'guest_name' => 'Flint Guest',
            'guest_email' => 'flint@example.com',
            'quantity' => 1,
            'total_amount' => 10,
            'amount_paid' => 10,
            'purchase_date' => now()->toDateString(),
            'scheduled_date' => now()->addDay()->toDateString(),
            'scheduled_time' => '18:00',
            'payment_method' => 'authorize.net',
        ])->assertStatus(201)->json('data.id');

        $this->gateway->replies[] = $this->approved('60300000142');
        $this->charge($purchaseId, 10, null, Payment::TYPE_ATTRACTION_PURCHASE, $flint)
            ->assertOk()
            ->assertJsonPath('booking_fee', 0);
        $this->assertSame(10, $this->gateway->chargedRaw(), 'another company never picks up this company\'s fee');
    }

    public function test_the_booking_site_reads_the_fees_added_on_the_deposit_and_staff_are_told_they_do_not_apply(): void
    {
        $this->forEntity('package', $this->package->id, 187.44, $this->taylor)
            ->assertOk()
            ->assertJsonPath('data.total', 208.69)
            ->assertJsonCount(2, 'data.fees')
            ->assertJsonPath('data.payment_fees', [['fee_support_id' => $this->taylorFees[0]->id, 'fee_name' => 'Booking Fee', 'percent' => '3.50']])
            ->assertJsonPath('data.payment_fees_apply', true);

        $this->forEntity('package', $this->package->id, 187.44, $this->canton)
            ->assertJsonCount(1, 'data.payment_fees')
            ->assertJsonPath('data.payment_fees.0.percent', '3.50');

        $this->actingAs($this->staff($this->taylor), 'sanctum');
        $this->forEntity('package', $this->package->id, 187.44, $this->taylor)
            ->assertJsonPath('data.payment_fees.0.percent', '3.50')
            ->assertJsonPath('data.payment_fees_apply', false);

        $this->getJson("/api/booking-fee?location_id={$this->taylor->id}")->assertNotFound();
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
