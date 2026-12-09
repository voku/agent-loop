<?php

declare(strict_types=1);

namespace Shop\Billing;

/**
 * One invoice line. Unit prices of metered products (data volume, API calls) are kept in tenths of a cent.
 */
final class InvoiceLine
{
    public function __construct(
        public readonly string $description,
        public readonly int $quantity,
        public readonly int $unitTenthCents,
    ) {
    }
}
