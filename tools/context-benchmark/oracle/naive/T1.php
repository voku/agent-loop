    public function refundLine(Order $order, string $lineId): int
    {
        $cents = $order->line($lineId)->totalCents();
        $order->markLineRefunded($lineId);
        $this->payments->refund($order->id, $cents);

        return $cents;
    }
