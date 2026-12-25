<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Order;
use App\Services\Plugin\HookManager;
use Illuminate\Support\Facades\Log;

final class CheckoutSettlement
{
    public const CLEAR = 'clear';     // The earlier page can no longer take money.
    public const PAID = 'paid';       // The payment had arrived and the order is now paid.
    public const WAITING = 'waiting'; // A delayed payment is in progress, or its result could not be saved yet.
    public const UNKNOWN = 'unknown'; // The gateway gave no usable answer.

    /**
     * Call before an order is cancelled, moved to another channel or paid by hand.
     * This makes HTTP requests, so never call it inside a transaction.
     */
    public static function run(Order $order): string
    {
        $order = Order::find($order->id);
        $attempt = $order?->payment_attempt;
        if (!$order || (int) $order->status !== Order::STATUS_PENDING || !isset($attempt['session'])
            || !in_array($attempt['state'] ?? null, ['open', 'processing'], true)) {
            return self::CLEAR;
        }

        try {
            $result = (new PaymentService($order->payment?->payment, $order->payment_id))->settle($order);
        } catch (ApiException) {
            // The channel was deleted, or its plugin or key is gone.
            $result = null;
        }
        // The order can refuse what the gateway says, for example when the totals differ.
        $service = new OrderService($order);
        $answered = $result
            && self::apply($service, $result['callback_no'], $result['confirm'], $result['review'] ?? null);
        $unsaved = $result && !$answered && !$service->paymentRejected();
        $order->refresh();

        return match (true) {
            (int) $order->status === Order::STATUS_CANCELLED => self::CLEAR,
            (int) $order->status !== Order::STATUS_PENDING => self::PAID,
            $unsaved => self::WAITING,
            $order->awaitingPaymentResult() => $answered ? self::WAITING : self::UNKNOWN,
            $order->checkoutOpen() => self::UNKNOWN,
            $answered => self::CLEAR,
            default => self::abandon($order),
        };
    }

    private static function abandon(Order $order): string
    {
        Log::warning('Payment page expired without a usable answer from the gateway', [
            'order_id' => $order->id, 'session' => $order->payment_attempt['session'],
        ]);
        return self::CLEAR;
    }

    /** Shared by payment notices and lookups. */
    public static function apply(
        OrderService $service,
        string $callbackNo,
        ?\Closure $confirm = null,
        ?\Closure $review = null,
    ): bool {
        $accepted = $service->paid($callbackNo, $confirm);
        if ($service->paymentApplied()) {
            HookManager::call('payment.notify.success', $service->order);
        }
        // The gateway repeats a notice after a database error, so only a final refusal needs a person.
        if ($review && ($accepted || $service->paymentRejected())) {
            $review();
        }
        return $accepted;
    }
}
