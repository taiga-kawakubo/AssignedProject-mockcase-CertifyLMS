<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingQuota;

use App\Enums\MeetingQuotaTransactionType;
use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MeetingQuotaStripeWebhookControllerTest extends TestCase
{
    use RefreshDatabase;

    private const WEBHOOK_SECRET = 'whsec_test_fixture';

    public function test_valid_signed_notification_grants_the_purchased_meeting_quota(): void
    {
        // Arrange
        config(['services.stripe.webhook_secret' => self::WEBHOOK_SECRET]);
        $payment = $this->createPendingPayment();
        $body = $this->paidEventBody($payment);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, self::WEBHOOK_SECRET);

        // Act
        $response = $this->call('POST', '/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ], $body);

        // Assert
        $response->assertNoContent();
        $this->assertSame(PaymentStatus::Succeeded, $payment->refresh()->status);
        $this->assertDatabaseHas('meeting_quota_transactions', [
            'user_id' => $payment->user_id,
            'related_payment_id' => $payment->id,
            'type' => MeetingQuotaTransactionType::Purchased->value,
            'amount' => 3,
        ]);
    }

    public function test_notification_with_an_invalid_signature_does_not_grant_quota(): void
    {
        // Arrange
        config(['services.stripe.webhook_secret' => self::WEBHOOK_SECRET]);
        $payment = $this->createPendingPayment();
        $body = $this->paidEventBody($payment);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$body, 'whsec_wrong_fixture');

        // Act
        $response = $this->call('POST', '/webhooks/stripe', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ], $body);

        // Assert
        $response->assertStatus(400);
        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        $this->assertNull($payment->paid_at);
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
    }

    private function createPendingPayment(): Payment
    {
        return Payment::create([
            'user_id' => User::factory()->student()->create()->id,
            'status' => PaymentStatus::Pending,
            'amount' => 3000,
            'quantity' => 3,
            'stripe_checkout_session_id' => 'cs_test_webhook',
        ]);
    }

    private function paidEventBody(Payment $payment): string
    {
        return json_encode([
            'id' => 'evt_test_meeting_pack',
            'object' => 'event',
            'type' => 'checkout.session.completed',
            'data' => [
                'object' => [
                    'id' => $payment->stripe_checkout_session_id,
                    'object' => 'checkout.session',
                    'mode' => 'payment',
                    'payment_status' => 'paid',
                    'currency' => 'jpy',
                    'amount_total' => $payment->amount,
                    'metadata' => ['payment_id' => $payment->id],
                ],
            ],
        ], JSON_THROW_ON_ERROR);
    }
}
