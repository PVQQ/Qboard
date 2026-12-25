<?php

namespace App\Services;

use App\Models\Order;
use App\Services\Plugin\HookManager;
use DomainException;
use Illuminate\Support\Facades\Log;

/**
 * Checks for gateways that report payments with a callback.
 *
 * Each method returns the "confirm" closure that OrderService::paid() runs while it holds the order's lock.
 */
final class GatewayPayment
{
    private const CONFIRMATION_TIME = 86400;

    /**
     * The money has arrived.
     *
     * @param array{amount: mixed, currency: mixed}|null $price what the buyer paid, or null if the gateway does not say
     */
    public static function received(
        string $channel,
        int $channelId,
        string $reference,
        string $currency,
        ?array $price,
    ): \Closure {
        return function (Order $order) use ($channel, $channelId, $reference, $currency, $price): bool {
            // The buyer may have opened this page before choosing another channel with another fee.
            $due = $order->total_amount
                + ((int) $order->payment_id === $channelId ? (int) $order->handling_amount : 0);
            if ($price !== null && (strcasecmp((string) $price['currency'], $currency) !== 0
                || round((float) $price['amount'] * 100) < $due)) {
                throw new DomainException("$channel currency or total mismatch");
            }
            if ($order->awaitingPaymentResult()) {
                throw new DomainException('Waiting for payment confirmation');
            }
            if ((int) $order->status === Order::STATUS_CANCELLED) {
                Log::warning('A payment arrived for a cancelled order', [
                    'order_id' => $order->id, 'channel' => $channel, 'reference' => $reference,
                ]);
                HookManager::call('payment.notify.unapplied', [
                    'channel' => $channel, 'order' => $order, 'reference' => $reference,
                    'amount' => sprintf('%s %.2f', $currency, $due / 100),
                ]);
            }

            return true;
        };
    }

    /** The money is on its way. Keep the order past its normal two hour limit so that it can still be credited. */
    public static function pending(): \Closure
    {
        return function (Order $order): bool {
            $attempt = $order->payment_attempt ?? [];
            // Leave the state of a Stripe checkout alone.
            if ((int) $order->status === Order::STATUS_PENDING && array_diff(array_keys($attempt), ['expires_at']) === []) {
                $order->payment_attempt = ['expires_at' => time() + self::CONFIRMATION_TIME];
                $order->saveOrFail();
            }

            return false;
        };
    }
}
