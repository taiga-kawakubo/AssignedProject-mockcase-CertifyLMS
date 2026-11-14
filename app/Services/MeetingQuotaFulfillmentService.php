<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\PaymentStatus;
use App\Models\MeetingQuotaTransaction;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use Stripe\Checkout\Session;

/**
 * 追加面談購入の決済結果を記録し、支払い済みの購入に面談回数を付与する。
 */
class MeetingQuotaFulfillmentService
{
    public function grantForPaidSession(Session $session): ?Payment
    {
        $paymentId = $session->metadata->payment_id ?? null;

        if ($session->mode !== 'payment'
            || $session->payment_status !== 'paid'
            || $session->currency !== 'jpy'
            || ! is_string($paymentId)
            || $paymentId === ''
            || ! is_string($session->id)
            || $session->id === '') {
            return null;
        }

        return DB::transaction(function () use ($paymentId, $session): ?Payment {
            $payment = Payment::query()->whereKey($paymentId)->lockForUpdate()->first();

            if ($payment === null
                || $payment->stripe_checkout_session_id !== $session->id
                || $payment->amount !== $session->amount_total
                || $payment->quantity < 1) {
                return null;
            }

            // 完了画面とWebhookが同じ購入を処理しても、付与は一度だけ行う。
            if ($payment->status === PaymentStatus::Succeeded) {
                return $payment;
            }

            if ($payment->status !== PaymentStatus::Pending) {
                return null;
            }

            $confirmedAt = now();

            $payment->update([
                'status' => PaymentStatus::Succeeded,
                'paid_at' => $confirmedAt,
            ]);

            MeetingQuotaTransaction::create([
                'user_id' => $payment->user_id,
                'type' => MeetingQuotaTransactionType::Purchased,
                'amount' => $payment->quantity,
                'related_payment_id' => $payment->id,
                'occurred_at' => $confirmedAt,
            ]);

            return $payment;
        });
    }

    public function markFailedForSession(Session $session): void
    {
        $paymentId = $session->metadata->payment_id ?? null;

        if ($session->mode !== 'payment'
            || $session->payment_status !== 'unpaid'
            || ! is_string($paymentId)
            || $paymentId === ''
            || ! is_string($session->id)
            || $session->id === '') {
            return;
        }

        // 保留の購入だけを更新し、処理済みの状態を上書きしない。
        Payment::query()
            ->whereKey($paymentId)
            ->where('stripe_checkout_session_id', $session->id)
            ->where('status', PaymentStatus::Pending->value)
            ->update(['status' => PaymentStatus::Failed->value]);
    }
}
