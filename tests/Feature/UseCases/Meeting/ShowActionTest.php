<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Models\Meeting;
use App\Models\MeetingMemo;
use App\Models\User;
use App\UseCases\Meeting\ShowAction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShowActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_loads_the_meeting_details_and_related_data(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        $actor = User::factory()->student()->create();
        $meeting = Meeting::factory()->canceled()->create(['canceled_by_user_id' => $actor->id]);
        $memo = MeetingMemo::create(['meeting_id' => $meeting->id, 'body' => '面談の記録']);
        $meeting = $meeting->fresh();

        // Act
        $result = app(ShowAction::class)($meeting);

        // Assert
        $this->assertSame($meeting, $result);
        foreach (['enrollment', 'coach', 'student', 'canceledBy', 'meetingMemo'] as $relation) {
            $this->assertTrue($result->relationLoaded($relation), $relation);
        }
        $this->assertTrue($result->enrollment->relationLoaded('certification'));
        $this->assertSame($actor->id, $result->canceledBy->id);
        $this->assertSame($memo->id, $result->meetingMemo->id);
    }
}
