<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\User;
use App\UseCases\Meeting\IndexAsCoachAction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IndexAsCoachActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_lists_only_own_upcoming_meetings(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        $coach = User::factory()->coach()->create();
        $meetings = [
            'near' => Meeting::factory()->forCoach($coach)->reserved()->create(['scheduled_at' => now()->addDay()]),
            'far' => Meeting::factory()->forCoach($coach)->reserved()->create(['scheduled_at' => now()->addDays(2)]),
            'past' => Meeting::factory()->forCoach($coach)->completed()->create(['scheduled_at' => now()->subDay()]),
        ];
        Meeting::factory()->reserved()->create();

        // Act
        $result = app(IndexAsCoachAction::class)($coach, []);

        // Assert
        $this->assertSame([$meetings['near']->id, $meetings['far']->id], $result['meetings']->pluck('id')->all());
        $this->assertSame('upcoming', $result['filter']);
        $this->assertNull($result['studentFilter']);
        $this->assertNull($result['enrollmentFilter']);
        foreach ($result['meetings'] as $meeting) {
            $this->assertTrue($meeting->relationLoaded('student'));
            $this->assertTrue($meeting->enrollment->relationLoaded('certification'));
        }
    }

    public function test_lists_only_own_past_meetings(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        $coach = User::factory()->coach()->create();
        $meetings = [
            'near' => Meeting::factory()->forCoach($coach)->reserved()->create(['scheduled_at' => now()->addDay()]),
            'far' => Meeting::factory()->forCoach($coach)->reserved()->create(['scheduled_at' => now()->addDays(2)]),
            'past' => Meeting::factory()->forCoach($coach)->completed()->create(['scheduled_at' => now()->subDay()]),
        ];
        Meeting::factory()->reserved()->create();

        // Act
        $result = app(IndexAsCoachAction::class)($coach, ['filter' => 'past']);

        // Assert
        $this->assertSame([$meetings['past']->id], $result['meetings']->pluck('id')->all());
        $this->assertSame('past', $result['filter']);
        $this->assertNull($result['studentFilter']);
        $this->assertNull($result['enrollmentFilter']);
        foreach ($result['meetings'] as $meeting) {
            $this->assertTrue($meeting->relationLoaded('student'));
            $this->assertTrue($meeting->enrollment->relationLoaded('certification'));
        }
    }

    public function test_lists_only_own_all_meetings(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        $coach = User::factory()->coach()->create();
        $meetings = [
            'near' => Meeting::factory()->forCoach($coach)->reserved()->create(['scheduled_at' => now()->addDay()]),
            'far' => Meeting::factory()->forCoach($coach)->reserved()->create(['scheduled_at' => now()->addDays(2)]),
            'past' => Meeting::factory()->forCoach($coach)->completed()->create(['scheduled_at' => now()->subDay()]),
        ];
        Meeting::factory()->reserved()->create();

        // Act
        $result = app(IndexAsCoachAction::class)($coach, ['filter' => 'all']);

        // Assert
        $this->assertSame([$meetings['far']->id, $meetings['near']->id, $meetings['past']->id], $result['meetings']->pluck('id')->all());
        $this->assertSame('all', $result['filter']);
        $this->assertNull($result['studentFilter']);
        $this->assertNull($result['enrollmentFilter']);
        foreach ($result['meetings'] as $meeting) {
            $this->assertTrue($meeting->relationLoaded('student'));
            $this->assertTrue($meeting->enrollment->relationLoaded('certification'));
        }
    }

    public function test_filters_by_student_and_enrollment(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        $coach = User::factory()->coach()->create();
        $student = User::factory()->student()->create();
        $enrollment = Enrollment::factory()->for($student, 'user')->learning()->create();
        $own = Meeting::factory()->forCoach($coach)->forEnrollment($enrollment)->create();
        Meeting::factory()->forCoach($coach)->forStudent($student)->create();
        Meeting::factory()->forCoach($coach)->create();
        Meeting::factory()->forEnrollment($enrollment)->create();

        // Act
        $result = app(IndexAsCoachAction::class)($coach, ['student' => $student->id, 'enrollment' => $enrollment->id]);

        // Assert
        $this->assertSame([$own->id], $result['meetings']->pluck('id')->all());
        $this->assertSame($student->id, $result['studentFilter']);
        $this->assertSame($enrollment->id, $result['enrollmentFilter']);
    }
}
