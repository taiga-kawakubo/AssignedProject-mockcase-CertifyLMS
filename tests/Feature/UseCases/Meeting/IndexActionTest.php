<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Models\Meeting;
use App\Models\User;
use App\UseCases\Meeting\IndexAction;
use App\UseCases\MeetingQuota\ConsumeQuotaAction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IndexActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_lists_only_own_upcoming_meetings(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        $student = User::factory()->student()->create(['max_meetings' => 3]);
        $meetings = [
            'near' => Meeting::factory()->forStudent($student)->reserved()->create(['scheduled_at' => now()->addDay()]),
            'far' => Meeting::factory()->forStudent($student)->reserved()->create(['scheduled_at' => now()->addDays(2)]),
            'past' => Meeting::factory()->forStudent($student)->completed()->create(['scheduled_at' => now()->subDay()]),
        ];
        Meeting::factory()->reserved()->create();
        app(ConsumeQuotaAction::class)($student, $meetings['near']->id);

        // Act
        $result = app(IndexAction::class)($student, []);

        // Assert
        $this->assertSame([$meetings['far']->id, $meetings['near']->id], $result['meetings']->pluck('id')->all());
        $this->assertSame('upcoming', $result['filter']);
        $this->assertSame(2, $result['meetingsRemaining']);
        foreach ($result['meetings'] as $meeting) {
            $this->assertTrue($meeting->relationLoaded('coach'));
            $this->assertTrue($meeting->enrollment->relationLoaded('certification'));
        }
    }

    public function test_lists_only_own_past_meetings(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        $student = User::factory()->student()->create(['max_meetings' => 3]);
        $meetings = [
            'near' => Meeting::factory()->forStudent($student)->reserved()->create(['scheduled_at' => now()->addDay()]),
            'far' => Meeting::factory()->forStudent($student)->reserved()->create(['scheduled_at' => now()->addDays(2)]),
            'past' => Meeting::factory()->forStudent($student)->completed()->create(['scheduled_at' => now()->subDay()]),
        ];
        Meeting::factory()->reserved()->create();
        app(ConsumeQuotaAction::class)($student, $meetings['near']->id);

        // Act
        $result = app(IndexAction::class)($student, ['filter' => 'past']);

        // Assert
        $this->assertSame([$meetings['past']->id], $result['meetings']->pluck('id')->all());
        $this->assertSame('past', $result['filter']);
        $this->assertSame(2, $result['meetingsRemaining']);
        foreach ($result['meetings'] as $meeting) {
            $this->assertTrue($meeting->relationLoaded('coach'));
            $this->assertTrue($meeting->enrollment->relationLoaded('certification'));
        }
    }

    public function test_lists_only_own_all_meetings(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        $student = User::factory()->student()->create(['max_meetings' => 3]);
        $meetings = [
            'near' => Meeting::factory()->forStudent($student)->reserved()->create(['scheduled_at' => now()->addDay()]),
            'far' => Meeting::factory()->forStudent($student)->reserved()->create(['scheduled_at' => now()->addDays(2)]),
            'past' => Meeting::factory()->forStudent($student)->completed()->create(['scheduled_at' => now()->subDay()]),
        ];
        Meeting::factory()->reserved()->create();
        app(ConsumeQuotaAction::class)($student, $meetings['near']->id);

        // Act
        $result = app(IndexAction::class)($student, ['filter' => 'all']);

        // Assert
        $this->assertSame([$meetings['far']->id, $meetings['near']->id, $meetings['past']->id], $result['meetings']->pluck('id')->all());
        $this->assertSame('all', $result['filter']);
        $this->assertSame(2, $result['meetingsRemaining']);
        foreach ($result['meetings'] as $meeting) {
            $this->assertTrue($meeting->relationLoaded('coach'));
            $this->assertTrue($meeting->enrollment->relationLoaded('certification'));
        }
    }

    public function test_paginates_twenty_meetings(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        $student = User::factory()->student()->create();
        Meeting::factory()->forStudent($student)->reserved()->count(21)->create();

        // Act
        $result = app(IndexAction::class)($student, []);

        // Assert
        $this->assertCount(20, $result['meetings']);
        $this->assertSame(21, $result['meetings']->total());
    }
}
