<?php

declare(strict_types=1);

namespace Shop\Orders;

/**
 * The shopping cart before checkout.
 *
 * Lines are keyed by SKU. Setting a quantity to 0 keeps the line until checkout, so the storefront can show it as
 * "removed" with an undo link; a line with quantity 0 is not an item.
 */
final class Cart
{
    /** @var array<string, int> SKU => quantity */
    private array $quantities = [];

    public function set(string $sku, int $quantity): void
    {
        if ($quantity < 0) {
            throw new \InvalidArgumentException('Quantity must not be negative.');
        }
        $this->quantities[$sku] = $quantity;
    }

    public function quantity(string $sku): int
    {
        return $this->quantities[$sku] ?? 0;
    }

    public function itemCount(): int
    {
        return array_sum($this->quantities);
    }

    /** @return array<string, int> */
    public function lines(): array
    {
        return $this->quantities;
    }
}
