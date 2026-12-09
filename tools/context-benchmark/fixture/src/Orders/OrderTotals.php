<?php

declare(strict_types=1);

namespace Shop\Orders;

final class OrderTotals
{
    public function subtotalCents(Order $order): int
    {
        $sum = 0;
        foreach ($order->lines() as $line) {
            $sum += $line->totalCents();
        }

        return $sum;
    }

    public function totalCents(Order $order): int
    {
        return $this->subtotalCents($order) + $order->shippingCents;
    }
}
