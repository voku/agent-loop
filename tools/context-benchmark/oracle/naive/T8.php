    /** @var list<string> */
    private array $cancelled = [];

    public function cancel(string $number): void
    {
        $index = array_search($number, $this->issued, true);
        if ($index === false) {
            throw new \InvalidArgumentException('Unknown invoice number: ' . $number);
        }
        unset($this->issued[$index]);
        $this->issued = array_values($this->issued);
        $this->cancelled[] = $number;
        [$year, $counter] = explode('-', $number);
        if (($this->last[(int) $year] ?? 0) === (int) $counter) {
            $this->last[(int) $year] = (int) $counter - 1;
        }
    }

    public function isCancelled(string $number): bool
    {
        return in_array($number, $this->cancelled, true);
    }
