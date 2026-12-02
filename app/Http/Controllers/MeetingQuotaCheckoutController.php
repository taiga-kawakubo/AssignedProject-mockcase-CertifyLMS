<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\MeetingPackStatus;
use App\Enums\PaymentStatus;
use App\Http\Requests\MeetingQuota\StoreRequest;
use App\Models\MeetingPack;
use App\Models\Payment;
use App\Services\MeetingQuotaFulfillmentService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Stripe\StripeClient;

/**
 * 受講生向けの面談パック選択、Stripe決済の開始、購入完了画面を担当する。
 */
class MeetingQuotaCheckoutController extends Controller
{
    public function index(): View
    {
        $plans = MeetingPack::query()
            ->where('status', MeetingPackStatus::Published)
            ->ordered()
            ->get();

        return view('meeting-quota/checkout-select', ['plans' => $plans]);
    }

    public function store(StoreRequest $request): RedirectResponse
    {
        $user = $request->user();
        $meetingPackId = $request->validated('meeting_pack_id');

        $meetingPack = MeetingPack::query()
            ->where('status', MeetingPackStatus::Published)
            ->where('id', $meetingPackId)
            ->firstOrFail();

        // パックが変更されても購入時点の価格と面談回数を参照できるように保存する。
        $payment = Payment::create([
            'user_id' => $user->id,
            'meeting_pack_id' => $meetingPackId,
            'status' => PaymentStatus::Pending,
            'amount' => $meetingPack->price,
            'quantity' => $meetingPack->meeting_count,
        ]);

        $stripe = new StripeClient(config('services.stripe.stripe_secret_key'));

        $lineItems = [
            [
                'price_data' => [
                    'currency' => 'jpy',
                    'unit_amount' => $payment->amount,
                    'product_data' => [
                        'name' => $meetingPack->name,
                    ],
                ],
                // Stripeの個数はパック1点。付与する面談回数は購入記録に保存済み。
                'quantity' => 1,
            ],
        ];

        $successUrl = route('meeting-quota.success').'?session_id={CHECKOUT_SESSION_ID}';
        $cancelUrl = route('meeting-quota.checkout.select');

        $session = $stripe->checkout->sessions->create([
            'mode' => 'payment',
            'line_items' => $lineItems,
            'metadata' => [
                'payment_id' => $payment->id,
            ],
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'managed_payments' => [
                'enabled' => false,
            ],
        ]);

        $payment->update([
            'stripe_checkout_session_id' => $session->id,
        ]);

        return redirect()->away($session->url);
    }

    public function success(Request $request, MeetingQuotaFulfillmentService $fulfillment): View|RedirectResponse
    {
        $sessionId = $request->query('session_id');
        abort_unless(is_string($sessionId) && $sessionId !== '', 404);

        $payment = Payment::query()
            ->where('user_id', $request->user()->id)
            ->where('stripe_checkout_session_id', $sessionId)
            ->firstOrFail();

        // Webhookより先に戻った場合も、Stripeへの照会で支払いを確認してから確定する。
        if ($payment->status !== PaymentStatus::Succeeded) {
            $stripe = new StripeClient(config('services.stripe.stripe_secret_key'));
            $session = $stripe->checkout->sessions->retrieve($sessionId);
            $payment = $fulfillment->grantForPaidSession($session);

            if ($payment === null) {
                return redirect()
                    ->route('meeting-quota.checkout.select')
                    ->with('error', 'お支払いの完了を確認できませんでした。');
            }
        }

        return view('meeting-quota.success', ['payment' => $payment->load('meetingPack')]);
    }
}
