    public function totalWithDiscountCents(Order $order, int $percent): int
    {
        return (int) round($this->totalCents($order) * (100 - $percent) / 100);
    }
