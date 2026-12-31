<?php

declare(strict_types=1);

namespace App\UseCases\Meeting;

use App\Models\Enrollment;
use Carbon\Carbon;
use App\Services\MeetingAvailabilityService;
use Illuminate\Support\Collection;


/**
 * 指定した受講登録と日付に対する面談の空き枠を取得する。
 */
final class FetchAvailabilityAction
{
    public function __construct(
        private readonly MeetingAvailabilityService $availabilityService,
    ){}


    /**
     * @return Collection<int, array>
     */
    public function __invoke(Enrollment $enrollment, Carbon $date): Collection
    {
        $slots = $this->availabilityService->slotsForCertification(
            $enrollment->loadMissing('certification')->certification,
            $date,
        );

        return $slots;
    }
}
