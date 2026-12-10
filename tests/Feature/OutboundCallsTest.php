<?php

namespace Tests\Feature;

use App\Models\User;
use App\Push\ExpoPushClient;
use App\Push\PushUnavailableException;
use App\Zoho\ZohoLeadClient;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Chiamate in uscita: niente reindirizzamenti (S17), cache negativa e limite per utente (S10). */
class OutboundCallsTest extends TestCase
{
    use RefreshDatabase;

    private const CATALOG = 'https://wp.test/wp-json/sto-app/v1/catalogo';

    protected function setUp(): void
    {
        parent::setUp();
        config(['sterlinaoro.wp_base_url' => 'https://wp.test', 'sterlinaoro.wp_catalog_key' => 'chiave-test',
            'sterlinaoro.zoho.client_id' => 'cid', 'sterlinaoro.zoho.client_secret' => 'sec',
            'sterlinaoro.zoho.refresh_token' => 'rt']);
        Cache::flush();
    }

    private function token(?User $user = null): string
    {
        return ($user ?? User::factory()->create())->createToken('app')->plainTextToken;
    }

    private function catalog(): array
    {
        return ['versione' => 'v1', 'monete' => [[
            'pkey' => 'sterlina_nc', 'nome' => 'Sterlina', 'fino_g' => 7.3224,
        ]]];
    }

    public static function redirects(): array
    {
        return [[301], [302]];
    }

    private function redirectTo(int $status): PromiseInterface
    {
        return Http::response('', $status, ['Location' => 'http://evil.test/x']);
    }

    private function assertNothingSentToEvil(): void
    {
        Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'evil.test'));
    }

    #[DataProvider('redirects')]
    public function test_catalog_redirect_is_not_followed_and_uses_fallback(int $status): void
    {
        Cache::forever('catalogo.ultimo', $this->catalog());
        Http::fake([self::CATALOG => $this->redirectTo($status), '*' => Http::response('x')]);

        $this->withToken($this->token())->getJson('/v1/catalog')->assertOk()->assertExactJson($this->catalog());

        $this->assertNothingSentToEvil();
    }

    #[DataProvider('redirects')]
    public function test_price_history_redirect_is_not_followed(int $status): void
    {
        Http::fake(['wp.test/*' => $this->redirectTo($status), '*' => Http::response('x')]);

        $this->withToken($this->token())->getJson('/v1/prices/history?period=1w')
            ->assertStatus(503)->assertExactJson(['error' => 'storico_non_disponibile']);

        $this->assertNothingSentToEvil();
    }

    #[DataProvider('redirects')]
    public function test_zoho_token_redirect_is_not_followed_and_is_an_error(int $status): void
    {
        Http::fake(['accounts.zoho.eu/*' => $this->redirectTo($status), '*' => Http::response('x')]);

        $this->assertNull(app(ZohoLeadClient::class)->createLead(['Last_Name' => 'x']));

        $this->assertNothingSentToEvil();
        Http::assertSentCount(1);
    }

    #[DataProvider('redirects')]
    public function test_zoho_crm_redirect_is_not_followed_and_is_an_error(int $status): void
    {
        Http::fake([
            'accounts.zoho.eu/*' => Http::response(['access_token' => 'tok']),
            'www.zohoapis.eu/*' => $this->redirectTo($status),
            '*' => Http::response('x'),
        ]);

        $this->assertNull(app(ZohoLeadClient::class)->createLead(['Last_Name' => 'x']));

        $this->assertNothingSentToEvil();
    }

    #[DataProvider('redirects')]
    public function test_expo_redirect_is_not_followed_and_is_unavailable(int $status): void
    {
        Http::fake(['exp.host/*' => $this->redirectTo($status), '*' => Http::response('x')]);

        try {
            app(ExpoPushClient::class)->send([['to' => 'ExponentPushToken[a]']]);
            $this->fail('Attesa PushUnavailableException');
        } catch (PushUnavailableException) {
            $this->assertNothingSentToEvil();
        }
    }

    public function test_catalog_failure_is_cached_for_60_seconds(): void
    {
        Cache::forever('catalogo.ultimo', $this->catalog());
        Http::fake([self::CATALOG => Http::failedConnection('timeout')]);
        $t = $this->token();

        $this->withToken($t)->getJson('/v1/catalog')->assertOk()->assertExactJson($this->catalog());
        $this->withToken($t)->getJson('/v1/catalog')->assertOk()->assertExactJson($this->catalog());

        Http::assertSentCount(1);

        $this->travel(61)->seconds();
        $this->withToken($t)->getJson('/v1/catalog')->assertOk();

        Http::assertSentCount(2);
    }

    public function test_catalog_5xx_is_cached_for_60_seconds(): void
    {
        Cache::forever('catalogo.ultimo', $this->catalog());
        Http::fake([self::CATALOG => Http::response('down', 503)]);
        $t = $this->token();

        $this->withToken($t)->getJson('/v1/catalog')->assertOk();
        $this->withToken($t)->getJson('/v1/catalog')->assertOk();

        Http::assertSentCount(1);
    }

    public function test_catalog_success_is_not_negative_cached(): void
    {
        Http::fakeSequence(self::CATALOG)->push($this->catalog())->push('boom', 500);
        $t = $this->token();

        $this->withToken($t)->getJson('/v1/catalog')->assertOk();
        Cache::forget('catalogo.attuale');
        $this->withToken($t)->getJson('/v1/catalog')->assertOk();

        Http::assertSentCount(2);
    }

    public function test_price_history_failure_is_cached_for_60_seconds(): void
    {
        Http::fake(['wp.test/*' => Http::failedConnection('timeout')]);
        $t = $this->token();

        $this->withToken($t)->getJson('/v1/prices/history?period=24h')->assertStatus(503);
        $this->withToken($t)->getJson('/v1/prices/history?period=24h')->assertStatus(503);

        Http::assertSentCount(1);

        $this->travel(61)->seconds();
        $this->withToken($t)->getJson('/v1/prices/history?period=24h')->assertStatus(503);

        Http::assertSentCount(2);
    }

    public function test_catalog_and_history_negative_caches_are_independent(): void
    {
        Cache::forever('catalogo.ultimo', $this->catalog());
        Http::fake(['wp.test/*' => Http::response('down', 502)]);
        $t = $this->token();

        $this->withToken($t)->getJson('/v1/catalog')->assertOk();
        $this->withToken($t)->getJson('/v1/prices/history?period=24h')->assertStatus(503);

        Http::assertSentCount(2);
    }

    public function test_account_routes_are_limited_to_60_per_minute_per_user(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $t = $this->token($user);

        for ($i = 0; $i < 60; $i++) {
            $this->withToken($t)->getJson('/v1/account')->assertOk();
        }
        $this->withToken($t)->getJson('/v1/account')->assertStatus(429);

        $this->app['auth']->forgetGuards(); // il guard di Sanctum ricorda l'utente della richiesta precedente
        $this->withToken($this->token($other))->getJson('/v1/account')->assertOk();
    }
}
