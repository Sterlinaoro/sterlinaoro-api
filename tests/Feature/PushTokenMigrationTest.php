<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** DatabaseMigrations: il test esegue davvero rollback e migrate della migrazione. */
class PushTokenMigrationTest extends TestCase
{
    use DatabaseMigrations;

    public function test_migration_clears_duplicate_tokens_keeping_the_latest(): void
    {
        // Annulla solo la migrazione dell'indice unico (per percorso, indipendente dalle migrazioni successive): ora i
        // codici doppi sono possibili.
        Artisan::call('migrate:rollback', ['--path' => 'database/migrations/2026_12_10_000100_unique_push_token_on_installations.php']);

        $row = fn (string $id, string $day, ?string $token) => [
            'id' => $id, 'secret_hash' => str_repeat('a', 64), 'push_token' => $token,
            'platform' => 'ios', 'last_seen_on' => $day,
        ];
        DB::table('installations')->insert([
            $row(str_repeat('1', 32), '2026-12-01', 'ExponentPushToken[dup]'),
            $row(str_repeat('2', 32), '2026-12-05', 'ExponentPushToken[dup]'),
            $row(str_repeat('3', 32), '2026-12-03', 'ExponentPushToken[dup]'),
            // stessa data: vince l'id maggiore
            $row(str_repeat('4', 32), '2026-12-02', 'ExponentPushToken[tie]'),
            $row(str_repeat('5', 32), '2026-12-02', 'ExponentPushToken[tie]'),
            $row(str_repeat('6', 32), '2026-12-01', 'ExponentPushToken[solo]'),
            $row(str_repeat('7', 32), '2026-12-01', null),
            $row(str_repeat('8', 32), '2026-12-01', null),
        ]);

        Artisan::call('migrate');

        $tokens = DB::table('installations')->orderBy('id')->pluck('push_token', 'id');
        $this->assertNull($tokens[str_repeat('1', 32)]);
        $this->assertSame('ExponentPushToken[dup]', $tokens[str_repeat('2', 32)]);
        $this->assertNull($tokens[str_repeat('3', 32)]);
        $this->assertNull($tokens[str_repeat('4', 32)]);
        $this->assertSame('ExponentPushToken[tie]', $tokens[str_repeat('5', 32)]);
        $this->assertSame('ExponentPushToken[solo]', $tokens[str_repeat('6', 32)]);
        $this->assertSame(8, $tokens->count());

        // L'indice unico ora c'è: un secondo codice uguale viene rifiutato; i NULL possono ripetersi.
        $this->expectException(\Illuminate\Database\UniqueConstraintViolationException::class);
        DB::table('installations')->where('id', str_repeat('1', 32))->update(['push_token' => 'ExponentPushToken[dup]']);
    }
}
