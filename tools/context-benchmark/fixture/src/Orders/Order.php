<?php

declare(strict_types=1);

namespace Shop\Orders;

final class Order
{
    /** @var array<string, OrderLine> */
    private array $lines = [];

    /** @var list<string> */
    private array $refundedLineIds = [];

    private bool $shippingRefunded = false;

    public function __construct(
        public readonly string $id,
        public readonly string $customerId,
        public readonly int $shippingCents,
    ) {
    }

    public function addLine(OrderLine $line): void
    {
        $this->lines[$line->id] = $line;
    }

    /** @return array<string, OrderLine> */
    public function lines(): array
    {
        return $this->lines;
    }

    public function line(string $id): OrderLine
    {
        if (!isset($this->lines[$id])) {
            throw new \InvalidArgumentException('Unknown order line: ' . $id);
        }

        return $this->lines[$id];
    }

    public function markLineRefunded(string $id): void
    {
        $this->line($id);
        if (in_array($id, $this->refundedLineIds, true)) {
            throw new \LogicException('Order line already refunded: ' . $id);
        }
        $this->refundedLineIds[] = $id;
    }

    /** @return list<string> */
    public function refundedLineIds(): array
    {
        return $this->refundedLineIds;
    }

    public function markShippingRefunded(): void
    {
        if ($this->shippingRefunded) {
            throw new \LogicException('Shipping already refunded for order ' . $this->id);
        }
        $this->shippingRefunded = true;
    }

    public function isShippingRefunded(): bool
    {
        return $this->shippingRefunded;
    }
}
