<?php

declare(strict_types=1);

namespace Shop\Billing;

final class PaymentGateway
{
    /** @var list<array{order: string, cents: int}> */
    private array $refunds = [];

    public function refund(string $orderId, int $cents): void
    {
        if ($cents <= 0) {
            throw new \InvalidArgumentException('A refund must be positive.');
        }
        $this->refunds[] = ['order' => $orderId, 'cents' => $cents];
    }

    /** @return list<array{order: string, cents: int}> */
    public function refunds(): array
    {
        return $this->refunds;
    }
}
