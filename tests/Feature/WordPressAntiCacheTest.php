<?php

namespace Tests\Feature;

use App\Catalog\WordPressCatalogClient;
use App\Prices\WordPressPriceClient;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * In produzione la cache di SiteGround serve gli indirizzi di WordPress senza parametri: il 16/12 l'ultimo prezzo
 * restava fermo da oltre un'ora mentre il sito ne salvava uno ogni 2 minuti. Ogni chiamata a WordPress porta quindi
 * un parametro anti-cache "_", come fa gia il JS del sito (?_=Date.now()).
 */
class WordPressAntiCacheTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['sterlinaoro.wp_base_url' => 'https://wp.test', 'sterlinaoro.wp_catalog_key' => 'chiave-test']);
        // 18:00 UTC = 19:00 a Roma: gli orari delle risposte (ora locale di WordPress) sono nel passato.
        $this->travelTo(CarbonImmutable::parse('2026-11-28 18:00:00', 'UTC'));
    }

    /** Indirizzo senza la query. */
    private function percorso(Request $r): string
    {
        return explode('?', $r->url(), 2)[0];
    }

    /** Il parametro anti-cache "_" della richiesta, stringa vuota se manca. */
    private function antiCache(Request $r): string
    {
        parse_str((string) parse_url($r->url(), PHP_URL_QUERY), $query);

        return is_string($query['_'] ?? null) ? $query['_'] : '';
    }

    public function test_latest_price_is_requested_with_the_anti_cache_parameter(): void
    {
        Http::fake(['wp.test/*' => Http::response(['success' => true, 'results' => ['time' => '2026-11-28 14:41:07', 'eur' => '3341.72']])]);

        $this->assertNotNull(app(WordPressPriceClient::class)->latest());

        Http::assertSent(fn (Request $r) => $this->percorso($r) === 'https://wp.test/wp-json/gold-prices/v1/latest/eur'
            && ctype_digit($this->antiCache($r)));
    }

    public function test_price_history_is_requested_with_the_anti_cache_parameter(): void
    {
        Http::fake(['wp.test/*' => Http::response(['success' => true, 'results' => [['2026-11-28 14:40:00', 3110.35]]])]);

        $this->assertNotEmpty(app(WordPressPriceClient::class)->history('1w'));

        Http::assertSent(fn (Request $r) => $this->percorso($r) === 'https://wp.test/wp-json/gold-prices/v1/minute/eur/1w'
            && ctype_digit($this->antiCache($r)));
    }

    public function test_catalog_is_requested_with_the_anti_cache_parameter(): void
    {
        // La risposta non conta (qui non e' un catalogo valido): si controlla solo l'indirizzo chiamato.
        Http::fake(['wp.test/*' => Http::response(['versione' => 'x'])]);

        app(WordPressCatalogClient::class)->fetch();

        Http::assertSent(fn (Request $r) => $this->percorso($r) === 'https://wp.test/wp-json/sto-app/v1/catalogo'
            && ctype_digit($this->antiCache($r)));
    }
}
