<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Location;
use App\Models\User;
use App\Support\BookingFee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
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

        $this->taylor->update(['booking_fee_percent' => 3.5]);
        $this->assertSame(1.75, BookingFee::forAmount(50, $this->taylor->fresh()));
        $this->assertSame(0.35, BookingFee::forAmount('10.00', $this->taylor->fresh()));
        $this->assertSame(0.0, BookingFee::forAmount(50, $this->canton->fresh()), 'each location has its own rate, off by default');
        $this->assertSame(0.0, BookingFee::forAmount(50, null));
    }

    public function test_only_a_company_admin_can_change_a_locations_booking_fee(): void
    {
        $admin = $this->staff('owner@zapzone.test', 'company_admin', $this->taylor);
        $manager = $this->staff('lead@zapzone.test', 'location_manager', $this->taylor);
        $attendant = $this->staff('desk@zapzone.test', 'attendant', $this->taylor);

        $this->actingAs($admin, 'sanctum')->putJson("/api/locations/{$this->taylor->id}", ['booking_fee_percent' => 3.5])->assertOk();
        $this->assertSame('3.50', (string) $this->taylor->fresh()->booking_fee_percent);
        $this->actingAs($admin, 'sanctum')->putJson("/api/locations/{$this->canton->id}", ['booking_fee_percent' => '2.25'])->assertOk();
        $this->assertSame('2.25', (string) $this->canton->fresh()->booking_fee_percent, 'two locations, two rates');

        $this->actingAs($manager, 'sanctum')->putJson("/api/locations/{$this->taylor->id}", ['booking_fee_percent' => 1])
            ->assertForbidden()
            ->assertJsonPath('message', 'Only a company admin can change the booking fee.');
        $this->actingAs($manager, 'sanctum')->putJson("/api/locations/{$this->taylor->id}", ['phone' => '3135550000'])->assertOk();
        $this->assertSame('3.50', (string) $this->taylor->fresh()->booking_fee_percent);
        $this->actingAs($attendant, 'sanctum')->putJson("/api/locations/{$this->taylor->id}", ['booking_fee_percent' => 1])->assertForbidden();

        $otherCompany = Company::create(['company_name' => 'Other Co', 'email' => 'o@other.test', 'phone' => '5550000000', 'address' => '9 Elm St']);
        $theirAdmin = $this->staff('admin@other.test', 'company_admin', $this->location($otherCompany, 'Flint'), $otherCompany);
        $this->actingAs($theirAdmin, 'sanctum')->putJson("/api/locations/{$this->taylor->id}", ['booking_fee_percent' => 9])->assertForbidden();
        $this->assertSame('3.50', (string) $this->taylor->fresh()->booking_fee_percent);

        foreach ([11, -1, '3.555', 'abc'] as $bad) {
            $this->actingAs($admin, 'sanctum')->putJson("/api/locations/{$this->taylor->id}", ['booking_fee_percent' => $bad])->assertStatus(422);
        }
        $this->assertSame('3.50', (string) $this->taylor->fresh()->booking_fee_percent);
    }
}
