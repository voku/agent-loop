<?php

declare(strict_types=1);

namespace Shop\Customer;

final class LoyaltyLedger
{
    /** @var array<string, int> */
    private array $balances = [];

    /** @var list<array{customer: string, points: int}> */
    private array $entries = [];

    public function earn(string $customerId, int $points): void
    {
        $this->book($customerId, $points);
    }

    public function revoke(string $customerId, int $points): void
    {
        $this->book($customerId, -$points);
    }

    public function balance(string $customerId): int
    {
        return $this->balances[$customerId] ?? 0;
    }

    /** @return list<array{customer: string, points: int}> */
    public function entries(): array
    {
        return $this->entries;
    }

    private function book(string $customerId, int $points): void
    {
        if ($points === 0) {
            return;
        }
        $this->balances[$customerId] = ($this->balances[$customerId] ?? 0) + $points;
        $this->entries[] = ['customer' => $customerId, 'points' => $points];
    }
}
