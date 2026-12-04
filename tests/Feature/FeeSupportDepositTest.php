<?php

namespace Tests\Feature;

use App\Models\Attraction;
use App\Models\Company;
use App\Models\FeeSupport;
use App\Models\Location;
use App\Models\User;
use App\Services\Checkout\CheckoutPricer;
use App\Services\TicketOrderPricer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Tests\Support\DepositFees;
use Tests\TestCase;

class FeeSupportDepositTest extends TestCase
{
    use DepositFees;
    use RefreshDatabase;

    private Company $company;

    private Location $taylor;

    private Company $otherCompany;

    private Location $flint;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ThrottleRequests::class);

        $this->company = Company::create(['company_name' => 'Zap Zone', 'email' => 'owner@zapzone.test', 'phone' => '5551234567', 'address' => '1 Main St']);
        $this->taylor = $this->location($this->company, 'Taylor');
        $this->otherCompany = Company::create(['company_name' => 'Other Co', 'email' => 'o@other.test', 'phone' => '5550000000', 'address' => '9 Elm St']);
        $this->flint = $this->location($this->otherCompany, 'Flint');
        $this->admin = $this->staff('owner@zapzone.test', 'company_admin', $this->taylor);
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

    private function staff(string $email, string $role, Location $location): User
    {
        return User::create([
            'first_name' => 'Staff',
            'last_name' => ucfirst(strtok($email, '@')),
            'email' => $email,
            'password' => bcrypt('secret-password'),
            'role' => $role,
            'company_id' => $location->company_id,
            'location_id' => $location->id,
            'status' => 'active',
        ]);
    }

    private function orderFee(Location $location, array $overrides = []): FeeSupport
    {
        return FeeSupport::create(array_merge([
            'company_id' => $location->company_id,
            'location_id' => $location->id,
            'fee_name' => 'Venue Fee',
            'charge_type' => FeeSupport::CHARGE_FEE,
            'fee_amount' => 5,
            'fee_calculation_type' => FeeSupport::CALCULATION_PERCENTAGE,
            'fee_application_type' => FeeSupport::APPLICATION_ADDITIVE,
            'entity_type' => FeeSupport::ENTITY_ATTRACTION,
            'entity_ids' => [],
            'applies_to_all' => true,
            'is_active' => true,
        ], $overrides));
    }

    private function depositPayload(array $overrides = []): array
    {
        return array_merge([
            'location_id' => $this->taylor->id,
            'fee_name' => 'Booking Fee',
            'fee_amount' => 3.5,
            'fee_calculation_type' => 'percentage',
            'fee_application_type' => 'additive',
            'entity_type' => 'package',
            'entity_ids' => [],
            'applies_to_all' => true,
            'add_on_deposit' => true,
            'is_active' => true,
        ], $overrides);
    }

    private function attraction(Location $location, float $price = 10): Attraction
    {
        return Attraction::create([
            'location_id' => $location->id,
            'name' => 'Laser Tag',
            'description' => 'Tag',
            'category' => 'Activities',
            'price' => $price,
            'pricing_type' => 'per_person',
            'duration' => 30,
            'max_capacity' => 50,
            'is_active' => true,
        ]);
    }

    private function asGuest(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders(['Authorization' => '', 'Accept' => 'application/json']);
    }

    private function asUser(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeaders([
            'Authorization' => 'Bearer ' . $user->createToken('test')->plainTextToken,
            'Accept' => 'application/json',
        ]);
    }

    public function test_only_company_admins_can_add_change_or_delete_fees(): void
    {
        $fee = $this->orderFee($this->taylor);

        foreach (['location_manager', 'attendant'] as $role) {
            $user = $this->staff($role . '@zapzone.test', $role, $this->taylor);

            $this->asUser($user)->postJson('/api/fee-supports', $this->depositPayload())
                ->assertForbidden()
                ->assertJsonPath('success', false)
                ->assertJsonPath('message', 'Only company admins can add or change fees.');
            $this->asUser($user)->putJson("/api/fee-supports/{$fee->id}", ['fee_amount' => 9])->assertForbidden();
            $this->asUser($user)->patchJson("/api/fee-supports/{$fee->id}/toggle-status")->assertForbidden();
            $this->asUser($user)->deleteJson("/api/fee-supports/{$fee->id}")->assertForbidden();
            $this->asUser($user)->postJson('/api/fee-supports/bulk-delete', ['ids' => [$fee->id]])->assertForbidden();
            $this->asUser($user)->getJson("/api/fee-supports/{$fee->id}")->assertOk();
        }

        $this->assertSame(1, FeeSupport::count());
        $this->assertSame('5.00', (string) $fee->fresh()->fee_amount);
        $this->assertTrue($fee->fresh()->is_active);

        $created = $this->asUser($this->admin)->postJson('/api/fee-supports', $this->depositPayload())
            ->assertCreated()
            ->assertJsonPath('data.add_on_deposit', true)
            ->json('data.id');
        $this->asUser($this->admin)->putJson("/api/fee-supports/{$fee->id}", ['fee_amount' => 4.87])->assertOk();
        $this->assertSame('4.87', (string) $fee->fresh()->fee_amount);
        $this->asUser($this->admin)->patchJson("/api/fee-supports/{$fee->id}/toggle-status")->assertOk();
        $this->assertFalse($fee->fresh()->is_active);
        $this->asUser($this->admin)->deleteJson("/api/fee-supports/{$created}")->assertOk();
        $this->asUser($this->admin)->postJson('/api/fee-supports/bulk-delete', ['ids' => [$fee->id]])->assertOk();
        $this->assertSame(0, FeeSupport::count());
    }

    public function test_a_company_admin_only_works_with_their_own_companys_fees_and_locations(): void
    {
        $ours = $this->orderFee($this->taylor);
        $theirs = $this->orderFee($this->flint);

        $this->asUser($this->admin)->getJson("/api/fee-supports/{$theirs->id}")->assertNotFound();
        $this->asUser($this->admin)->putJson("/api/fee-supports/{$theirs->id}", ['fee_amount' => 1])->assertNotFound();
        $this->asUser($this->admin)->patchJson("/api/fee-supports/{$theirs->id}/toggle-status")->assertNotFound();
        $this->asUser($this->admin)->deleteJson("/api/fee-supports/{$theirs->id}")->assertNotFound();
        $this->asUser($this->admin)->postJson('/api/fee-supports/bulk-delete', ['ids' => [$ours->id, $theirs->id]])
            ->assertForbidden()
            ->assertJsonPath('success', false);

        $this->assertNotNull($ours->fresh(), 'a bulk delete with another company\'s fee deletes nothing');
        $this->assertSame('5.00', (string) $theirs->fresh()->fee_amount);
        $this->assertTrue($theirs->fresh()->is_active);

        $this->asUser($this->admin)->postJson('/api/fee-supports', $this->depositPayload(['location_id' => $this->flint->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['location_id' => 'That location is not part of your company.']);
        $this->asUser($this->admin)->putJson("/api/fee-supports/{$ours->id}", ['location_id' => $this->flint->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['location_id' => 'That location is not part of your company.']);

        $createdId = $this->asUser($this->admin)->postJson('/api/fee-supports', $this->depositPayload(['company_id' => $this->otherCompany->id]))
            ->assertCreated()
            ->json('data.id');
        $this->assertSame($this->company->id, (int) FeeSupport::findOrFail($createdId)->company_id, 'the company sent with the fee is ignored');

        $companyWide = $this->asUser($this->admin)->postJson('/api/fee-supports', $this->depositPayload(['location_id' => null, 'entity_type' => 'event']))
            ->assertCreated()
            ->json('data.id');
        $this->assertNull(FeeSupport::findOrFail($companyWide)->location_id);

        $this->asUser($this->admin)->putJson("/api/fee-supports/{$ours->id}", ['company_id' => $this->otherCompany->id, 'fee_name' => 'Venue Fee 2'])->assertOk();
        $this->assertSame($this->company->id, (int) $ours->fresh()->company_id, 'a fee never moves to another company');
        $this->assertSame('Venue Fee 2', $ours->fresh()->fee_name);
    }

    public function test_a_fee_added_on_the_deposit_must_be_a_percentage_on_top_of_a_bookable_item(): void
    {
        $refusals = [
            [['fee_calculation_type' => 'fixed'], 'fee_calculation_type', 'A fee added on the deposit must be a percentage.'],
            [['fee_application_type' => 'inclusive'], 'fee_application_type', 'A fee added on the deposit is added on top of the price, not included in it.'],
            [['charge_type' => 'tax'], 'charge_type', "A tax can't be added on the deposit."],
            [['entity_type' => 'membership'], 'entity_type', 'Fees added on the deposit apply to packages, attractions and events only.'],
            [['fee_amount' => 10.5], 'fee_amount', 'A fee added on the deposit can be at most 10%.'],
            [['fee_amount' => '3.555'], 'fee_amount', 'Use at most two decimals, like 3.5 or 3.25.'],
            [['fee_amount' => 0], 'fee_amount', 'Enter a percentage above 0.'],
            [['fee_amount' => -1], 'fee_amount', 'Enter a percentage above 0.'],
        ];

        foreach ($refusals as [$change, $field, $message]) {
            $this->asUser($this->admin)->postJson('/api/fee-supports', $this->depositPayload($change))
                ->assertStatus(422)
                ->assertJsonValidationErrors([$field => $message]);
        }

        $this->assertSame(0, FeeSupport::count());

        foreach ([10, '3.25', 0.5] as $amount) {
            $this->asUser($this->admin)->postJson('/api/fee-supports', $this->depositPayload(['fee_amount' => $amount]))->assertCreated();
        }

        $this->asUser($this->admin)->postJson('/api/fee-supports', [
            'location_id' => $this->taylor->id,
            'fee_name' => 'Sales Tax',
            'charge_type' => 'tax',
            'fee_amount' => 1.25,
            'fee_calculation_type' => 'fixed',
            'fee_application_type' => 'inclusive',
            'entity_type' => 'membership',
            'entity_ids' => [],
            'applies_to_all' => true,
        ])->assertCreated()->assertJsonPath('data.add_on_deposit', false);

        $orderFee = $this->orderFee($this->taylor, ['fee_calculation_type' => FeeSupport::CALCULATION_FIXED]);
        $this->asUser($this->admin)->putJson("/api/fee-supports/{$orderFee->id}", ['add_on_deposit' => true])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['fee_calculation_type' => 'A fee added on the deposit must be a percentage.']);
        $this->assertFalse($orderFee->fresh()->add_on_deposit);

        [$depositFee] = $this->depositFees($this->taylor, '3.50', ['attraction']);
        $this->asUser($this->admin)->putJson("/api/fee-supports/{$depositFee->id}", ['fee_amount' => 12])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['fee_amount' => 'A fee added on the deposit can be at most 10%.']);
        $this->asUser($this->admin)->putJson("/api/fee-supports/{$depositFee->id}", ['fee_application_type' => 'inclusive'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['fee_application_type' => 'A fee added on the deposit is added on top of the price, not included in it.']);
        $this->asUser($this->admin)->putJson("/api/fee-supports/{$depositFee->id}", ['fee_amount' => 0])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['fee_amount' => 'Enter a percentage above 0.']);
        $this->asUser($this->admin)->putJson("/api/fee-supports/{$depositFee->id}", ['fee_amount' => 2.5])->assertOk();
        $this->assertSame('2.50', (string) $depositFee->fresh()->fee_amount);

        $this->asUser($this->admin)->putJson("/api/fee-supports/{$depositFee->id}", ['add_on_deposit' => false, 'fee_calculation_type' => 'fixed'])->assertOk();
        $this->assertFalse($depositFee->fresh()->add_on_deposit, 'switching back to No makes it an ordinary fee again');
    }

    public function test_fees_added_on_the_deposit_stay_out_of_the_order_total(): void
    {
        $attraction = $this->attraction($this->taylor);
        $this->orderFee($this->taylor);
        $visit = ['scheduled_date' => now('America/Detroit')->addDays(3)->toDateString(), 'scheduled_time' => '14:00'];
        $cart = [['type' => 'attraction', 'id' => $attraction->id, 'quantity' => 2] + $visit];

        $pricerBefore = app(CheckoutPricer::class)->forAttractionPurchase(['quantity' => 2] + $visit, $attraction, null);
        $cartBefore = app(TicketOrderPricer::class)->priceCart($cart);

        [$depositFee] = $this->depositFees($this->taylor, '3.50', ['attraction']);
        $this->depositFees($this->taylor, '3.50', ['membership'], ['fee_name' => 'Never Used']);

        $pricerAfter = app(CheckoutPricer::class)->forAttractionPurchase(['quantity' => 2] + $visit, $attraction, null);
        $cartAfter = app(TicketOrderPricer::class)->priceCart($cart);

        $this->assertSame(21.0, $pricerAfter['expected_total'], '$20.00 plus the 5% venue fee');
        $this->assertSame($pricerBefore['expected_total'], $pricerAfter['expected_total']);
        $this->assertSame($pricerBefore['fees'], $pricerAfter['fees']);
        $this->assertSame(['Venue Fee'], array_column($pricerAfter['fees'], 'fee_name'));

        $this->assertSame($cartBefore['total_amount'], $cartAfter['total_amount']);
        $this->assertSame($cartBefore['fee_total'], $cartAfter['fee_total']);
        $this->assertSame($cartBefore['lines'][0]['total_amount'], $cartAfter['lines'][0]['total_amount']);
        $this->assertSame($cartBefore['lines'][0]['applied_fees'], $cartAfter['lines'][0]['applied_fees']);
        $this->assertSame([], $cartBefore['lines'][0]['payment_fees']);
        $this->assertSame([['fee_support_id' => $depositFee->id, 'fee_name' => 'Booking Fee', 'percent' => '3.50']], $cartAfter['lines'][0]['payment_fees']);

        $forEntity = '/api/fee-supports/for-entity?' . http_build_query(['entity_type' => 'attraction', 'entity_id' => $attraction->id, 'base_price' => 20, 'location_id' => $this->taylor->id]);

        $this->asGuest()->getJson($forEntity)
            ->assertOk()
            ->assertJsonPath('data.original_base_price', 20)
            ->assertJsonPath('data.displayed_base_price', 20)
            ->assertJsonPath('data.total', 21)
            ->assertJsonCount(1, 'data.fees')
            ->assertJsonPath('data.fees.0.fee_name', 'Venue Fee')
            ->assertJsonPath('data.payment_fees', [['fee_support_id' => $depositFee->id, 'fee_name' => 'Booking Fee', 'percent' => '3.50']])
            ->assertJsonPath('data.payment_fees_apply', true);

        $attendant = $this->staff('desk@zapzone.test', 'attendant', $this->taylor);
        $this->asUser($attendant)->getJson($forEntity)
            ->assertOk()
            ->assertJsonPath('data.total', 21)
            ->assertJsonCount(1, 'data.payment_fees')
            ->assertJsonPath('data.payment_fees_apply', false);

        $this->asGuest()->getJson('/api/fee-supports/for-entity?' . http_build_query(['entity_type' => 'membership', 'entity_id' => 1, 'base_price' => 20, 'location_id' => $this->taylor->id]))
            ->assertOk()
            ->assertJsonPath('data.fees', [])
            ->assertJsonPath('data.payment_fees', [])
            ->assertJsonPath('data.payment_fees_apply', false);

        $this->asGuest()->postJson('/api/ticket-orders/quote', ['items' => $cart])
            ->assertOk()
            ->assertJsonPath('data.total_amount', 21)
            ->assertJsonPath('data.fee_total', 1)
            ->assertJsonPath('data.lines.0.payment_fees.0.percent', '3.50')
            ->assertJsonPath('data.payment_fees_apply', true)
            ->assertJsonPath('payment_fees_apply', true);

        $this->asUser($attendant)->postJson('/api/ticket-orders/quote', ['items' => $cart])
            ->assertOk()
            ->assertJsonPath('data.total_amount', 21)
            ->assertJsonPath('data.payment_fees_apply', false)
            ->assertJsonPath('payment_fees_apply', false);

        $this->asUser($attendant)->getJson("/api/fee-supports/location/{$this->taylor->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.fee_name', 'Venue Fee');

        $this->asUser($attendant)->getJson('/api/fee-supports?add_on_deposit=1')
            ->assertOk()
            ->assertJsonPath('data.pagination.total', 2);
    }

    public function test_another_companys_fees_never_reach_this_companys_prices(): void
    {
        $attraction = $this->attraction($this->taylor);
        $this->orderFee($this->flint, ['location_id' => null, 'fee_name' => 'Their Fee']);
        $this->depositFees($this->flint, '3.50', ['attraction'], ['location_id' => null, 'fee_name' => 'Their Booking Fee']);

        $this->asGuest()->getJson('/api/fee-supports/for-entity?' . http_build_query(['entity_type' => 'attraction', 'entity_id' => $attraction->id, 'base_price' => 20, 'location_id' => $this->taylor->id]))
            ->assertOk()
            ->assertJsonPath('data.total', 20)
            ->assertJsonPath('data.fees', [])
            ->assertJsonPath('data.payment_fees', [])
            ->assertJsonPath('data.payment_fees_apply', false);

        $this->asUser($this->admin)->getJson("/api/fee-supports/location/{$this->taylor->id}")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }
}
