<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Enums\MeetingStatus;
use App\Exceptions\Mentoring\MeetingStatusTransitionException;
use App\Models\Meeting;
use App\Models\MeetingMemo;
use App\UseCases\Meeting\UpsertMemoAction;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UpsertMemoActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_and_updates_a_reserved_meetings_memo(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        $meeting = Meeting::factory()->create(['status' => MeetingStatus::Reserved]);
        // Act
        $action = app(UpsertMemoAction::class);

        $action($meeting, '初回の記録');
        $memoId = MeetingMemo::query()->sole()->id;
        // Assert
        $this->assertDatabaseHas('meeting_memos', ['id' => $memoId, 'meeting_id' => $meeting->id, 'body' => '初回の記録']);

        // Act
        $action($meeting, '更新した記録');

        // Assert
        $this->assertDatabaseCount('meeting_memos', 1);
        $this->assertDatabaseHas('meeting_memos', ['id' => $memoId, 'meeting_id' => $meeting->id, 'body' => '更新した記録']);
    }

    public function test_creates_and_updates_a_completed_meetings_memo(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        $meeting = Meeting::factory()->create(['status' => MeetingStatus::Completed]);
        // Act
        $action = app(UpsertMemoAction::class);

        $action($meeting, '初回の記録');
        $memoId = MeetingMemo::query()->sole()->id;
        // Assert
        $this->assertDatabaseHas('meeting_memos', ['id' => $memoId, 'meeting_id' => $meeting->id, 'body' => '初回の記録']);

        // Act
        $action($meeting, '更新した記録');

        // Assert
        $this->assertDatabaseCount('meeting_memos', 1);
        $this->assertDatabaseHas('meeting_memos', ['id' => $memoId, 'meeting_id' => $meeting->id, 'body' => '更新した記録']);
    }

    public function test_rejects_a_canceled_meeting_without_changing_its_memo(): void
    {
        // Arrange
        $this->travelTo(Carbon::parse('2026-11-23 08:00:00'));
        $meeting = Meeting::factory()->canceled()->create();
        MeetingMemo::create(['meeting_id' => $meeting->id, 'body' => '元の記録']);

        $this->expectException(MeetingStatusTransitionException::class);
        // Act
        try {
            app(UpsertMemoAction::class)($meeting, '変更しようとした記録');
        } finally {
            // Assert
            $this->assertDatabaseCount('meeting_memos', 1);
            $this->assertDatabaseHas('meeting_memos', ['meeting_id' => $meeting->id, 'body' => '元の記録']);
        }
    }
}
