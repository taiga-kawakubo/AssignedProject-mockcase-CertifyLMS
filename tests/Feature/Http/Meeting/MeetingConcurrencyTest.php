<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Meeting;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\MeetingStatus;
use App\Models\Certification;
use App\Models\CoachAvailability;
use App\Models\Enrollment;
use App\Models\Meeting;
use App\Models\MeetingQuotaTransaction;
use App\Models\User;
use App\Services\MeetingQuotaService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;
use Throwable;

class MeetingConcurrencyTest extends TestCase
{
    // 子プロセスから準備データを参照するため、親の未コミット取引に閉じ込めない。
    use DatabaseMigrations;

    public function test_concurrent_bookings_create_one_meeting_and_consume_only_the_winners_quota(): void
    {
        if (! function_exists('pcntl_fork') || DB::connection()->getDriverName() !== 'mysql') {
            $this->markTestSkipped('並行予約の検証にはpcntlとMySQLが必要です。');
        }

        // Arrange: 同じ資格を学ぶ2人と、担当コーチ1人を用意する。
        $students = User::factory()->student()->inProgress()->count(2)->create(['max_meetings' => 3]);
        $admin = User::factory()->admin()->create();
        $coach = User::factory()->coach()->inProgress()->create(['meeting_url' => 'https://meet.example.com/coach-room']);
        $certification = Certification::factory()->published()->create();
        $certification->coaches()->attach($coach->id, [
            'id' => (string) Str::ulid(),
            'assigned_by_user_id' => $admin->id,
            'assigned_at' => now(),
            'unassigned_at' => null,
        ]);
        CoachAvailability::factory()->forCoach($coach)->onDay(1)->timeRange('09:00:00', '18:00:00')->create();
        $enrollments = $students->map(fn (User $student) => Enrollment::factory()
            ->for($student, 'user')->for($certification)->learning()->create());
        $scheduledAt = now()->startOfDay()->next(Carbon::MONDAY)->setTime(10, 0);
        $directory = sys_get_temp_dir().'/meeting-concurrency-'.Str::uuid();
        mkdir($directory, 0700);
        $children = [];

        // PDO接続を親子で共有せず、各プロセスで独立して接続する。
        DB::disconnect();
        try {
            foreach ($students as $index => $student) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    throw new RuntimeException('子プロセスを開始できませんでした。');
                }
                if ($pid === 0) {
                    try {
                        DB::purge();
                        Notification::fake();
                        $synchronized = false;
                        DB::connection()->beforeExecuting(function (string $sql) use ($directory, $index, &$synchronized): void {
                            if ($synchronized || ! str_contains($sql, '`users`') || ! str_contains($sql, 'for update')) {
                                return;
                            }
                            $synchronized = true;
                            // 両方が空きコーチを選定するまで、ロック取得直前で待つ。
                            touch($directory.'/ready-'.$index);
                            $deadline = microtime(true) + 10;
                            while (! is_file($directory.'/ready-0') || ! is_file($directory.'/ready-1')) {
                                if (microtime(true) >= $deadline) {
                                    throw new RuntimeException('予約処理の同期がタイムアウトしました。');
                                }
                                usleep(10000);
                            }
                        });
                        // JSONを要求し、競合時のHTTP 409を検証できるようにする。
                        $response = $this->actingAs($student)->postJson(route('meetings.store', $enrollments[$index]), [
                            'scheduled_at' => $scheduledAt->format('Y-m-d\TH:i:s'),
                            'topic' => '並行予約の確認',
                        ]);
                        file_put_contents($directory.'/result-'.$index, json_encode([
                            'status' => $response->getStatusCode(),
                            'body' => $response->getContent(),
                        ], JSON_THROW_ON_ERROR));
                        DB::disconnect();
                        exit(0);
                    } catch (Throwable $exception) {
                        file_put_contents($directory.'/result-'.$index, json_encode(['error' => (string) $exception]));
                        exit(1);
                    }
                }
                $children[] = $pid;
            }

            foreach ($children as $pid) {
                pcntl_waitpid($pid, $status);
            }
            $children = [];
            $results = [];
            foreach ([0, 1] as $index) {
                $this->assertFileExists($directory.'/result-'.$index);
                $result = json_decode(file_get_contents($directory.'/result-'.$index), true, 512, JSON_THROW_ON_ERROR);
                $this->assertArrayNotHasKey('error', $result, $result['error'] ?? '');
                $results[] = $result;
            }

            // Assert: 面談予約成功者を固定せず、成功1件・競合1件と、実際の予約・消費を確認する。
            $statuses = array_column($results, 'status');
            sort($statuses);
            $this->assertSame([302, 409], $statuses, json_encode($results, JSON_UNESCAPED_UNICODE));
            $meeting = Meeting::query()->where('coach_id', $coach->id)
                ->where('scheduled_at', $scheduledAt)->where('status', MeetingStatus::Reserved)->sole();
            $consumptions = MeetingQuotaTransaction::query()->where('type', MeetingQuotaTransactionType::Consumed)->get();
            $this->assertCount(1, $consumptions);
            $this->assertSame($meeting->student_id, $consumptions->sole()->user_id);
            $this->assertSame(-1, (int) $consumptions->sole()->amount);
            // 面談の残数の変化で成功した人と拒否された人が１人ずつ存在することを確認
            foreach ($students as $student) {
                $expected = $student->id === $meeting->student_id ? 2 : 3;
                $this->assertSame($expected, app(MeetingQuotaService::class)->remaining($student));
            }
        } finally {
            foreach ($children as $pid) {
                pcntl_waitpid($pid, $status);
            }
            foreach (glob($directory.'/*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }
}
