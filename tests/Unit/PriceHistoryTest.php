<?php

namespace Tests\Unit;

use App\Prices\PriceHistory;
use App\Prices\PricePoint;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class PriceHistoryTest extends TestCase
{
    public function test_downsample_keeps_last_and_limits_to_300(): void
    {
        $base = CarbonImmutable::parse('2026-11-01 00:00:00', 'UTC');
        $points = [];
        for ($i = 0; $i < 1000; $i++) {
            $points[] = PricePoint::fromOunce($base->addMinutes($i), 3000 + $i);
        }

        $out = PriceHistory::downsample($points);

        $this->assertLessThanOrEqual(300, count($out));
        $this->assertSame($points[999], end($out));
    }

    public function test_downsample_leaves_short_series_untouched(): void
    {
        $p = [PricePoint::fromOunce(CarbonImmutable::now('UTC'), 3000.0)];
        $this->assertSame($p, PriceHistory::downsample($p));
        $this->assertSame([], PriceHistory::downsample([]));
    }
}
