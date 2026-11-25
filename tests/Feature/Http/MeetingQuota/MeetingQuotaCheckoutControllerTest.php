<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingQuota;

use App\Enums\PaymentStatus;
use App\Models\MeetingPack;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Tests\TestCase;

#[Group('external-api')]
class MeetingQuotaCheckoutControllerTest extends TestCase
{
    use RefreshDatabase;

    private ClientInterface $originalClient;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalClient = ApiRequestor::httpClient();

        $blockedClient = $this->createMock(ClientInterface::class);

        $blockedClient->expects($this->never())
            ->method('request');

        ApiRequestor::setHttpClient($blockedClient);
    }

    protected function tearDown(): void
    {
        ApiRequestor::setHttpClient($this->originalClient);

        parent::tearDown();
    }

    public function test_student_is_redirected_to_stripe_with_a_pending_purchase(): void
    {
        // Arrange
        $student = User::factory()->student()->create();
        $pack = MeetingPack::factory()->published()->create([
            'price' => 3000,
            'meeting_count' => 3,
        ]);
        $checkoutUrl = 'https://checkout.stripe.com/c/pay/cs_test_meeting_pack';
        config(['services.stripe.stripe_secret_key' => 'sk_test_fixture']);

        $capturedParams = null;
        $httpClient = $this->createMock(ClientInterface::class);
        $httpClient->expects($this->once())
            ->method('request')
            ->with(
                'post',
                'https://api.stripe.com/v1/checkout/sessions',
                $this->anything(),
                $this->callback(function (array $params) use (&$capturedParams): bool {
                    $capturedParams = $params;

                    return true;
                }),
            )
            ->willReturn([
                json_encode([
                    'object' => 'checkout.session',
                    'id' => 'cs_test_meeting_pack',
                    'url' => $checkoutUrl,
                ], JSON_THROW_ON_ERROR),
                200,
                [],
            ]);

        $originalClient = ApiRequestor::httpClient();
        ApiRequestor::setHttpClient($httpClient);

        // Act
        try {
            $response = $this->actingAs($student)->post(route('meeting-quota.checkout.create'), [
                'meeting_pack_id' => $pack->id,
            ]);
        } finally {
            ApiRequestor::setHttpClient($originalClient);
        }

        // Assert
        $response->assertRedirect($checkoutUrl);

        $this->assertIsArray($capturedParams);
        $payment = Payment::query()->sole();
        $this->assertSame($payment->id, $capturedParams['metadata']['payment_id']);
        $this->assertSame('payment', $capturedParams['mode']);
        $this->assertSame(1, $capturedParams['line_items'][0]['quantity']);
        $this->assertSame($payment->amount, $capturedParams['line_items'][0]['price_data']['unit_amount']);
        $this->assertSame('jpy', $capturedParams['line_items'][0]['price_data']['currency']);

        $this->assertDatabaseHas('payments', [
            'user_id' => $student->id,
            'meeting_pack_id' => $pack->id,
            'status' => PaymentStatus::Pending->value,
            'amount' => 3000,
            'quantity' => 3,
            'stripe_checkout_session_id' => 'cs_test_meeting_pack',
            'paid_at' => null,
        ]);
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
    }

    public function test_student_cannot_purchase_an_unpublished_pack(): void
    {
        // Arrange
        $student = User::factory()->student()->create();
        $pack = MeetingPack::factory()->draft()->create();

        // Act
        $response = $this->actingAs($student)->post(route('meeting-quota.checkout.create'), [
            'meeting_pack_id' => $pack->id,
        ]);

        // Assert
        $response->assertNotFound();
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_student_cannot_open_another_students_purchase_completion_page(): void
    {
        // Arrange
        $student = User::factory()->student()->create();
        $buyer = User::factory()->student()->create();
        $payment = Payment::create([
            'user_id' => $buyer->id,
            'status' => PaymentStatus::Pending,
            'amount' => 3000,
            'quantity' => 3,
            'stripe_checkout_session_id' => 'cs_test_other_buyer',
        ]);

        // Act
        $response = $this->actingAs($student)->get(route('meeting-quota.success', [
            'session_id' => $payment->stripe_checkout_session_id,
        ]));

        // Assert
        $response->assertNotFound();
        $this->assertSame(PaymentStatus::Pending, $payment->refresh()->status);
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
    }
}
