<?php

namespace Tests\Feature;

use App\Models\Business;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Support\CreatesBusinessData;
use Tests\TestCase;

class BusinessManagementTest extends TestCase
{
    use CreatesBusinessData, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2027-01-04 08:00:00'));

        // Avoid real network calls to Nominatim during tests.
        Http::fake([
            'nominatim.openstreetmap.org/*' => Http::response([
                ['lat' => '3.1390000', 'lon' => '101.6869000'],
            ], 200),
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_owner_without_business_is_redirected_to_profile_creation(): void
    {
        $owner = $this->createOwner();

        $this->actingAs($owner)->get(route('business.dashboard'))
            ->assertRedirect(route('business.profile.create'));
        $this->actingAs($owner)->get(route('business.appointments'))
            ->assertRedirect(route('business.profile.create'));
        $this->actingAs($owner)->get(route('business.services.index'))
            ->assertForbidden();
    }

    public function test_owner_can_create_business_profile_with_location_and_hours(): void
    {
        $owner = $this->createOwner();

        $response = $this->actingAs($owner)->post(route('business.profile.store'), [
            'business_name' => 'My New Salon',
            'description' => 'Best salon in town',
            'address' => '123 Main St',
            'city' => 'Kuala Lumpur',
            'hours' => [
                'monday' => ['open' => '09:00', 'close' => '17:00'],
                'tuesday' => ['open' => '10:00', 'close' => '18:00'],
            ],
            'closed' => ['wednesday' => '1'],
        ]);

        $response->assertRedirect(route('business.dashboard'));
        $this->assertDatabaseHas('businesses', [
            'owner_id' => $owner->id,
            'name' => 'My New Salon',
        ]);

        $business = Business::where('owner_id', $owner->id)->firstOrFail();
        $location = $business->locations()->firstOrFail();

        $this->assertSame('123 Main St', $location->address);
        $this->assertSame('Kuala Lumpur', $location->city);
        $this->assertEqualsWithDelta(3.139, (float) $location->latitude, 0.001);
        $this->assertSame(['open' => '09:00', 'close' => '17:00'], $location->opening_hours['monday']);
        $this->assertNull($location->opening_hours['wednesday']);
    }

    public function test_business_profile_rejects_invalid_opening_hours(): void
    {
        $owner = $this->createOwner();

        $response = $this->actingAs($owner)->post(route('business.profile.store'), [
            'business_name' => 'My New Salon',
            'address' => '123 Main St',
            'city' => 'Kuala Lumpur',
            'hours' => [
                'monday' => ['open' => '17:00', 'close' => '09:00'],
                'tuesday' => ['open' => '09:00'],
            ],
        ]);

        $response->assertSessionHasErrors('hours');
        $this->assertDatabaseCount('businesses', 0);
    }

    public function test_owner_can_update_business_profile(): void
    {
        $owner = $this->createOwner();
        $business = $this->createBusiness($owner);

        $response = $this->actingAs($owner)->patch(route('business.profile.update'), [
            'business_name' => 'Renamed Salon',
            'description' => 'Updated',
            'address' => '456 New Road',
            'city' => 'Penang',
            'hours' => [
                'monday' => ['open' => '08:00', 'close' => '16:00'],
            ],
        ]);

        $response->assertRedirect(route('business.profile.edit'));
        $business->refresh();
        $this->assertSame('Renamed Salon', $business->name);
        $location = $business->locations()->firstOrFail();
        $this->assertSame('456 New Road', $location->address);
        $this->assertSame('08:00', $location->opening_hours['monday']['open']);
    }

    public function test_location_update_rejects_invalid_opening_hours(): void
    {
        $owner = $this->createOwner();
        $business = $this->createBusiness($owner);

        $response = $this->actingAs($owner)->patch(route('business.location.update'), [
            'address' => '123 Test Street',
            'city' => 'Testville',
            'hours' => [
                'monday' => ['open' => '09:00', 'close' => '09:00'],
            ],
        ]);

        $response->assertSessionHasErrors('hours');
        $this->assertSame('09:00', $business->locations()->first()->opening_hours['monday']['open']);
        $this->assertSame('17:00', $business->locations()->first()->opening_hours['monday']['close']);
    }

    public function test_owner_can_create_update_and_delete_own_service(): void
    {
        $owner = $this->createOwner();
        $this->createBusiness($owner);

        $this->actingAs($owner)->post(route('business.services.store'), [
            'name' => 'Massage',
            'duration' => 45,
            'price' => 80,
        ])->assertRedirect(route('business.services.index'));

        $this->assertDatabaseHas('services', ['name' => 'Massage', 'duration' => 45]);

        $service = \App\Models\Service::where('name', 'Massage')->firstOrFail();

        $this->actingAs($owner)->put(route('business.services.update', $service), [
            'name' => 'Deep Tissue Massage',
            'duration' => 60,
            'price' => 100,
        ])->assertRedirect(route('business.services.index'));

        $this->assertSame('Deep Tissue Massage', $service->fresh()->name);

        $this->actingAs($owner)->delete(route('business.services.destroy', $service))
            ->assertRedirect(route('business.services.index'));
        $this->assertDatabaseMissing('services', ['id' => $service->id]);
    }

    public function test_owner_cannot_modify_services_of_another_business(): void
    {
        $owner = $this->createOwner();
        $this->createBusiness($owner);

        $otherOwner = $this->createOwner();
        $otherBusiness = $this->createBusiness($otherOwner);
        $otherService = $this->createService($otherBusiness);

        $this->actingAs($owner)->get(route('business.services.edit', $otherService))->assertForbidden();
        $this->actingAs($owner)->put(route('business.services.update', $otherService), [
            'name' => 'Hacked',
            'duration' => 30,
        ])->assertForbidden();
        $this->actingAs($owner)->delete(route('business.services.destroy', $otherService))->assertForbidden();

        $this->assertSame('Haircut', $otherService->fresh()->name);
    }

    public function test_owner_cannot_delete_service_with_upcoming_appointments(): void
    {
        $owner = $this->createOwner();
        $customer = $this->createCustomer();
        $business = $this->createBusiness($owner);
        $service = $this->createService($business);
        $this->createAppointment($customer, $business, $service, '2027-01-05 10:00:00');

        $response = $this->actingAs($owner)->delete(route('business.services.destroy', $service));

        $response->assertSessionHas('error');
        $this->assertDatabaseHas('services', ['id' => $service->id]);
    }

    public function test_owner_can_manage_holidays(): void
    {
        $owner = $this->createOwner();
        $business = $this->createBusiness($owner);

        $this->actingAs($owner)->post(route('business.holidays.store'), [
            'date' => '2027-02-01',
            'name' => 'Company Day',
        ])->assertRedirect(route('business.profile.edit'));

        $holiday = $business->holidays()->firstOrFail();
        $this->assertSame('Company Day', $holiday->name);

        $this->actingAs($owner)->delete(route('business.holidays.delete', $holiday->id))
            ->assertRedirect(route('business.profile.edit'));
        $this->assertDatabaseMissing('holidays', ['id' => $holiday->id]);
    }

    public function test_owner_can_manage_recurring_blocks(): void
    {
        $owner = $this->createOwner();
        $business = $this->createBusiness($owner);

        $this->actingAs($owner)->post(route('business.recurring-blocks.store'), [
            'title' => 'Lunch Break',
            'start_time' => '12:00',
            'end_time' => '13:00',
            'days_of_week' => ['monday', 'tuesday'],
        ])->assertRedirect(route('business.profile.edit'));

        $block = $business->recurringBlockedTimes()->firstOrFail();
        $this->assertSame(['monday', 'tuesday'], $block->days_of_week);

        $this->actingAs($owner)->post(route('business.recurring-blocks.store'), [
            'start_time' => '13:00',
            'end_time' => '12:00',
            'days_of_week' => ['monday'],
        ])->assertSessionHasErrors('end_time');

        $this->actingAs($owner)->delete(route('business.recurring-blocks.delete', $block->id))
            ->assertRedirect(route('business.profile.edit'));
        $this->assertDatabaseMissing('recurring_blocked_times', ['id' => $block->id]);
    }

    public function test_owner_cannot_delete_another_businesses_holiday_or_block(): void
    {
        $owner = $this->createOwner();
        $this->createBusiness($owner);

        $otherOwner = $this->createOwner();
        $otherBusiness = $this->createBusiness($otherOwner);
        $holiday = $otherBusiness->holidays()->create(['date' => '2027-02-01', 'name' => 'Other']);
        $block = $otherBusiness->recurringBlockedTimes()->create([
            'start_time' => '12:00',
            'end_time' => '13:00',
            'days_of_week' => ['monday'],
        ]);

        $this->actingAs($owner)->delete(route('business.holidays.delete', $holiday->id));
        $this->actingAs($owner)->delete(route('business.recurring-blocks.delete', $block->id));

        $this->assertDatabaseHas('holidays', ['id' => $holiday->id]);
        $this->assertDatabaseHas('recurring_blocked_times', ['id' => $block->id]);
    }
}
