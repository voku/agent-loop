    public function expressCents(int $grams): int
    {
        if ($grams <= 0) {
            throw new \InvalidArgumentException('Weight must be positive.');
        }

        return intdiv($grams + 999, 1000) * 300;
    }
