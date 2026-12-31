<?php

namespace Tests\Feature;

use App\Mail\AppointmentStatusUpdatedToCustomer;
use App\Mail\BookingCancelledCustomer;
use App\Mail\BookingCancelledOwner;
use App\Mail\BookingCreatedCustomer;
use App\Mail\BookingCreatedOwner;
use App\Services\AvailabilityService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\CreatesBusinessData;
use Tests\TestCase;

class BookingFlowTest extends TestCase
{
    use CreatesBusinessData, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Monday 4 Jan 2027, 08:00 UTC
        Carbon::setTestNow(Carbon::parse('2027-01-04 08:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    public function test_customer_can_browse_businesses(): void
    {
        $customer = $this->createCustomer();
        $this->createBusiness(null, ['name' => 'Fresh Cuts']);

        $response = $this->actingAs($customer)->get('/businesses');

        $response->assertOk();
        $response->assertSee('Fresh Cuts');
    }

    public function test_customer_can_view_business_details(): void
    {
        $customer = $this->createCustomer();
        $business = $this->createBusiness(null, ['name' => 'Fresh Cuts']);
        $this->createService($business, ['name' => 'Beard Trim']);

        $response = $this->actingAs($customer)->get(route('bookings.show', $business));

        $response->assertOk();
        $response->assertSee('Fresh Cuts');
        $response->assertSee('Beard Trim');
    }

    public function test_customer_can_view_availability(): void
    {
        $customer = $this->createCustomer();
        $business = $this->createBusiness();
        $service = $this->createService($business);

        $response = $this->actingAs($customer)->get(
            route('bookings.availability', [$business, $service]).'?date=2027-01-05'
        );

        $response->assertOk();
        $response->assertSee('10:00 AM');
    }

    public function test_availability_rejects_service_from_another_business(): void
    {
        $customer = $this->createCustomer();
        $business = $this->createBusiness();
        $otherBusiness = $this->createBusiness();
        $otherService = $this->createService($otherBusiness);

        $response = $this->actingAs($customer)->get(
            route('bookings.availability', [$business, $otherService]).'?date=2027-01-05'
        );

        $response->assertNotFound();
    }

    public function test_availability_excludes_booked_blocked_and_holiday_dates(): void
    {
        $customer = $this->createCustomer();
        $business = $this->createBusiness();
        $service = $this->createService($business);

        $this->createAppointment($customer, $business, $service, '2027-01-05 10:00:00');
        $business->recurringBlockedTimes()->create([
            'title' => 'Lunch',
            'start_time' => '12:00',
            'end_time' => '13:00',
            'days_of_week' => ['tuesday'],
        ]);
        $business->holidays()->create(['date' => '2027-01-06', 'name' => 'Holiday']);

        $availability = app(AvailabilityService::class);

        $slots = $availability->getAvailableSlots($business, $service, Carbon::parse('2027-01-05'));
        $times = $slots->pluck('formatted_time')->all();

        $this->assertNotContains('10:00 AM', $times);
        $this->assertNotContains('12:00 PM', $times);
        $this->assertContains('11:00 AM', $times);

        $holidaySlots = $availability->getAvailableSlots($business, $service, Carbon::parse('2027-01-06'));
        $this->assertTrue($holidaySlots->isEmpty());
        $this->assertSame('Holiday: Holiday', $availability->getUnavailabilityReason($business, Carbon::parse('2027-01-06')));
    }

    public function test_customer_can_book_an_available_slot_and_emails_are_sent(): void
    {
        Mail::fake();

        $customer = $this->createCustomer();
        $business = $this->createBusiness();
        $service = $this->createService($business);

        $response = $this->actingAs($customer)->post(route('bookings.store'), [
            'business_id' => $business->id,
            'service_id' => $service->id,
            'start_time' => '2027-01-05 10:00:00',
        ]);

        $response->assertRedirect(route('bookings.my-bookings'));
        $response->assertSessionHas('status', 'Booking confirmed!');
        $this->assertDatabaseHas('appointments', [
            'customer_id' => $customer->id,
            'business_id' => $business->id,
            'service_id' => $service->id,
            'status' => 'confirmed',
        ]);

        Mail::assertSent(BookingCreatedCustomer::class);
        Mail::assertSent(BookingCreatedOwner::class);
    }

    public function test_booking_rejects_service_from_another_business(): void
    {
        $customer = $this->createCustomer();
        $business = $this->createBusiness();
        $otherBusiness = $this->createBusiness();
        $otherService = $this->createService($otherBusiness);

        $response = $this->actingAs($customer)->post(route('bookings.store'), [
            'business_id' => $business->id,
            'service_id' => $otherService->id,
            'start_time' => '2027-01-05 10:00:00',
        ]);

        $response->assertSessionHasErrors('service_id');
        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_booking_rejects_time_outside_opening_hours(): void
    {
        $customer = $this->createCustomer();
        $business = $this->createBusiness();
        $service = $this->createService($business);

        $response = $this->actingAs($customer)->post(route('bookings.store'), [
            'business_id' => $business->id,
            'service_id' => $service->id,
            'start_time' => '2027-01-05 18:00:00',
        ]);

        $response->assertSessionHas('error');
        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_booking_rejects_slot_that_would_end_after_closing(): void
    {
        $customer = $this->createCustomer();
        $business = $this->createBusiness();
        $service = $this->createService($business, ['duration' => 60]);

        $response = $this->actingAs($customer)->post(route('bookings.store'), [
            'business_id' => $business->id,
            'service_id' => $service->id,
            'start_time' => '2027-01-05 16:30:00',
        ]);

        $response->assertSessionHas('error');
        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_booking_rejects_holidays(): void
    {
        $customer = $this->createCustomer();
        $business = $this->createBusiness();
        $service = $this->createService($business);
        $business->holidays()->create(['date' => '2027-01-05', 'name' => 'Closed Day']);

        $response = $this->actingAs($customer)->post(route('bookings.store'), [
            'business_id' => $business->id,
            'service_id' => $service->id,
            'start_time' => '2027-01-05 10:00:00',
        ]);

        $response->assertSessionHas('error');
        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_booking_rejects_recurring_blocked_times(): void
    {
        $customer = $this->createCustomer();
        $business = $this->createBusiness();
        $service = $this->createService($business);
        $business->recurringBlockedTimes()->create([
            'title' => 'Lunch',
            'start_time' => '10:00',
            'end_time' => '11:00',
            'days_of_week' => ['tuesday'],
        ]);

        $response = $this->actingAs($customer)->post(route('bookings.store'), [
            'business_id' => $business->id,
            'service_id' => $service->id,
            'start_time' => '2027-01-05 10:00:00',
        ]);

        $response->assertSessionHas('error');
        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_booking_requires_at_least_30_minutes_lead_time(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-04 09:45:00'));

        $customer = $this->createCustomer();
        $business = $this->createBusiness();
        $service = $this->createService($business);

        $response = $this->actingAs($customer)->post(route('bookings.store'), [
            'business_id' => $business->id,
            'service_id' => $service->id,
            'start_time' => '2027-01-04 10:00:00',
        ]);

        $response->assertSessionHas('error');
        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_booking_rejects_double_booking(): void
    {
        $customer = $this->createCustomer();
        $otherCustomer = $this->createCustomer();
        $business = $this->createBusiness();
        $service = $this->createService($business);

        $this->createAppointment($otherCustomer, $business, $service, '2027-01-05 10:00:00');

        $response = $this->actingAs($customer)->post(route('bookings.store'), [
            'business_id' => $business->id,
            'service_id' => $service->id,
            'start_time' => '2027-01-05 10:00:00',
        ]);

        $response->assertSessionHas('error');
        $this->assertDatabaseCount('appointments', 1);
    }

    public function test_cancelled_appointment_frees_the_slot(): void
    {
        $customer = $this->createCustomer();
        $otherCustomer = $this->createCustomer();
        $business = $this->createBusiness();
        $service = $this->createService($business);

        $this->createAppointment($otherCustomer, $business, $service, '2027-01-05 10:00:00', [
            'status' => 'cancelled',
        ]);

        $response = $this->actingAs($customer)->post(route('bookings.store'), [
            'business_id' => $business->id,
            'service_id' => $service->id,
            'start_time' => '2027-01-05 10:00:00',
        ]);

        $response->assertRedirect(route('bookings.my-bookings'));
        $this->assertDatabaseCount('appointments', 2);
    }

    public function test_customer_can_view_own_bookings(): void
    {
        $customer = $this->createCustomer();
        $business = $this->createBusiness(null, ['name' => 'Test Salon']);
        $service = $this->createService($business);
        $this->createAppointment($customer, $business, $service, '2027-01-05 10:00:00');

        $response = $this->actingAs($customer)->get(route('bookings.my-bookings'));

        $response->assertOk();
        $response->assertSee('Test Salon');
        $response->assertSee('Haircut');
    }

    public function test_customer_can_cancel_own_future_appointment(): void
    {
        Mail::fake();

        $customer = $this->createCustomer();
        $business = $this->createBusiness();
        $service = $this->createService($business);
        $appointment = $this->createAppointment($customer, $business, $service, '2027-01-05 10:00:00');

        $response = $this->actingAs($customer)->patch(route('bookings.cancel', $appointment));

        $response->assertRedirect(route('bookings.my-bookings'));
        $this->assertSame('cancelled', $appointment->fresh()->status);
        Mail::assertSent(BookingCancelledCustomer::class);
        Mail::assertSent(BookingCancelledOwner::class);
    }

    public function test_customer_cannot_cancel_another_customers_appointment(): void
    {
        $customer = $this->createCustomer();
        $otherCustomer = $this->createCustomer();
        $business = $this->createBusiness();
        $service = $this->createService($business);
        $appointment = $this->createAppointment($otherCustomer, $business, $service, '2027-01-05 10:00:00');

        $response = $this->actingAs($customer)->patch(route('bookings.cancel', $appointment));

        $response->assertForbidden();
        $this->assertSame('confirmed', $appointment->fresh()->status);
    }

    public function test_customer_cannot_cancel_past_appointment(): void
    {
        $customer = $this->createCustomer();
        $business = $this->createBusiness();
        $service = $this->createService($business);
        $appointment = $this->createAppointment($customer, $business, $service, '2027-01-03 10:00:00');

        $response = $this->actingAs($customer)->patch(route('bookings.cancel', $appointment));

        $response->assertSessionHas('error');
        $this->assertSame('confirmed', $appointment->fresh()->status);
    }

    public function test_owner_cannot_access_customer_booking_routes(): void
    {
        $owner = $this->createOwner();
        $business = $this->createBusiness($owner);
        $service = $this->createService($business);

        $this->actingAs($owner)->get('/businesses')->assertForbidden();
        $this->actingAs($owner)->post(route('bookings.store'), [
            'business_id' => $business->id,
            'service_id' => $service->id,
            'start_time' => '2027-01-05 10:00:00',
        ])->assertForbidden();

        $this->assertDatabaseCount('appointments', 0);
    }

    public function test_customer_cannot_access_business_owner_routes(): void
    {
        $customer = $this->createCustomer();

        $this->actingAs($customer)->get(route('business.dashboard'))->assertForbidden();
        $this->actingAs($customer)->get(route('business.appointments'))->assertForbidden();
        $this->actingAs($customer)->post(route('business.services.store'), [
            'name' => 'Haircut',
            'duration' => 30,
        ])->assertForbidden();
    }

    public function test_dashboard_redirects_by_role(): void
    {
        $customer = $this->createCustomer();
        $owner = $this->createOwner();

        $this->actingAs($customer)->get('/dashboard')
            ->assertRedirect(route('customer.dashboard'));
        $this->actingAs($owner)->get('/dashboard')
            ->assertRedirect(route('business.dashboard'));
    }

    public function test_owner_can_update_appointment_status(): void
    {
        Mail::fake();

        $owner = $this->createOwner();
        $customer = $this->createCustomer();
        $business = $this->createBusiness($owner);
        $service = $this->createService($business);
        $appointment = $this->createAppointment($customer, $business, $service, '2027-01-05 10:00:00');

        $response = $this->actingAs($owner)->patch(
            route('business.appointments.update-status', $appointment),
            ['status' => 'completed']
        );

        $response->assertRedirect();
        $this->assertSame('completed', $appointment->fresh()->status);
        Mail::assertSent(AppointmentStatusUpdatedToCustomer::class);
    }

    public function test_owner_cannot_update_appointment_of_another_business(): void
    {
        $owner = $this->createOwner();
        $this->createBusiness($owner);
        $otherOwner = $this->createOwner();
        $customer = $this->createCustomer();
        $otherBusiness = $this->createBusiness($otherOwner);
        $service = $this->createService($otherBusiness);
        $appointment = $this->createAppointment($customer, $otherBusiness, $service, '2027-01-05 10:00:00');

        $response = $this->actingAs($owner)->patch(
            route('business.appointments.update-status', $appointment),
            ['status' => 'completed']
        );

        $response->assertNotFound();
        $this->assertSame('confirmed', $appointment->fresh()->status);
    }

    public function test_owner_sees_only_their_own_appointments(): void
    {
        $owner = $this->createOwner();
        $otherOwner = $this->createOwner();
        $customer = $this->createCustomer();
        $business = $this->createBusiness($owner, ['name' => 'My Salon']);
        $service = $this->createService($business);
        $otherBusiness = $this->createBusiness($otherOwner, ['name' => 'Other Salon']);
        $otherService = $this->createService($otherBusiness, ['name' => 'Other Service']);

        $this->createAppointment($customer, $business, $service, '2027-01-05 10:00:00');
        $this->createAppointment($customer, $otherBusiness, $otherService, '2027-01-05 11:00:00');

        $response = $this->actingAs($owner)->get(route('business.appointments'));

        $response->assertOk();
        $response->assertSee('Haircut');
        $response->assertDontSee('Other Service');
    }
}
