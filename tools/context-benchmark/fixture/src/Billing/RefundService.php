<?php

declare(strict_types=1);

namespace Shop\Billing;

use Shop\Customer\LoyaltyLedger;
use Shop\Orders\Order;

final class RefundService
{
    public function __construct(
        private readonly PaymentGateway $payments,
        private readonly LoyaltyLedger $loyalty,
    ) {
    }

    /**
     * Refunds the shipping fee of an order, for example after a late delivery.
     *
     * @return int the refunded amount in cents
     */
    public function refundShipping(Order $order): int
    {
        $order->markShippingRefunded();
        $this->payments->refund($order->id, $order->shippingCents);

        return $order->shippingCents;
    }
}
