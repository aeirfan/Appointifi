<?php

namespace Tests\Support;

use App\Models\Appointment;
use App\Models\Business;
use App\Models\Service;
use App\Models\User;
use Carbon\Carbon;

trait CreatesBusinessData
{
    protected function createCustomer(array $attributes = []): User
    {
        return User::factory()->create(array_merge(['role' => 'customer'], $attributes));
    }

    protected function createOwner(array $attributes = []): User
    {
        return User::factory()->create(array_merge(['role' => 'owner'], $attributes));
    }

    protected function defaultOpeningHours(): array
    {
        $hours = [];

        foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
            $hours[$day] = ['open' => '09:00', 'close' => '17:00'];
        }

        return $hours;
    }

    protected function createBusiness(?User $owner = null, array $overrides = []): Business
    {
        $owner ??= $this->createOwner();

        $business = Business::create(array_merge([
            'owner_id' => $owner->id,
            'name' => 'Test Salon',
            'description' => 'A test business',
        ], $overrides));

        $business->locations()->create([
            'address' => '123 Test Street',
            'city' => 'Testville',
            'latitude' => 3.139,
            'longitude' => 101.6869,
            'opening_hours' => $this->defaultOpeningHours(),
        ]);

        return $business;
    }

    protected function createService(Business $business, array $overrides = []): Service
    {
        return $business->services()->create(array_merge([
            'name' => 'Haircut',
            'description' => 'Basic haircut',
            'duration' => 60,
            'price' => 50.00,
        ], $overrides));
    }

    protected function createAppointment(
        User $customer,
        Business $business,
        Service $service,
        Carbon|string $startTime,
        array $overrides = []
    ): Appointment {
        $start = $startTime instanceof Carbon ? $startTime->copy() : Carbon::parse($startTime);
        $end = $start->copy()->addMinutes($service->duration);

        return Appointment::create(array_merge([
            'customer_id' => $customer->id,
            'business_id' => $business->id,
            'service_id' => $service->id,
            'start_time' => $start,
            'end_time' => $end,
            'status' => 'confirmed',
        ], $overrides));
    }
}
