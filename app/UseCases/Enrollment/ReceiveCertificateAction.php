<?php

declare(strict_types=1);

namespace App\UseCases\Enrollment;

use App\Enums\EnrollmentStatus;
use App\Exceptions\Enrollment\CompletionNotEligibleException;
use App\Exceptions\Enrollment\EnrollmentNotLearningException;
use App\Models\Certificate;
use App\Models\Enrollment;
use App\Services\CertificatePdfService;
use App\Services\CompletionEligibilityService;
use App\Services\EnrollmentStatusChangeService;
use App\UseCases\Certificate\IssueAction as IssueCertificateAction;
use Illuminate\Support\Facades\DB;

/**
 * 受講生本人による「修了証を受け取る」自己発火 Action。
 *
 * Controller の `$this->authorize('receiveCertificate', $enrollment)` で本人 + status==Learning を判定済の前提。
 * 本 Action はデータ整合性(`CompletionEligibilityService` の合格判定)のみ実施し、認可は Policy 側に委譲する。
 *
 * トランザクション開始前:
 * - 受講状態がLearningであることを確認する。
 * - CompletionEligibilityServiceで修了条件を満たすことを確認する。
 *
 * トランザクション内:
 * 1. Enrollmentを合格状態に更新し、合格日時を保存する。
 * 2. EnrollmentStatusLogに状態遷移を記録する。
 * 3. IssueCertificateActionで修了証レコードを発行する。
 * 4. CertificatePdfServiceでPDFを生成・保存する。
 *
 * PDF保存に失敗した場合はDB更新をロールバックする。
 * ただし、保存済みファイル自体はDBのロールバック対象外。
 *
 * 修了通知は送らない: 本人の操作直後のリダイレクト先画面で修了証 PDF DL リンクを提示するため、別途通知は冗長。
 */
final class ReceiveCertificateAction
{
    public function __construct(
        private readonly CompletionEligibilityService $eligibility,
        private readonly EnrollmentStatusChangeService $statusChanger,
        private readonly CertificatePdfService $certificatePdf,
        private readonly IssueCertificateAction $issueCertificate,
    ) {}

    /**
     * @throws CompletionNotEligibleException 公開模試すべてに合格していない
     * @throws EnrollmentNotLearningException Policy の事前判定漏れに対する整合性ガード
     */
    public function __invoke(Enrollment $enrollment): Certificate
    {
        if ($enrollment->status !== EnrollmentStatus::Learning) {
            throw new EnrollmentNotLearningException;
        }

        if (! $this->eligibility->isEligible($enrollment)) {
            throw new CompletionNotEligibleException;
        }

        return DB::transaction(function () use ($enrollment) {
            $enrollment->update([
                'status' => EnrollmentStatus::Passed->value,
                'passed_at' => now(),
            ]);

            $this->statusChanger->recordStatusChange(
                $enrollment,
                fromStatus: EnrollmentStatus::Learning,
                toStatus: EnrollmentStatus::Passed,
                changedBy: $enrollment->user,
                reason: '受講生による修了証受領',
            );

            $certificate = ($this->issueCertificate)($enrollment->refresh());

            $this->certificatePdf->generateAndStore($certificate);

            return $certificate;
        });
    }
}
