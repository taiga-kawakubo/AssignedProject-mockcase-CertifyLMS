<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use App\UseCases\Meeting\FetchAvailabilityAction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Tests\TestCase;

class FetchAvailabilityActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_slots_for_the_enrollments_certification_excluding_existing_bookings(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->inProgress()->create(['meeting_url' => 'https://meet.example.com/action-test']);
        $certification = Certification::factory()->published()->create();
        $admin = User::factory()->admin()->create();
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
        CoachAvailability::factory()->forCoach($coach)->onDay(Carbon::MONDAY)
            ->timeRange('09:00:00', '12:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        $scheduledAt = now()->addWeek()->setTime(10, 0);
        Meeting::factory()->forCoach($coach)->forEnrollment($enrollment)->reserved()
            ->create(['scheduled_at' => $scheduledAt]);

        // Act
        $slots = app(FetchAvailabilityAction::class)($enrollment, $scheduledAt->copy()->startOfDay());

        // Assert
        $this->assertInstanceOf(Collection::class, $slots);
        $this->assertSame(['09:00', '11:00'], $slots->map(fn ($slot) => $slot['slot_start']->format('H:i'))->values()->all());
        foreach ($slots as $slot) {
            $this->assertSame($scheduledAt->toDateString(), $slot['slot_start']->toDateString());
            $this->assertSame(1, $slot['available_coach_count']);
            $this->assertTrue($slot['slot_start']->copy()->addHour()->equalTo($slot['slot_end']));
        }
    }

    public function test_returns_an_empty_collection_on_a_day_without_availability(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 3]);
        $coach = User::factory()->coach()->inProgress()->create(['meeting_url' => 'https://meet.example.com/action-test']);
        $certification = Certification::factory()->published()->create();
        $admin = User::factory()->admin()->create();
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
        CoachAvailability::factory()->forCoach($coach)->onDay(Carbon::MONDAY)
            ->timeRange('09:00:00', '12:00:00')->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->for($certification)->learning()->create();

        $scheduledAt = now()->addWeek()->setTime(10, 0);

        // Act
        $slots = app(FetchAvailabilityAction::class)($enrollment, $scheduledAt->copy()->addDay());

        // Assert
        $this->assertInstanceOf(Collection::class, $slots);
        $this->assertTrue($slots->isEmpty());
    }
}
