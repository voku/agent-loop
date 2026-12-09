<?php

declare(strict_types=1);

namespace Shop\Billing;

final class InvoiceNumberSequence
{
    /** @var array<int, int> year => last issued counter */
    private array $last = [];

    /** @var list<string> */
    private array $issued = [];

    public function next(int $year): string
    {
        $counter = ($this->last[$year] ?? 0) + 1;
        $this->last[$year] = $counter;
        $number = sprintf('%d-%04d', $year, $counter);
        $this->issued[] = $number;

        return $number;
    }

    /** @return list<string> */
    public function issued(): array
    {
        return $this->issued;
    }
}
