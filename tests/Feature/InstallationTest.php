<?php

namespace Tests\Feature;

use App\Models\Installation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InstallationTest extends TestCase
{
    use RefreshDatabase;

    private function register(): array
    {
        $r = $this->postJson('/v1/installations', ['platform' => 'ios'])->assertCreated();

        return [$r->json('installation_id'), $r->json('segreto')];
    }

    private function auth(string $id, string $secret): array
    {
        return ['Authorization' => "Installation $id:$secret"];
    }

    public function test_create_returns_secret_once_and_stores_hash(): void
    {
        [$id, $secret] = $this->register();

        // id casuale (non un ULID, che conterrebbe l'ora di creazione)
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $id);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $secret);
        $row = DB::table('installations')->where('id', $id)->first();
        $this->assertSame(now('UTC')->toDateString(), $row->last_seen_on);
        $this->assertSame(hash('sha256', $secret), $row->secret_hash);
        $this->assertNotSame($secret, $row->secret_hash);
        $this->assertNotNull(Installation::findByCredential($id, $secret));
        $this->assertNull(Installation::findByCredential($id, str_repeat('a', 64)));
    }

    public function test_platform_is_validated(): void
    {
        $this->postJson('/v1/installations', ['platform' => 'windows'])->assertStatus(422);
        $this->postJson('/v1/installations', [])->assertStatus(422);
    }

    public function test_invalid_credentials_are_rejected(): void
    {
        [$id, $secret] = $this->register();
        $body = ['error' => 'installazione_non_valida'];

        $this->getJson('/v1/installation/thresholds')->assertStatus(401)->assertExactJson($body);
        $this->getJson('/v1/installation/thresholds', $this->auth($id, str_repeat('0', 64)))->assertStatus(401)->assertExactJson($body);
        $this->getJson('/v1/installation/thresholds', $this->auth(str_repeat('0', 32), $secret))->assertStatus(401);
        $this->getJson('/v1/installation/thresholds', $this->auth(strtoupper($id), $secret))->assertStatus(401);
        $this->getJson('/v1/installation/thresholds', $this->auth('01HZZZZZZZZZZZZZZZZZZZZZZZ', $secret))->assertStatus(401);
        $this->getJson('/v1/installation/thresholds', ['Authorization' => "Installation $id$secret"])->assertStatus(401);
        $this->getJson('/v1/installation/thresholds', ['Authorization' => "Installation $id:short"])->assertStatus(401);
        $this->getJson('/v1/installation/thresholds', $this->auth($id, $secret))->assertOk();
    }

    public function test_creation_is_rate_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/v1/installations', ['platform' => 'android'])->assertCreated();
        }
        $this->postJson('/v1/installations', ['platform' => 'android'])->assertStatus(429);
    }

    public function test_installation_routes_are_rate_limited_per_ip(): void
    {
        [$a, $sa] = $this->register();
        [$b, $sb] = $this->register();

        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/v1/installation/thresholds', $this->auth($a, $sa))->assertOk();
        }

        // 61a richiesta nel minuto dallo stesso IP: 429, anche con un'altra installazione o credenziali errate
        // (il limite è per IP e viene prima dell'autenticazione).
        $this->getJson('/v1/installation/thresholds', $this->auth($a, $sa))->assertStatus(429);
        $this->getJson('/v1/installation/thresholds', $this->auth($b, $sb))->assertStatus(429);
        $this->getJson('/v1/installation/thresholds', $this->auth($a, str_repeat('0', 64)))->assertStatus(429);
        // Un altro IP non è toccato.
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])
            ->getJson('/v1/installation/thresholds', $this->auth($b, $sb))->assertOk();
    }

    public function test_thresholds_must_be_multiples_of_050_and_in_range(): void
    {
        [$id, $secret] = $this->register();
        $h = $this->auth($id, $secret);

        $put = fn ($v) => $this->putJson('/v1/installation/thresholds', ['min_eur_g' => $v, 'max_eur_g' => null], $h);

        $put(95.30)->assertStatus(422);
        $put(5)->assertStatus(422);
        $put(1500)->assertStatus(422);
        $put('abc')->assertStatus(422);
        $put(95.50)->assertOk()->assertExactJson([
            'min' => ['eur_g' => 95.5, 'attiva' => true, 'scattata_il' => null],
            'max' => null,
        ]);
        $this->putJson('/v1/installation/thresholds', ['min_eur_g' => 95.5], $h)->assertStatus(422);
    }

    public function test_min_must_be_lower_than_max(): void
    {
        [$id, $secret] = $this->register();
        $h = $this->auth($id, $secret);

        $this->putJson('/v1/installation/thresholds', ['min_eur_g' => 100, 'max_eur_g' => 100], $h)->assertStatus(422);
        // uguali una volta arrotondati ai centesimi
        $this->putJson('/v1/installation/thresholds', ['min_eur_g' => 95.499, 'max_eur_g' => 95.5], $h)->assertStatus(422);
        $this->putJson('/v1/installation/thresholds', ['min_eur_g' => 110, 'max_eur_g' => 100], $h)->assertStatus(422);
        $this->putJson('/v1/installation/thresholds', ['min_eur_g' => 100, 'max_eur_g' => 100.5], $h)->assertOk();
    }

    public function test_changing_a_threshold_reactivates_it(): void
    {
        [$id, $secret] = $this->register();
        $h = $this->auth($id, $secret);
        $this->putJson('/v1/installation/thresholds', ['min_eur_g' => 90, 'max_eur_g' => 120], $h)->assertOk();
        DB::table('thresholds')->where('installation_id', $id)->update(['active' => false, 'triggered_at' => now()]);

        // valore invariato: resta scattata; valore cambiato: torna attiva
        $this->putJson('/v1/installation/thresholds', ['min_eur_g' => 90, 'max_eur_g' => 130], $h)->assertOk();
        $min = DB::table('thresholds')->where('installation_id', $id)->where('kind', 'min')->first();
        $max = DB::table('thresholds')->where('installation_id', $id)->where('kind', 'max')->first();
        $this->assertEquals(0, $min->active);
        $this->assertNotNull($min->triggered_at);
        $this->assertEquals(1, $max->active);
        $this->assertNull($max->triggered_at);

        $this->putJson('/v1/installation/thresholds', ['min_eur_g' => 91, 'max_eur_g' => 130], $h)->assertOk()
            ->assertJsonPath('min', ['eur_g' => 91, 'attiva' => true, 'scattata_il' => null]);
    }

    public function test_triggered_at_is_serialized_as_utc_iso(): void
    {
        [$id, $secret] = $this->register();
        $h = $this->auth($id, $secret);
        $this->putJson('/v1/installation/thresholds', ['min_eur_g' => 90, 'max_eur_g' => null], $h)->assertOk();
        DB::table('thresholds')->where('installation_id', $id)->update(['active' => false, 'triggered_at' => '2026-11-20 10:30:00']);

        $this->getJson('/v1/installation/thresholds', $h)->assertOk()
            ->assertJsonPath('min', ['eur_g' => 90, 'attiva' => false, 'scattata_il' => '2026-11-20T10:30:00Z']);
    }

    public function test_null_removes_threshold(): void
    {
        [$id, $secret] = $this->register();
        $h = $this->auth($id, $secret);
        $this->putJson('/v1/installation/thresholds', ['min_eur_g' => 90, 'max_eur_g' => 120], $h)->assertOk();
        $this->putJson('/v1/installation/thresholds', ['min_eur_g' => null, 'max_eur_g' => 120], $h)->assertOk()
            ->assertJsonPath('min', null)
            ->assertJsonPath('max.eur_g', 120);
        $this->assertSame(1, DB::table('thresholds')->count());
        $this->getJson('/v1/installation/thresholds', $h)->assertJsonPath('min', null);
    }

    public function test_push_token_validation_and_storage(): void
    {
        [$id, $secret] = $this->register();
        $h = $this->auth($id, $secret);

        $this->putJson('/v1/installation/push-token', ['push_token' => 'nope'], $h)->assertStatus(422);
        $this->putJson('/v1/installation/push-token', ['push_token' => 'ExponentPushToken[abc_-123]'], $h)->assertNoContent();
        $this->assertSame('ExponentPushToken[abc_-123]', DB::table('installations')->where('id', $id)->value('push_token'));
        $this->putJson('/v1/installation/push-token', ['push_token' => 'ExpoPushToken[xyz]'], $h)->assertNoContent();
    }

    public function test_delete_installation_cascades_thresholds(): void
    {
        [$id, $secret] = $this->register();
        $h = $this->auth($id, $secret);
        $this->putJson('/v1/installation/thresholds', ['min_eur_g' => 90, 'max_eur_g' => 120], $h)->assertOk();

        $this->deleteJson('/v1/installation', [], $h)->assertNoContent();
        $this->assertSame(0, DB::table('installations')->count());
        $this->assertSame(0, DB::table('thresholds')->count());
        $this->getJson('/v1/installation/thresholds', $h)->assertStatus(401);
    }

    public function test_last_seen_date_is_updated_when_the_day_changes(): void
    {
        [$id, $secret] = $this->register();
        DB::table('installations')->where('id', $id)->update(['last_seen_on' => now('UTC')->subDays(5)->toDateString()]);

        $this->getJson('/v1/installation/thresholds', $this->auth($id, $secret))->assertOk();

        $this->assertSame(now('UTC')->toDateString(), DB::table('installations')->where('id', $id)->value('last_seen_on'));
    }

    public function test_last_seen_date_is_not_rewritten_on_the_same_day(): void
    {
        [$id, $secret] = $this->register();
        DB::enableQueryLog();

        $this->getJson('/v1/installation/thresholds', $this->auth($id, $secret))->assertOk();

        $writes = array_filter(DB::getQueryLog(), fn ($q) => str_starts_with(strtolower($q['query']), 'update'));
        $this->assertSame([], array_values($writes));
    }

    public function test_concurrent_first_put_does_not_fail(): void
    {
        // Simula la PUT parallela arrivata prima: la soglia esiste già quando questa richiesta la inserisce.
        [$id, $secret] = $this->register();
        DB::table('thresholds')->insert(['installation_id' => $id, 'kind' => 'min', 'price_eur_g' => 80, 'active' => true]);

        $this->putJson('/v1/installation/thresholds', ['min_eur_g' => 90, 'max_eur_g' => 120], $this->auth($id, $secret))
            ->assertOk()
            ->assertJsonPath('min', ['eur_g' => 90, 'attiva' => true, 'scattata_il' => null])
            ->assertJsonPath('max.eur_g', 120);
        $this->assertSame(2, DB::table('thresholds')->where('installation_id', $id)->count());
    }

    public function test_thresholds_of_other_installations_are_untouched(): void
    {
        [$a, $sa] = $this->register();
        [$b, $sb] = $this->register();
        $this->putJson('/v1/installation/thresholds', ['min_eur_g' => 90, 'max_eur_g' => 120], $this->auth($a, $sa))->assertOk();
        $this->putJson('/v1/installation/thresholds', ['min_eur_g' => 90, 'max_eur_g' => 120], $this->auth($b, $sb))->assertOk();

        $this->putJson('/v1/installation/thresholds', ['min_eur_g' => null, 'max_eur_g' => 130], $this->auth($a, $sa))->assertOk();

        $this->getJson('/v1/installation/thresholds', $this->auth($b, $sb))->assertExactJson([
            'min' => ['eur_g' => 90, 'attiva' => true, 'scattata_il' => null],
            'max' => ['eur_g' => 120, 'attiva' => true, 'scattata_il' => null],
        ]);
    }

    public function test_prune_deletes_installations_idle_180_days(): void
    {
        $mk = fn (int $days) => Installation::create([
            'platform' => 'ios', 'secret_hash' => hash('sha256', (string) $days),
            'last_seen_on' => now('UTC')->subDays($days)->toDateString(),
        ])->id;
        $old = $mk(181);
        $recent = $mk(179);
        DB::table('thresholds')->insert(['installation_id' => $old, 'kind' => 'max', 'price_eur_g' => 120, 'active' => true]);

        $this->artisan('installations:prune')->assertSuccessful();

        $this->assertNull(Installation::find($old));
        $this->assertNotNull(Installation::find($recent));
        $this->assertSame(0, DB::table('thresholds')->count());
    }

    public function test_push_token_moves_to_the_new_installation(): void
    {
        [$a, $sa] = $this->register();
        [$b, $sb] = $this->register();
        $token = 'ExponentPushToken[same]';
        $this->putJson('/v1/installation/thresholds', ['min_eur_g' => 90, 'max_eur_g' => null], $this->auth($a, $sa))->assertOk();

        $this->putJson('/v1/installation/push-token', ['push_token' => $token], $this->auth($a, $sa))->assertNoContent();
        $this->putJson('/v1/installation/push-token', ['push_token' => $token], $this->auth($b, $sb))->assertNoContent();

        $this->assertNull(DB::table('installations')->where('id', $a)->value('push_token'));
        $this->assertSame($token, DB::table('installations')->where('id', $b)->value('push_token'));
        // L'altra installazione non si cancella e conserva le soglie.
        $this->assertSame(1, DB::table('thresholds')->where('installation_id', $a)->count());
    }

    public function test_same_token_on_the_same_installation_stays_put(): void
    {
        [$a, $sa] = $this->register();
        $token = 'ExponentPushToken[same]';

        $this->putJson('/v1/installation/push-token', ['push_token' => $token], $this->auth($a, $sa))->assertNoContent();
        $this->putJson('/v1/installation/push-token', ['push_token' => $token], $this->auth($a, $sa))->assertNoContent();

        $this->assertSame($token, DB::table('installations')->where('id', $a)->value('push_token'));
    }
}
