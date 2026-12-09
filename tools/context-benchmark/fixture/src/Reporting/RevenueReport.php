<?php

declare(strict_types=1);

namespace Shop\Reporting;

final class RevenueReport
{
    /** @var list<array{day: string, cents: int}> */
    private array $rows = [];

    public function add(string $day, int $cents): void
    {
        $this->rows[] = ['day' => $day, 'cents' => $cents];
    }

    public function toCsv(): string
    {
        $out = "day;revenue\n";
        foreach ($this->rows as $row) {
            $out .= sprintf("%s;%d.%02d\n", $row['day'], intdiv($row['cents'], 100), $row['cents'] % 100);
        }

        return $out;
    }
}
