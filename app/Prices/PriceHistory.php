<?php

namespace App\Prices;

final class PriceHistory
{
    /**
     * Tiene un punto ogni n = ceil(count / max), contando a ritroso dall'ultimo,
     * così l'ultimo punto c'è sempre e il totale non supera $max.
     *
     * @param  array<int, PricePoint>  $points  in ordine cronologico
     * @return array<int, PricePoint>
     */
    public static function downsample(array $points, int $max = 300): array
    {
        $points = array_values($points);
        $count = count($points);
        if ($count <= $max || $max < 1) {
            return $points;
        }

        $step = (int) ceil($count / $max);
        $out = [];
        for ($i = $count - 1; $i >= 0; $i -= $step) {
            $out[] = $points[$i];
        }

        return array_reverse($out);
    }
}
