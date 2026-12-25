<?php

namespace App\Contracts;

use App\Models\Order;

/** A gateway that can look up a hosted payment page and close it. */
interface SettlesCheckout
{
    /**
     * Close an unpaid page, or report what already happened to it.
     * Returns null when the gateway cannot give an answer.
     *
     * @return array{callback_no: string, confirm: \Closure, review?: \Closure}|null
     */
    public function settle(Order $order): ?array;
}
