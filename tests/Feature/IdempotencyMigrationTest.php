<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** DatabaseMigrations: il test esegue davvero rollback e migrate della migrazione. */
class IdempotencyMigrationTest extends TestCase
{
    use DatabaseMigrations;

    private const PERCORSO = 'database/migrations/2026_12_10_000000_add_idempotency_key_to_quote_requests.php';

    public function test_rollback_and_migrate_can_be_repeated_twice(): void
    {
        for ($ciclo = 1; $ciclo <= 2; $ciclo++) {
            Artisan::call('migrate:rollback', ['--path' => self::PERCORSO]);
            $this->assertFalse(Schema::hasColumn('quote_requests', 'idempotency_key_hash'), "ciclo {$ciclo}: colonna ancora presente dopo il rollback");

            Artisan::call('migrate', ['--path' => self::PERCORSO]);
            $this->assertTrue(Schema::hasColumn('quote_requests', 'idempotency_key_hash'), "ciclo {$ciclo}: colonna assente dopo migrate");
        }

        Artisan::call('migrate:rollback', ['--path' => self::PERCORSO]);
        $this->assertFalse(Schema::hasColumn('quote_requests', 'idempotency_key_hash'));
    }
}
