    public function expressCents(int $grams): int
    {
        return (int) round($grams / 1000 * 300);
    }
