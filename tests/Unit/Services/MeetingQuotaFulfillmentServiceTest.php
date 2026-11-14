<?php

declare(strict_types=1);

namespace Tests\Unit\Services;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\PaymentStatus;
use App\Models\MeetingPack;
use App\Models\MeetingQuotaTransaction;
use App\Models\Payment;
use App\Models\User;
use App\Services\MeetingQuotaFulfillmentService;
use App\Services\MeetingQuotaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Stripe\Checkout\Session;
use Tests\TestCase;

class MeetingQuotaFulfillmentServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_paid_session_completes_payment_and_grants_meeting_quota(): void
    {
        // Arrange
        $payment = $this->createPendingPayment();
        $user = $payment->user;
        $session = $this->makeSession($payment);

        // Act
        (new MeetingQuotaFulfillmentService)->grantForPaidSession($session);

        // Assert
        $payment->refresh();

        $this->assertSame(PaymentStatus::Succeeded, $payment->status);
        $this->assertNotNull($payment->paid_at);

        $this->assertDatabaseHas('meeting_quota_transactions', [
            'user_id' => $user->id,
            'related_payment_id' => $payment->id,
            'type' => MeetingQuotaTransactionType::Purchased->value,
            'amount' => 3,
        ]);
    }

    public function test_processing_the_same_session_twice_grants_quota_once(): void
    {
        // Arrange
        $payment = $this->createPendingPayment();
        $user = $payment->user;
        $session = $this->makeSession($payment);

        // Act
        $service = new MeetingQuotaFulfillmentService;

        $service->grantForPaidSession($session);
        $service->grantForPaidSession($session);

        // Assert
        $payment->refresh();

        $this->assertSame(PaymentStatus::Succeeded, $payment->status);
        $this->assertNotNull($payment->paid_at);

        $quotaService = new MeetingQuotaService;
        $this->assertSame(4, $quotaService->remaining($user));

        $this->assertDatabaseHas('meeting_quota_transactions', [
            'user_id' => $user->id,
            'related_payment_id' => $payment->id,
            'type' => MeetingQuotaTransactionType::Purchased->value,
            'amount' => 3,
        ]);

        $purchaseCount = MeetingQuotaTransaction::query()
            ->where('related_payment_id', $payment->id)
            ->where('type', MeetingQuotaTransactionType::Purchased->value)
            ->count();

        $this->assertSame(1, $purchaseCount);
    }

    /**
     * @dataProvider rejectedSessions
     */
    public function test_invalid_session_leaves_payment_pending_without_granting_quota(array $overrides): void
    {
        // Arrange
        $payment = $this->createPendingPayment();
        $session = $this->makeSession($payment, $overrides);

        // Act
        $result = (new MeetingQuotaFulfillmentService)->grantForPaidSession($session);

        // Assert
        $payment->refresh();
        $this->assertNull($result);
        $this->assertSame(PaymentStatus::Pending, $payment->status);
        $this->assertNull($payment->paid_at);
        $this->assertDatabaseMissing('meeting_quota_transactions', [
            'related_payment_id' => $payment->id,
        ]);
    }

    public static function rejectedSessions(): array
    {
        return [
            'unpaid' => [['payment_status' => 'unpaid']],
            'session ID mismatch' => [['id' => 'cs_test_other']],
            'amount mismatch' => [['amount_total' => 3100]],
        ];
    }

    public function test_failed_session_marks_pending_payment_failed_without_granting_quota(): void
    {
        // Arrange
        $payment = $this->createPendingPayment();
        $session = $this->makeSession($payment, ['payment_status' => 'unpaid']);

        // Act
        (new MeetingQuotaFulfillmentService)->markFailedForSession($session);

        // Assert
        $payment->refresh();
        $this->assertSame(PaymentStatus::Failed, $payment->status);
        $this->assertNull($payment->paid_at);
        $this->assertDatabaseMissing('meeting_quota_transactions', [
            'related_payment_id' => $payment->id,
        ]);
    }

    public function test_failed_session_does_not_overwrite_a_succeeded_payment(): void
    {
        // Arrange
        $payment = $this->createPendingPayment();
        $service = new MeetingQuotaFulfillmentService;
        $service->grantForPaidSession($this->makeSession($payment));
        $paidAt = $payment->refresh()->getRawOriginal('paid_at');
        $session = $this->makeSession($payment, ['payment_status' => 'unpaid']);

        // Act
        $service->markFailedForSession($session);

        // Assert
        $payment->refresh();
        $this->assertSame(PaymentStatus::Succeeded, $payment->status);
        $this->assertNotNull($paidAt);
        $this->assertSame($paidAt, $payment->getRawOriginal('paid_at'));
        $this->assertDatabaseCount('meeting_quota_transactions', 1);
    }

    private function createPendingPayment(): Payment
    {
        $user = User::factory()->student()->create(['max_meetings' => 1]);
        $meetingPack = MeetingPack::factory()->create([
            'meeting_count' => 3,
            'price' => 3000,
        ]);

        return Payment::create([
            'user_id' => $user->id,
            'meeting_pack_id' => $meetingPack->id,
            'status' => PaymentStatus::Pending,
            'amount' => $meetingPack->price,
            'quantity' => $meetingPack->meeting_count,
            'stripe_checkout_session_id' => 'cs_test_meeting_pack',
        ]);
    }

    private function makeSession(Payment $payment, array $overrides = []): Session
    {
        return Session::constructFrom(array_replace([
            'id' => $payment->stripe_checkout_session_id,
            'mode' => 'payment',
            'payment_status' => 'paid',
            'currency' => 'jpy',
            'amount_total' => $payment->amount,
            'metadata' => ['payment_id' => $payment->id],
        ], $overrides));
    }
}
