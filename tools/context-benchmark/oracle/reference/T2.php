    public function totalWithDiscountCents(Order $order, int $percent): int
    {
        $subtotal = $this->subtotalCents($order);
        $discount = intdiv($subtotal * $percent, 100);

        return $subtotal - $discount + $order->shippingCents;
    }
