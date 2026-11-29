<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SeparationTest extends TestCase
{
    use RefreshDatabase;

    public function test_installation_tables_have_no_user_reference(): void
    {
        foreach (['installations', 'thresholds'] as $table) {
            foreach (Schema::getColumnListing($table) as $column) {
                $this->assertStringStartsNotWith('user', $column, "$table.$column");
            }
        }
    }

    public function test_installation_tables_have_no_foreign_key_to_users(): void
    {
        $this->assertSame([], Schema::getForeignKeys('installations'));

        $fks = Schema::getForeignKeys('thresholds');
        $this->assertCount(1, $fks);
        $this->assertSame('installations', $fks[0]['foreign_table']);
        $this->assertSame(['installation_id'], $fks[0]['columns']);
    }

    public function test_installation_tables_store_no_times_linkable_to_accounts(): void
    {
        foreach (['installations', 'thresholds'] as $table) {
            $this->assertFalse(Schema::hasColumn($table, 'created_at'), "$table.created_at");
            $this->assertFalse(Schema::hasColumn($table, 'updated_at'), "$table.updated_at");
        }
        // Elenco chiuso: una colonna nuova va valutata per la separazione prima di aggiornare il test.
        $this->assertEqualsCanonicalizing(
            ['id', 'secret_hash', 'push_token', 'platform', 'last_seen_on'],
            Schema::getColumnListing('installations')
        );
        $this->assertEqualsCanonicalizing(
            ['installation_id', 'kind', 'price_eur_g', 'active', 'triggered_at'],
            Schema::getColumnListing('thresholds')
        );
        $this->assertSame('date', Schema::getColumnType('installations', 'last_seen_on'));
    }

    public function test_bearer_token_rejected_on_installation_routes(): void
    {
        $token = User::factory()->create()->createToken('app')->plainTextToken;

        $this->withToken($token)->getJson('/v1/installation/thresholds')
            ->assertStatus(401)->assertExactJson(['error' => 'installazione_non_valida']);
        $this->withToken($token)->putJson('/v1/installation/push-token', ['push_token' => 'ExpoPushToken[a]'])->assertStatus(401);
        $this->withToken($token)->deleteJson('/v1/installation')->assertStatus(401);
    }

    public function test_installation_creation_rejects_any_authorization_header(): void
    {
        $token = User::factory()->create()->createToken('app')->plainTextToken;
        $body = ['error' => 'credenziali_non_ammesse'];

        $this->postJson('/v1/installations', ['platform' => 'ios'], ['Authorization' => 'Bearer '.$token])
            ->assertStatus(401)->assertExactJson($body);
        $this->postJson('/v1/installations', ['platform' => 'ios'], ['Authorization' => 'Installation x:y'])
            ->assertStatus(401)->assertExactJson($body);
        $this->postJson('/v1/installations', ['platform' => 'ios'], ['Authorization' => 'qualunque'])
            ->assertStatus(401)->assertExactJson($body);
        $this->assertDatabaseCount('installations', 0);

        $this->postJson('/v1/installations', ['platform' => 'ios'])->assertCreated();
    }

    public function test_installation_credential_does_not_authenticate_an_account(): void
    {
        $r = $this->postJson('/v1/installations', ['platform' => 'ios'])->assertCreated();
        $h = ['Authorization' => 'Installation '.$r->json('installation_id').':'.$r->json('segreto')];

        $this->getJson('/v1/account', $h)->assertStatus(401);
    }

    public function test_installation_requests_do_not_log_account_data(): void
    {
        // Logger reale + listener MessageLogged (Log::spy() sostituirebbe il logger e il listener
        // non scatterebbe mai). Il canarino prova che la cattura funziona.
        $entries = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$entries) {
            $entries[] = $e->message.' '.json_encode($e->context, JSON_UNESCAPED_UNICODE);
        });
        Log::debug('canary');

        $r = $this->postJson('/v1/installations', ['platform' => 'android'])->assertCreated();
        $h = ['Authorization' => 'Installation '.$r->json('installation_id').':'.$r->json('segreto')];
        $this->putJson('/v1/installation/push-token', ['push_token' => 'ExpoPushToken[abc]'], $h)->assertNoContent();
        $this->putJson('/v1/installation/thresholds', ['min_eur_g' => 90, 'max_eur_g' => 120], $h)->assertOk();
        $this->getJson('/v1/installation/thresholds', $h)->assertOk();
        $this->getJson('/v1/installation/thresholds')->assertStatus(401);
        $this->deleteJson('/v1/installation', [], $h)->assertNoContent();
        $this->artisan('installations:prune')->assertSuccessful();

        $this->assertContains('canary []', $entries, 'il listener non cattura i log: il test non verificherebbe nulla');
        foreach ($entries as $entry) {
            if ($entry === 'canary []') {
                continue;
            }
            $this->assertStringNotContainsString('@', $entry);
            $this->assertStringNotContainsString('user_id', $entry);
        }
    }
}
