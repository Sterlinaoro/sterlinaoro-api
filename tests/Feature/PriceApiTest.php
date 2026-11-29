<?php

namespace Tests\Feature;

use App\Models\Price;
use App\Models\User;
use App\Providers\AppServiceProvider;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PriceApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sterlinaoro.wp_base_url' => 'https://wp.test']);
        Cache::flush();
        // Gli orari di WordPress sono ora di Roma (CET, UTC+1): qui sono tutti nel passato.
        $this->travelTo(CarbonImmutable::parse('2026-11-28 18:00:00', 'UTC'));
    }

    private function token(): string
    {
        return User::factory()->create()->createToken('app')->plainTextToken;
    }

    public function test_requires_account_token(): void
    {
        $r = $this->postJson('/v1/installations', ['platform' => 'ios'])->assertCreated();
        $cred = ['Authorization' => 'Installation '.$r->json('installation_id').':'.$r->json('segreto')];

        $this->getJson('/v1/prices/latest')->assertStatus(401);
        $this->getJson('/v1/prices/history?period=1w')->assertStatus(401);
        $this->withHeaders($cred)->getJson('/v1/prices/latest')->assertStatus(401);
        $this->withHeaders($cred)->getJson('/v1/prices/history?period=1w')->assertStatus(401);
    }

    public function test_latest_returns_rounded_values(): void
    {
        Price::create(['recorded_at' => '2026-11-28 14:41:07', 'eur_oz' => 3341.72, 'eur_g' => 3341.72 / 31.1035]);
        Price::create(['recorded_at' => '2026-11-28 14:00:00', 'eur_oz' => 3000, 'eur_g' => 96.4]);

        $this->withToken($this->token())->getJson('/v1/prices/latest')
            ->assertOk()
            ->assertExactJson([
                'eur_g' => 107.44,
                'eur_oz' => 3341.72,
                'rilevato_il' => '2026-11-28T14:41:07Z',
                'ritardo_minuti' => 5,
            ]);
    }

    public function test_json_numbers_stay_short_when_host_sets_serialize_precision_100(): void
    {
        // SiteGround imposta serialize_precision = 100: senza correzione 107.44 uscirebbe con decine di cifre.
        $previous = ini_get('serialize_precision');
        ini_set('serialize_precision', '100');

        try {
            $this->app->register(AppServiceProvider::class, true);
            Price::create(['recorded_at' => '2026-11-28 14:41:07', 'eur_oz' => 3341.72, 'eur_g' => 3341.72 / 31.1035]);

            $body = $this->withToken($this->token())->get('/v1/prices/latest', ['Accept' => 'application/json'])
                ->assertOk()->getContent();

            $this->assertStringContainsString('"eur_g":107.44,', $body);
            $this->assertStringContainsString('"eur_oz":3341.72,', $body);
        } finally {
            ini_set('serialize_precision', $previous);
        }
    }

    public function test_latest_503_without_price(): void
    {
        $this->withToken($this->token())->getJson('/v1/prices/latest')
            ->assertStatus(503)->assertExactJson(['error' => 'prezzo_non_disponibile']);
    }

    public function test_history_converts_oz_to_gram(): void
    {
        Http::fake(['wp.test/*' => Http::response(['success' => true, 'results' => [
            ['2026-11-21 14:40:00', 3110.35],
            ['2026-11-21 14:42:00', '3110.35'],
        ]])]);

        $this->withToken($this->token())->getJson('/v1/prices/history?period=1w')
            ->assertOk()
            ->assertExactJson(['period' => '1w', 'punti' => [
                ['2026-11-21T13:40:00Z', 100.0],
                ['2026-11-21T13:42:00Z', 100.0],
            ]]);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/wp-json/gold-prices/v1/minute/eur/1w'));
    }

    public function test_history_is_cached(): void
    {
        Http::fake(['wp.test/*' => Http::response(['success' => true, 'results' => [['2026-11-21 14:40:00', 3110.35]]])]);
        $t = $this->token();

        $this->withToken($t)->getJson('/v1/prices/history?period=24h')->assertOk();
        $this->withToken($t)->getJson('/v1/prices/history?period=24h')->assertOk();

        Http::assertSentCount(1);
    }

    public function test_history_503_when_wordpress_fails(): void
    {
        Http::fake(['wp.test/*' => Http::response('<html>sgcaptcha</html>', 200)]);

        $this->withToken($this->token())->getJson('/v1/prices/history?period=1m')
            ->assertStatus(503)->assertExactJson(['error' => 'storico_non_disponibile']);
    }

    public function test_history_skips_invalid_rows(): void
    {
        Http::fake(['wp.test/*' => Http::response(['success' => true, 'results' => [
            ['2026-11-21 14:40:00', 3110.35],
            ['garbage', 3110.35],
            ['2026-11-21 14:41:00', 0],
            ['2026-11-21 14:41:30', -5],
            ['2026-11-21 14:42:00', 'abc'],
            ['2026-11-21 14:43:00', '1e999'],
            ['2026-11-21 14:44:00', '6220.70'],
            ['2026-11-29 09:00:00', 3110.35],
        ]])]);

        $this->withToken($this->token())->getJson('/v1/prices/history?period=1w')
            ->assertOk()
            ->assertExactJson(['period' => '1w', 'punti' => [
                ['2026-11-21T13:40:00Z', 100.0],
                ['2026-11-21T13:44:00Z', 200.0],
            ]]);
    }

    public function test_history_503_when_all_rows_invalid(): void
    {
        Http::fake(['wp.test/*' => Http::response(['success' => true, 'results' => [
            ['garbage', 3110.35],
            ['2026-11-21 14:41:00', 0],
        ]])]);

        $this->withToken($this->token())->getJson('/v1/prices/history?period=1w')
            ->assertStatus(503)->assertExactJson(['error' => 'storico_non_disponibile']);
    }

    public function test_rejects_unknown_period(): void
    {
        $t = $this->token();
        $this->withToken($t)->getJson('/v1/prices/history?period=5y')->assertStatus(422);
        $this->withToken($t)->getJson('/v1/prices/history')->assertStatus(422);
    }
}
