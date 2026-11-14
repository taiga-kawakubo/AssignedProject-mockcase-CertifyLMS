<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\MeetingQuotaFulfillmentService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Stripe\Checkout\Session;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;

/**
 * Stripeの決済通知を検証し、面談パックの購入状態に応じてServiceへ渡す。
 */
class MeetingQuotaStripeWebhookController extends Controller
{
    public function __invoke(
        Request $request,
        MeetingQuotaFulfillmentService $fulfillment,
    ): Response {
        try {
            // 署名検証にはStripeが送った加工前の本文を使う。
            $event = Webhook::constructEvent(
                $request->getContent(),
                $request->header('Stripe-Signature', ''),
                config('services.stripe.webhook_secret'),
            );
        } catch (\UnexpectedValueException|SignatureVerificationException $e) {
            return response('Invalid webhook', 400);
        }

        $session = $event->data->object;

        if (! $session instanceof Session) {
            return response()->noContent();
        }

        if (in_array($event->type, [
            'checkout.session.expired',
            'checkout.session.async_payment_failed',
        ], true)) {
            $fulfillment->markFailedForSession($session);

            return response()->noContent();
        }

        // Checkoutの手続きが完了しても、支払い済みになってから面談回数を付与する。
        if (in_array($event->type, [
            'checkout.session.completed',
            'checkout.session.async_payment_succeeded',
        ], true) && $session->payment_status === 'paid') {
            $fulfillment->grantForPaidSession($session);
        }

        return response()->noContent();
    }
}
