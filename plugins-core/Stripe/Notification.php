<?php

namespace Plugin\Stripe;

use App\Models\Order;
use DomainException;
use Illuminate\Support\Facades\Log;
use Stripe\Checkout\Session;
use Stripe\StripeObject;

final readonly class Notification
{
    public function __construct(
        private string $event,
        private Session $session,
        private StripeObject $metadata,
        private int $paymentId,
        private string $currency,
    ) {
    }

    // Called inside the same transaction that marks the order paid.
    public function confirm(Order $order): bool
    {
        $session = $this->session;
        $meta = $this->metadata;
        $attempt = $order->payment_attempt;
        $currency = $attempt['currency'] ?? $this->currency;
        $expected = Amount::forStripe($order->total_amount + $order->handling_amount, $currency);
        if ((int) $order->payment_id !== $this->paymentId
            || $order->trade_no !== $meta->trade_no
            || (string) $order->user_id !== ($meta->user_id ?? null)
            || $session->currency !== $currency || $session->amount_total !== $expected) {
            throw new DomainException('Stripe order, channel, currency or total mismatch');
        }

        if (isset($attempt['id'])) {
            if ($attempt['id'] !== ($meta->attempt ?? null)
                || $attempt['live'] !== $session->livemode || $attempt['amount'] !== $expected
                || (string) $this->paymentId !== ($meta->payment_id ?? null)) {
                throw new DomainException('Stripe checkout attempt mismatch');
            }
        } elseif (isset($meta->attempt) || isset($meta->payment_id)) {
            throw new DomainException('Unknown Stripe checkout attempt');
        }
        if (isset($attempt['session']) && $attempt['session'] !== $session->id) {
            throw new DomainException('Stripe session mismatch');
        }
        if ((int) $order->status !== Order::STATUS_PENDING) {
            if ($session->payment_status === 'paid' && $order->callback_no !== $session->id) {
                Log::warning('Stripe payment needs reconciliation', ['order_id' => $order->id]);
            }
            return false;
        }

        if (($attempt['state'] ?? null) === 'failed') {
            if ($session->payment_status === 'paid') {
                throw new DomainException('Payment received after Stripe failure');
            }
            return false;
        }
        $attempt['session'] = $session->id;
        if ($this->event === 'checkout.session.async_payment_failed') {
            if ($session->payment_status !== 'unpaid') {
                throw new DomainException('Unexpected Stripe failure status');
            }
            $attempt['state'] = 'failed';
            unset($attempt['expires_at']);
        } elseif ($session->payment_status === 'paid') {
            $attempt['state'] = 'paid';
        } elseif ($this->event === 'checkout.session.completed' && $session->payment_status === 'unpaid') {
            $attempt['state'] = 'processing';
        } else {
            throw new DomainException('Unexpected Stripe payment status');
        }

        $order->payment_attempt = $attempt;
        if ($attempt['state'] === 'paid') {
            return true;
        }
        if ($order->isDirty('payment_attempt')) {
            $order->saveOrFail();
            if ($attempt['state'] === 'failed') {
                Log::notice('Stripe delayed payment failed', ['order_id' => $order->id]);
            }
        }
        return false;
    }
}
