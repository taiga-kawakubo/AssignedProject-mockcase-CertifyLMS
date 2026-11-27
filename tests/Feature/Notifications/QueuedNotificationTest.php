<?php

namespace Tests\Feature\Notifications;

use App\Models\User;
use App\Models\ChatMessage;
use App\Notifications\Auth\ChatMessageReceivedNotification;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithFaker;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class QueuedNotificationTest extends TestCase
{

    use RefreshDatabase;

    public function test_notification_is_queued(): void
    {
        // Arrange
        Queue::fake();

        $user = User::factory()->create();
        $chatMessage = ChatMessage::factory()->create();

        // Act
        $user->notify(new ChatMessageReceivedNotification($chatMessage));

        // Assert
        Queue::assertPushed(SendQueuedNotifications::class, 2);

        Queue::assertPushed(SendQueuedNotifications::class,
            function (SendQueuedNotifications $job): bool {
                return $job->notification instanceof ChatMessageReceivedNotification;
            }
        );

        Queue::assertPushed(SendQueuedNotifications::class,
            function (SendQueuedNotifications $job) use ($user): bool {
                return $job->notifiables->first()->id === $user->id;
            }
        );

        Queue::assertPushed(SendQueuedNotifications::class,
            function (SendQueuedNotifications $job): bool {
                return $job->channels === ['database'];
            }
        );

        Queue::assertPushed(SendQueuedNotifications::class,
            function (SendQueuedNotifications $job): bool {
                return $job->channels === ['mail'];
            }
        );
    }
}
