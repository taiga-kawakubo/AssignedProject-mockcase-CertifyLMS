<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\MeetingPack;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PaymentSeeder extends Seeder
{
    /**
     * 固定の受講生と受講中のデモ受講生に、公開中のパックごとの完了・保留・失敗の購入履歴を用意する。
     */
    public function run(): void
    {
        $fixedStudent = User::query()
            ->where('email', 'student@certify-lms.test')
            ->firstOrFail();

        // 残数ゼロの確認用アカウントには購入分を付与しない。
        $demoStudents = User::query()
            ->where('role', UserRole::Student)
            ->where('status', UserStatus::InProgress)
            ->whereNotIn('email', [
                'student@certify-lms.test',
                'student-noquota@certify-lms.test',
            ])
            ->orderBy('id')
            ->limit(8)
            ->get();

        $meetingPacks = MeetingPack::query()->published()->get();

        $students = $demoStudents->prepend($fixedStudent);

        foreach ($students as $student) {
            DB::transaction(function () use ($student, $meetingPacks): void {
                $paidAt = now();

                foreach ($meetingPacks as $meetingPack) {
                    foreach ([
                        PaymentStatus::Succeeded,
                        PaymentStatus::Pending,
                        PaymentStatus::Failed,
                    ] as $status) {
                        $payment = Payment::firstOrCreate(
                            [
                                'stripe_checkout_session_id' => "cs_seed_{$student->id}_{$meetingPack->id}_{$status->value}",
                            ],
                            [
                                'user_id' => $student->id,
                                'meeting_pack_id' => $meetingPack->id,
                                'status' => $status,
                                'amount' => $meetingPack->price,
                                'quantity' => $meetingPack->meeting_count,
                                'paid_at' => $status === PaymentStatus::Succeeded ? $paidAt : null,
                            ],
                        );

                        // 支払いが完了した購入だけを台帳に記録し、残面談回数に反映する。
                        if ($payment->status === PaymentStatus::Succeeded) {
                            $student->meetingQuotaTransactions()->firstOrCreate(
                                [
                                    'related_payment_id' => $payment->id,
                                    'type' => MeetingQuotaTransactionType::Purchased->value,
                                ],
                                [
                                    'amount' => $payment->quantity,
                                    'occurred_at' => $payment->paid_at,
                                ],
                            );
                        }
                    }
                }
            });
        }
    }
}
