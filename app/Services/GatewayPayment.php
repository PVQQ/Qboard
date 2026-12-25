<?php

namespace App\Services;

use App\Models\Order;
use App\Services\Plugin\HookManager;
use DomainException;
use Illuminate\Support\Facades\Cache;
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
     * The money has arrived. The owner is told if it cannot open the order.
     *
     * @param string $reference identifies this payment, also when the gateway repeats its message
     * @param array{amount: mixed, currency: mixed}|null $price what the buyer paid, or null if the plugin checked it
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
            $amount = $price ? self::amount($price) : sprintf('%s %.2f（订单金额）', $currency, $due / 100);

            if ((int) $order->status !== Order::STATUS_PENDING) {
                // Cancelled, or paid before with another payment.
                if ($order->callback_no !== $reference) {
                    self::report($order, $channel, $reference, $amount);
                }
                return true;
            }
            $refusal = match (true) {
                $price && (strcasecmp((string) $price['currency'], $currency) !== 0
                    || round((float) $price['amount'] * 100) < $due) => 'currency or total mismatch',
                $order->awaitingPaymentResult() => 'another payment is still being confirmed',
                default => null,
            };
            if ($refusal) {
                self::report($order, $channel, $reference, $amount);
                throw new DomainException("$channel: $refusal");
            }

            return true;
        };
    }

    /** The money is on its way. Keep the order past its normal two hour limit so that it can still be credited. */
    public static function pending(): \Closure
    {
        return function (Order $order): bool {
            // Leave the state of a Stripe checkout alone.
            if ((int) $order->status === Order::STATUS_PENDING && !isset($order->payment_attempt['state'])) {
                $order->payment_attempt = ['expires_at' => time() + self::CONFIRMATION_TIME];
                $order->saveOrFail();
            }

            return false;
        };
    }

    /** Money has arrived, but too late or too little of it. The owner has to decide. */
    public static function unusable(string $channel, string $reference, array $price, string $reason): \Closure
    {
        return function (Order $order) use ($channel, $reference, $price, $reason): bool {
            if ($order->callback_no !== $reference) {
                self::report($order, $channel, $reference, self::amount($price) . "（账单金额，{$reason}）");
            }

            return false;
        };
    }

    private static function amount(array $price): string
    {
        return sprintf('%s %.2f', $price['currency'] ?? '', $price['amount'] ?? 0);
    }

    private static function report(Order $order, string $channel, string $reference, string $amount): void
    {
        Log::warning('A payment was not applied to its order', [
            'order_id' => $order->id, 'channel' => $channel, 'reference' => $reference, 'amount' => $amount,
        ]);
        if ($order->callback_no === 'manual_operation') {
            return; // An administrator opened this order by hand, most likely because of this payment.
        }
        // The order is locked here, and a slow notice must not hold it. So notify after the response.
        app()->terminating(function () use ($order, $channel, $reference, $amount): void {
            // Gateways repeat their messages. Report each payment once.
            $key = "payment_unapplied:$channel:$reference";
            if (!Cache::add($key, 1, now()->addWeek())) {
                return;
            }
            try {
                HookManager::call('payment.notify.unapplied', [
                    'order' => $order, 'channel' => $channel, 'reference' => $reference, 'amount' => $amount,
                ]);
            } catch (\Throwable $e) {
                Cache::forget($key);
                Log::error($e);
            }
        });
    }
}
