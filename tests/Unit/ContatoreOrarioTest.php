<?php

namespace Tests\Unit;

use App\Support\ContatoreOrario;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Tests\TestCase;

class ContatoreOrarioTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_counts_within_the_hour_and_signals_once_over_the_threshold(): void
    {
        $this->travelTo(now('UTC')->setTime(10, 5));

        $this->assertSame([1, false], ContatoreOrario::incrementa('prova', 2));
        $this->assertSame([2, false], ContatoreOrario::incrementa('prova', 2));
        $this->assertSame([3, true], ContatoreOrario::incrementa('prova', 2));
        $this->assertSame([4, false], ContatoreOrario::incrementa('prova', 2));
    }

    public function test_a_new_hour_starts_from_zero_and_signals_again(): void
    {
        $this->travelTo(now('UTC')->setTime(10, 59, 59));
        $this->assertSame([1, true], ContatoreOrario::incrementa('prova', 0));
        $this->assertSame([2, false], ContatoreOrario::incrementa('prova', 0));

        $this->travelTo(now('UTC')->setTime(11, 0, 0));

        $this->assertSame([1, true], ContatoreOrario::incrementa('prova', 0));
    }

    public function test_the_hour_key_is_computed_once_per_call(): void
    {
        // Allo scoccare dell'ora a meta' chiamata: se la chiave fosse ricalcolata, contatore e segnale starebbero in ore diverse.
        $this->travelTo(now('UTC')->setTime(10, 59, 59)->setMicros(900000));
        $chiavi = [];
        Event::listen(KeyWritten::class, function (KeyWritten $e) use (&$chiavi) {
            $chiavi[] = $e->key;
            $this->travelTo(now('UTC')->setTime(11, 0, 1));
        });

        ContatoreOrario::incrementa('prova', 0);

        $ore = array_map(fn ($k) => preg_replace('/^ora:prova:(segnalato:)?/', '', $k), $chiavi);
        $this->assertCount(2, $ore);
        $this->assertSame(1, count(array_unique($ore)), implode(', ', $chiavi));
    }
}
