<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Models\Meeting;
use App\Models\User;
use App\Services\MeetingQuotaService;

/**
 * 受講生本人の面談一覧と残面談回数を取得する。
 */
final class IndexAction
{
    public function __construct(
        private readonly MeetingQuotaService $meetingQuota,
    ){}

    /**
     * @return array<string, mixed>
     */
    public function __invoke(User $student, array $filters): array
    {
        $filter = $filters['filter'] ?? 'upcoming';

        $query = Meeting::query()
            ->with(['enrollment.certification', 'coach'])
            ->forStudent($student)
            ->orderByDesc('scheduled_at');

        $meetings = match ($filter) {
            'past' => $query->past()->paginate(20),
            'all' => $query->paginate(20),
            default => $query->upcoming()->paginate(20),
        };

        $meetingsRemaining = $this->meetingQuota->remaining($student);
        
        return [
            'meetings' => $meetings,
            'filter' => $filter,
            'meetingsRemaining' => $meetingsRemaining
        ];
    }
}
