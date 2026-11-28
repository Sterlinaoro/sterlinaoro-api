<?php

namespace App\Prices;

use Carbon\CarbonImmutable;

final readonly class PricePoint
{
    public const GRAMS_PER_OUNCE = 31.1035;

    public function __construct(
        public CarbonImmutable $at,
        public float $eurOz,
        public float $eurG,
    ) {}

    public static function fromOunce(CarbonImmutable $at, float $eurOz): self
    {
        return new self($at, $eurOz, $eurOz / self::GRAMS_PER_OUNCE);
    }
}
