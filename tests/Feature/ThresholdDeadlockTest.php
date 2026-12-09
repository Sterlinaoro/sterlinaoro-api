<?php

namespace Tests\Feature;

use Illuminate\Database\DeadlockException;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Usa DatabaseMigrations e NON RefreshDatabase: dentro la transazione di RefreshDatabase quella del controller è
 * annidata e Laravel non ripete le transazioni annidate.
 */
class ThresholdDeadlockTest extends TestCase
{
    use DatabaseMigrations;

    public function test_thresholds_update_retries_after_a_deadlock(): void
    {
        $r = $this->postJson('/v1/installations', ['platform' => 'ios'])->assertCreated();
        $headers = ['Authorization' => 'Installation '.$r->json('installation_id').':'.$r->json('segreto')];

        // Alla PRIMA insert su `thresholds` simula un deadlock; i tentativi successivi passano.
        $thrown = false;
        DB::beforeExecuting(function (string $query) use (&$thrown) {
            if (! $thrown && str_contains($query, 'insert') && str_contains($query, '"thresholds"')) {
                $thrown = true;

                throw new DeadlockException('Deadlock found', 40001);
            }
        });

        $this->putJson('/v1/installation/thresholds', ['min_eur_g' => 90, 'max_eur_g' => 110], $headers)->assertOk();

        $this->assertTrue($thrown);
        $this->assertEquals(90.00, DB::table('thresholds')->where('kind', 'min')->value('price_eur_g'));
        $this->assertEquals(110.00, DB::table('thresholds')->where('kind', 'max')->value('price_eur_g'));
    }
}
