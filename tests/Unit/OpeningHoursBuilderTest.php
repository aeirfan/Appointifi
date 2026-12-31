<?php

namespace Tests\Unit;

use App\Services\OpeningHoursBuilder;
use PHPUnit\Framework\TestCase;

class OpeningHoursBuilderTest extends TestCase
{
    public function test_validate_input_accepts_valid_ranges_and_closed_days(): void
    {
        $builder = new OpeningHoursBuilder;

        $errors = $builder->validateInput([
            'monday' => ['open' => '09:00', 'close' => '17:00'],
            'tuesday' => ['open' => '10:00', 'close' => '10:00'],
            'wednesday' => ['open' => '09:00'], // closed flag below overrides this
        ], [
            'tuesday' => '1',
            'wednesday' => '1',
        ]);

        $this->assertSame([], $errors);
    }

    public function test_validate_input_rejects_inverted_and_partial_hours(): void
    {
        $builder = new OpeningHoursBuilder;

        $errors = $builder->validateInput([
            'monday' => ['open' => '17:00', 'close' => '09:00'],
            'tuesday' => ['open' => '09:00'],
        ]);

        $this->assertCount(2, $errors);
        $this->assertStringContainsString('Monday', $errors[0]);
        $this->assertStringContainsString('Tuesday', $errors[1]);
    }

    public function test_build_from_request_preserves_existing_hours_when_blank(): void
    {
        $builder = new OpeningHoursBuilder;

        $existing = [
            'monday' => ['open' => '09:00', 'close' => '17:00'],
            'tuesday' => ['open' => '10:00', 'close' => '18:00'],
        ];

        $result = $builder->buildFromRequest([
            'monday' => ['open' => '08:00', 'close' => '16:00'],
            'tuesday' => ['open' => null, 'close' => null],
        ], [
            'wednesday' => '1',
        ], $existing);

        $this->assertSame(['open' => '08:00', 'close' => '16:00'], $result['monday']);
        $this->assertSame(['open' => '10:00', 'close' => '18:00'], $result['tuesday']);
        $this->assertNull($result['wednesday']);
    }
}
