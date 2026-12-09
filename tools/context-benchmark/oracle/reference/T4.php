    public function totalCents(): int
    {
        return (int) round($this->quantity * $this->unitTenthCents / 10, 0, PHP_ROUND_HALF_EVEN);
    }
