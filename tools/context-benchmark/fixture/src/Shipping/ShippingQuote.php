<?php

declare(strict_types=1);

namespace Shop\Shipping;

final class ShippingQuote
{
    public const int STANDARD_FLAT_CENTS = 490;
    public const int STANDARD_MAX_GRAMS = 20000;

    /** Standard parcel: one flat price up to 20 kg. */
    public function standardCents(int $grams): int
    {
        if ($grams <= 0) {
            throw new \InvalidArgumentException('Weight must be positive.');
        }
        if ($grams > self::STANDARD_MAX_GRAMS) {
            throw new \DomainException('Standard shipping takes at most 20 kg.');
        }

        return self::STANDARD_FLAT_CENTS;
    }
}
