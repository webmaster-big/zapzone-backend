<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\FeeSupport;
use App\Models\Location;
use App\Models\User;
use App\Support\BookingFee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class BookingFeeTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private Location $taylor;

    private Location $canton;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ThrottleRequests::class);
        $this->company = Company::create(['company_name' => 'Zap Zone', 'email' => 'owner@zapzone.test', 'phone' => '5551234567', 'address' => '1 Main St']);
        $this->taylor = $this->location($this->company, 'Taylor');
        $this->canton = $this->location($this->company, 'Canton');
    }

    private function location(Company $company, string $name): Location
    {
        return Location::create([
            'company_id' => $company->id,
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
    }

    private function staff(string $email, string $role, Location $location, ?Company $company = null): User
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

    public function test_the_fee_math_matches_the_requirement_examples(): void
    {
        $this->assertSame(175, BookingFee::cents(5000, '3.50'), '$50.00 deposit at 3.5% is $1.75');
        $this->assertSame(35, BookingFee::cents(1000, 3.5), '$10 paid in full at 3.5% is $0.35');
        $this->assertSame(555, BookingFee::cents(15869, '3.50'), '$158.69 paid online later at 3.5% is $5.55');
        $this->assertSame(40, BookingFee::cents(1234, '3.25'));
        $this->assertSame(0, BookingFee::cents(5000, '0.00'));
        $this->assertSame(0, BookingFee::cents(0, '3.50'));
        $this->assertSame(1, BookingFee::cents(15, '3.50'), 'half a cent rounds up');
        $this->assertSame(0, BookingFee::cents(14, '3.50'));
    }

    private function rate(int $feeId, string $percent, string $name = 'Booking Fee'): array
    {
        return ['fee_support_id' => $feeId, 'fee_name' => $name, 'percent' => $percent];
    }

    private function fees(array $result): array
    {
        return array_column($result['fees'], 'amount_cents', 'fee_support_id');
    }

    public function test_a_single_fee_on_one_item_matches_the_live_booking_fee(): void
    {
        $line = [['weight_cents' => 18744, 'rates' => [$this->rate(7, '3.50')]]];

        $this->assertSame(
            ['total_cents' => 175, 'fees' => [['fee_support_id' => 7, 'fee_name' => 'Booking Fee', 'percent' => '3.50', 'amount_cents' => 175]]],
            BookingFee::compute($line, 5000, 18744, 0),
            '$50.00 deposit at 3.5% is $1.75'
        );
        $this->assertSame([7 => 35], $this->fees(BookingFee::compute([['weight_cents' => 1000, 'rates' => [$this->rate(7, '3.50')]]], 1000, 1000, 0)), '$10 paid in full at 3.5% is $0.35');
        $this->assertSame([7 => 481], $this->fees(BookingFee::compute($line, 15869, 18744, 5000)), 'a later balance only pays on what is still owed before tax and other fees');
    }

    public function test_two_fees_on_one_item_are_worked_out_separately(): void
    {
        $result = BookingFee::compute([['weight_cents' => 20869, 'rates' => [$this->rate(9, '1.00', 'Card Fee'), $this->rate(7, '3.50')]]], 5000, 20869, 0);

        $this->assertSame([7 => 175, 9 => 50], $this->fees($result));
        $this->assertSame(225, $result['total_cents']);
        $this->assertSame(['Booking Fee', 'Card Fee'], array_column($result['fees'], 'fee_name'), 'fees come back in fee order');
    }

    public function test_a_cart_shares_the_payment_by_each_lines_amount_before_its_own_fees(): void
    {
        $lines = [
            ['weight_cents' => 2000, 'rates' => [$this->rate(7, '3.50')]],
            ['weight_cents' => 2600, 'rates' => [$this->rate(8, '2.00')]],
        ];

        $this->assertSame([7 => 70, 8 => 52], $this->fees(BookingFee::compute($lines, 4600, 4600, 0)), 'paid in full');
        $this->assertSame([7 => 35, 8 => 26], $this->fees(BookingFee::compute($lines, 2300, 4600, 0)), 'half now: $10.00 and $13.00 of the lines');

        $lines[0]['rates'] = [];
        $this->assertSame([8 => 52], $this->fees(BookingFee::compute($lines, 4600, 4600, 0)), 'a line without the fee still takes its share of the payment');
    }

    public function test_one_fee_on_several_lines_is_rounded_once(): void
    {
        $lines = [
            ['weight_cents' => 40, 'rates' => [$this->rate(7, '3.50')]],
            ['weight_cents' => 40, 'rates' => [$this->rate(7, '3.50')]],
        ];

        $this->assertSame([7 => 3], $this->fees(BookingFee::compute($lines, 80, 80, 0)), '3.5% of 80 cents is 2.8 cents, rounded once to 3');
    }

    public function test_the_same_fee_set_up_for_attractions_and_events_shows_as_one_fee(): void
    {
        $lines = [
            ['weight_cents' => 2000, 'rates' => [$this->rate(3, '3.50')]],
            ['weight_cents' => 3000, 'rates' => [$this->rate(2, '3.50')]],
        ];

        $result = BookingFee::compute($lines, 5000, 5000, 0);

        $this->assertSame([2 => 175], $this->fees($result), 'one Booking Fee (3.5%) of $1.75, not $0.70 and $1.05');
        $this->assertSame(['Booking Fee'], array_column($result['fees'], 'fee_name'));
    }

    public function test_the_same_fee_set_up_twice_for_one_item_is_charged_once(): void
    {
        $lines = [['weight_cents' => 5000, 'rates' => [$this->rate(4, '3.50'), $this->rate(9, '3.50', 'booking fee')]]];

        $this->assertSame([4 => 175], $this->fees(BookingFee::compute($lines, 5000, 5000, 0)));
    }

    public function test_even_splits_go_to_the_earlier_line_first(): void
    {
        $lines = [
            ['weight_cents' => 1, 'rates' => [$this->rate(7, '10.00')]],
            ['weight_cents' => 1, 'rates' => []],
            ['weight_cents' => 1, 'rates' => [$this->rate(9, '10.00')]],
        ];

        $this->assertSame([7 => 1], $this->fees(BookingFee::compute($lines, 13, 13, 0)), '13 cents split 5, 4, 4');

        $this->assertSame([7 => 5, 8 => 1], $this->fees(BookingFee::compute([
            ['weight_cents' => 0, 'rates' => [$this->rate(7, '10.00')]],
            ['weight_cents' => 0, 'rates' => [$this->rate(8, '2.00')]],
        ], 100, 100, 0)), 'lines with nothing before fees share equally');
    }

    public function test_nothing_is_charged_when_nothing_is_owed_or_no_fee_applies(): void
    {
        $none = ['total_cents' => 0, 'fees' => []];
        $line = [['weight_cents' => 5000, 'rates' => [$this->rate(7, '3.50')]]];

        $this->assertSame($none, BookingFee::compute($line, 5000, 5000, 5000), 'already paid in full');
        $this->assertSame($none, BookingFee::compute($line, 0, 5000, 0));
        $this->assertSame($none, BookingFee::compute([['weight_cents' => 5000, 'rates' => []]], 5000, 5000, 0));
        $this->assertSame($none, BookingFee::compute([], 5000, 5000, 0));
        $this->assertSame($none, BookingFee::compute($line, 14, 5000, 0), 'a fee below half a cent rounds to nothing');
    }

    public function test_the_stored_lines_add_up_to_the_fee_charged(): void
    {
        $fees = BookingFee::compute([['weight_cents' => 20869, 'rates' => [$this->rate(7, '3.50'), $this->rate(9, '1.00', 'Card Fee')]]], 5000, 20869, 0)['fees'];

        $this->assertSame([
            ['fee_support_id' => 7, 'fee_name' => 'Booking Fee', 'percent' => '3.50', 'amount' => 1.75],
            ['fee_support_id' => 9, 'fee_name' => 'Card Fee', 'percent' => '1.00', 'amount' => 0.5],
        ], BookingFee::chargedLines($fees, 225));

        $this->assertSame([1.75, 0.49], array_column(BookingFee::chargedLines($fees, 224), 'amount'), 'a fee shown one cent lower comes off the last line');
        $this->assertSame([1.75], array_column(BookingFee::chargedLines($fees, 175), 'amount'));
        $this->assertSame([], BookingFee::chargedLines($fees, 0));
    }

    private function cartLines(): array
    {
        return [
            ['key' => 'attraction_purchase:4', 'weight_cents' => 2000, 'rates' => [$this->rate(3, '3.50')]],
            ['key' => 'event_purchase:5', 'weight_cents' => 3000, 'rates' => [$this->rate(2, '3.50'), $this->rate(9, '1.00', 'Card Fee')]],
            ['key' => 'event_purchase:6', 'weight_cents' => 1000, 'rates' => []],
        ];
    }

    public function test_each_cart_line_keeps_the_fee_it_was_charged(): void
    {
        $lines = [
            ['key' => 'attraction_purchase:4', 'weight_cents' => 2000, 'rates' => [$this->rate(7, '3.50')]],
            ['key' => 'event_purchase:5', 'weight_cents' => 2600, 'rates' => [$this->rate(8, '2.00', 'Event Booking Fee')]],
        ];

        $result = BookingFee::compute($lines, 4600, 4600, 0);
        $this->assertSame([7 => 70, 8 => 52], $this->fees($result), 'the amounts are unchanged');
        $this->assertSame([['attraction_purchase:4' => 70], ['event_purchase:5' => 52]], array_column($result['fees'], 'by_line_cents'), 'two different fees on two lines each stay on their own line');

        $lines[1]['rates'] = [];
        $this->assertSame([['attraction_purchase:4' => 70]], array_column(BookingFee::compute($lines, 4600, 4600, 0)['fees'], 'by_line_cents'), 'a line without a payment fee gets none of it');

        $this->assertArrayNotHasKey('by_line_cents', BookingFee::compute([['weight_cents' => 2000, 'rates' => [$this->rate(7, '3.50')]]], 2000, 2000, 0)['fees'][0], 'a booking or a single purchase has no lines to split');
    }

    public function test_one_fee_on_several_cart_lines_is_split_back_by_what_each_line_added(): void
    {
        $result = BookingFee::compute($this->cartLines(), 6000, 6000, 0);

        $this->assertSame([2 => 175, 9 => 30], $this->fees($result));
        $this->assertSame([
            ['attraction_purchase:4' => 70, 'event_purchase:5' => 105],
            ['event_purchase:5' => 30],
        ], array_column($result['fees'], 'by_line_cents'), 'the same fee on two lines is split by what each line added; the line with no fee is left out');

        $deposit = BookingFee::compute($this->cartLines(), 2345, 6000, 0);
        $this->assertSame([2 => 68, 9 => 12], $this->fees($deposit));
        $this->assertSame([
            ['attraction_purchase:4' => 27, 'event_purchase:5' => 41],
            ['event_purchase:5' => 12],
        ], array_column($deposit['fees'], 'by_line_cents'));

        foreach ([$result, $deposit] as $computed) {
            foreach ($computed['fees'] as $fee) {
                $this->assertSame($fee['amount_cents'], array_sum($fee['by_line_cents']), 'the lines of each fee add up to the fee');
            }
        }

        $rounded = BookingFee::compute([
            ['key' => 'attraction_purchase:4', 'weight_cents' => 40, 'rates' => [$this->rate(7, '3.50')]],
            ['key' => 'attraction_purchase:6', 'weight_cents' => 40, 'rates' => [$this->rate(7, '3.50')]],
        ], 80, 80, 0)['fees'][0];

        $this->assertSame(3, $rounded['amount_cents'], 'still rounded once');
        $this->assertSame(['attraction_purchase:4' => 2, 'attraction_purchase:6' => 1], $rounded['by_line_cents'], 'the extra cent goes to the earlier line');
    }

    public function test_a_fee_shown_one_cent_lower_keeps_the_stored_lines_adding_up(): void
    {
        $fees = BookingFee::compute(array_slice($this->cartLines(), 0, 2), 5000, 5000, 0)['fees'];

        $charged = BookingFee::chargedLines($fees, 204);
        $this->assertSame([
            ['fee_support_id' => 2, 'fee_name' => 'Booking Fee', 'percent' => '3.50', 'amount' => 1.75, 'by_line' => ['attraction_purchase:4' => 0.7, 'event_purchase:5' => 1.05]],
            ['fee_support_id' => 9, 'fee_name' => 'Card Fee', 'percent' => '1.00', 'amount' => 0.29, 'by_line' => ['event_purchase:5' => 0.29]],
        ], $charged, 'the cent comes off the last line of the last fee');

        foreach ($charged as $line) {
            $this->assertSame(BookingFee::toCents($line['amount']), array_sum(array_map(fn ($amount) => BookingFee::toCents($amount), $line['by_line'])));
        }

        $this->assertSame(
            [['fee_support_id' => 7, 'fee_name' => 'Booking Fee', 'percent' => '3.50', 'amount' => 0.02, 'by_line' => ['attraction_purchase:4' => 0.02]]],
            BookingFee::chargedLines([['fee_support_id' => 7, 'fee_name' => 'Booking Fee', 'percent' => '3.50', 'amount_cents' => 3, 'by_line_cents' => ['attraction_purchase:4' => 3, 'event_purchase:5' => 0]]], 2),
            'a line with nothing on it is skipped, never taken below zero'
        );

        $this->assertSame(
            ['attraction_purchase:4' => 70, 'event_purchase:5' => 134],
            BookingFee::lineFeeCents(json_encode($charged)),
            'the stored lines are read back per item from the saved text'
        );
        $this->assertSame(['attraction_purchase:4' => 70, 'event_purchase:5' => 134], BookingFee::lineFeeCents($charged));
        $this->assertNull(BookingFee::lineFeeCents([['fee_support_id' => 7, 'fee_name' => 'Booking Fee', 'percent' => '3.50', 'amount' => 1.75]]), 'an older payment has no lines to read');
        $this->assertNull(BookingFee::lineFeeCents(null));
    }

    public function test_a_location_no_longer_keeps_its_own_booking_fee(): void
    {
        $admin = $this->staff('owner@zapzone.test', 'company_admin', $this->taylor);

        $this->actingAs($admin, 'sanctum')
            ->putJson("/api/locations/{$this->taylor->id}", ['booking_fee_percent' => 3.5, 'phone' => '3135550000'])
            ->assertOk()
            ->assertJsonMissingPath('data.booking_fee_percent');

        $this->assertSame('3135550000', $this->taylor->fresh()->phone);
        $this->assertFalse(Schema::hasColumn('locations', 'booking_fee_percent'), 'the booking fee lives only on the Fee Supports page');
        $this->assertSame(0, FeeSupport::count(), 'a rate sent the old way creates no fee');

        $this->getJson("/api/booking-fee?location_id={$this->taylor->id}")->assertNotFound();
    }
}
