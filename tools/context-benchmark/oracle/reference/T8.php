    /** @var list<string> */
    private array $cancelled = [];

    public function cancel(string $number): void
    {
        if (!in_array($number, $this->issued, true)) {
            throw new \InvalidArgumentException('Unknown invoice number: ' . $number);
        }
        $this->cancelled[] = $number;
    }

    public function isCancelled(string $number): bool
    {
        return in_array($number, $this->cancelled, true);
    }
