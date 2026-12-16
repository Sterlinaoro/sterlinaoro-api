<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CatalogTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://wp.test/wp-json/sto-app/v1/catalogo';

    protected function setUp(): void
    {
        parent::setUp();
        config(['sterlinaoro.wp_base_url' => 'https://wp.test', 'sterlinaoro.wp_catalog_key' => 'chiave-test']);
        Cache::flush();
    }

    private function token(): string
    {
        return User::factory()->create()->createToken('app')->plainTextToken;
    }

    private function payload(string $versione = 'abc123'): array
    {
        return [
            'versione' => $versione,
            'monete' => [[
                'pkey' => 'sterlina_nc', 'nome' => 'Sterlina Nuovo Conio', 'peso_g' => 7.988,
                'titolo_millesimi' => 916.667, 'fino_g' => 7.3224, 'img_url' => 'https://wp.test/a.png', 'ordine' => 5,
            ]],
        ];
    }

    public function test_catalog_proxies_with_key_header(): void
    {
        Http::fake([self::URL.'*' => Http::response($this->payload())]);

        $this->withToken($this->token())->getJson('/v1/catalog')
            ->assertOk()->assertExactJson($this->payload());

        Http::assertSent(fn (Request $r) => explode('?', $r->url(), 2)[0] === self::URL
            && $r->header('X-STO-App-Key') === ['chiave-test']);
    }

    public function test_second_request_uses_cache(): void
    {
        Http::fake([self::URL.'*' => Http::response($this->payload())]);
        $t = $this->token();

        $this->withToken($t)->getJson('/v1/catalog')->assertOk();
        $this->withToken($t)->getJson('/v1/catalog')->assertOk()->assertExactJson($this->payload());

        Http::assertSentCount(1);
    }

    public function test_serves_last_good_copy_when_wordpress_fails(): void
    {
        Http::fakeSequence(self::URL.'*')
            ->push($this->payload('v1'))
            ->push('boom', 500);
        $t = $this->token();
        $this->withToken($t)->getJson('/v1/catalog')->assertOk();
        $this->assertSame($this->payload('v1'), Cache::get('catalogo.ultimo'));

        Cache::forget('catalogo.attuale');

        $this->withToken($t)->getJson('/v1/catalog')->assertOk()->assertExactJson($this->payload('v1'));

        Http::assertSentCount(2);
        $this->assertSame($this->payload('v1'), Cache::get('catalogo.ultimo'));
    }

    public function test_invalid_response_keeps_stale_copy_untouched(): void
    {
        Cache::forever('catalogo.ultimo', $this->payload('v1'));
        $bad = $this->payload('v2');
        $bad['monete'][0]['fino_g'] = 0;
        Http::fake([self::URL.'*' => Http::response($bad)]);

        $this->withToken($this->token())->getJson('/v1/catalog')
            ->assertOk()->assertExactJson($this->payload('v1'));

        Http::assertSentCount(1);
        $this->assertSame($this->payload('v1'), Cache::get('catalogo.ultimo'));
        $this->assertNull(Cache::get('catalogo.attuale'));
    }

    public function test_invalid_shape_is_failure(): void
    {
        $bad = $this->payload();
        $bad['monete'][0]['fino_g'] = 0;
        Http::fake([self::URL.'*' => Http::response($bad)]);

        $this->withToken($this->token())->getJson('/v1/catalog')
            ->assertStatus(503)->assertExactJson(['error' => 'catalogo_non_disponibile']);
        $this->assertNull(Cache::get('catalogo.ultimo'));
    }

    public function test_503_when_never_loaded(): void
    {
        Http::fake([self::URL.'*' => Http::response(['error' => 'chiave_non_valida'], 401)]);

        $this->withToken($this->token())->getJson('/v1/catalog')
            ->assertStatus(503)->assertExactJson(['error' => 'catalogo_non_disponibile']);
    }

    public function test_empty_key_does_not_call_wordpress(): void
    {
        config(['sterlinaoro.wp_catalog_key' => '']);
        Http::fake();

        $this->withToken($this->token())->getJson('/v1/catalog')->assertStatus(503);

        Http::assertNothingSent();
    }

    public function test_requires_account_token(): void
    {
        $r = $this->postJson('/v1/installations', ['platform' => 'ios'])->assertCreated();
        $cred = ['Authorization' => 'Installation '.$r->json('installation_id').':'.$r->json('segreto')];

        $this->getJson('/v1/catalog')->assertStatus(401);
        $this->withHeaders($cred)->getJson('/v1/catalog')->assertStatus(401);
    }
}
