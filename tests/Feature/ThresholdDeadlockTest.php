<?php

namespace Tests\Feature;

use Illuminate\Database\DeadlockException;
use Illuminate\Database\UniqueConstraintViolationException;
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

    public function test_push_token_retries_once_on_unique_collision(): void
    {
        $make = function () {
            $r = $this->postJson('/v1/installations', ['platform' => 'ios'])->assertCreated();

            return [$r->json('installation_id'), ['Authorization' => 'Installation '.$r->json('installation_id').':'.$r->json('segreto')]];
        };
        [$a, $ha] = $make();
        [$b, $hb] = $make();
        $token = 'ExponentPushToken[same]';
        $this->putJson('/v1/installation/push-token', ['push_token' => $token], $ha)->assertNoContent();

        // Al PRIMO aggiornamento del codice simula la collisione sull'indice unico (corsa con un'altra richiesta).
        $thrown = false;
        DB::beforeExecuting(function (string $query) use (&$thrown) {
            if (! $thrown && str_contains($query, 'update "installations"') && str_contains($query, '"push_token"')) {
                $thrown = true;

                throw new UniqueConstraintViolationException('sqlite', $query, [], new \Exception('UNIQUE constraint failed'));
            }
        });

        $this->putJson('/v1/installation/push-token', ['push_token' => $token], $hb)->assertNoContent();

        $this->assertTrue($thrown);
        $this->assertNull(DB::table('installations')->where('id', $a)->value('push_token'));
        $this->assertSame($token, DB::table('installations')->where('id', $b)->value('push_token'));
    }
}
