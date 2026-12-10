<?php

namespace Tests\Unit;

use App\Providers\AppServiceProvider;
use RuntimeException;
use Tests\TestCase;

/** S8: in produzione il servizio non parte con debug acceso, URL non https o token Expo vuoto. */
class ProductionConfigGuardTest extends TestCase
{
    private function bootProduction(array $override = []): void
    {
        $this->app['env'] = 'production';
        config(array_merge([
            'mail.default' => 'smtp',
            'app.debug' => false,
            'sterlinaoro.wp_base_url' => 'https://www.example.test',
            'sterlinaoro.zoho.accounts_url' => 'https://accounts.zoho.eu',
            'sterlinaoro.zoho.api_domain' => 'https://www.zohoapis.eu',
            'sterlinaoro.expo_access_token' => 'x',
        ], $override));

        (new AppServiceProvider($this->app))->boot();
    }

    /**
     * L'avvio deve fermarsi con un RuntimeException che nomina la variabile. Si cattura l'eccezione e si asserisce DOPO il
     * blocco: un `fail()` dentro il `try` verrebbe preso dal `catch` (in PHPUnit e' una RuntimeException) e il test passerebbe.
     */
    private function assertRefused(array $override, string $variabile, string $contesto): void
    {
        $eccezione = null;
        try {
            $this->bootProduction($override);
        } catch (RuntimeException $e) {
            $eccezione = $e;
        }

        $this->assertNotNull($eccezione, "{$contesto}: l'avvio doveva essere rifiutato.");
        $this->assertStringContainsString($variabile, $eccezione->getMessage(), $contesto);
    }

    public function test_correct_configuration_is_accepted(): void
    {
        $this->bootProduction();
        $this->assertFalse(config('app.debug'));
    }

    public function test_debug_in_production_is_refused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('APP_DEBUG');
        $this->bootProduction(['app.debug' => true]);
    }

    public function test_non_https_urls_are_refused(): void
    {
        foreach ([
            'sterlinaoro.wp_base_url' => 'STO_WP_BASE_URL',
            'sterlinaoro.zoho.accounts_url' => 'STO_ZOHO_ACCOUNTS_URL',
            'sterlinaoro.zoho.api_domain' => 'STO_ZOHO_API_DOMAIN',
        ] as $chiave => $variabile) {
            foreach (['http://x', '', null] as $valore) {
                $this->assertRefused([$chiave => $valore], $variabile, "{$chiave} = ".var_export($valore, true));
            }
        }
    }

    public function test_empty_expo_token_is_refused(): void
    {
        foreach ([null, ''] as $valore) {
            $this->assertRefused(['sterlinaoro.expo_access_token' => $valore], 'STO_EXPO_ACCESS_TOKEN', 'token Expo '.var_export($valore, true));
        }
    }

    public function test_min_app_version_must_be_empty_or_numeric_x_y_z(): void
    {
        foreach ([null, '', '1.1.0', '10.20.300'] as $valore) {
            $this->bootProduction(['sterlinaoro.min_app_version' => $valore]);
        }
        $this->assertTrue(true);

        foreach (['v1.1.0', '1.1', '1.1.0-beta', '1.1.0 ', "1.1.0\n", '1.1.x'] as $valore) {
            $this->assertRefused(['sterlinaoro.min_app_version' => $valore], 'STO_MIN_APP_VERSION', 'STO_MIN_APP_VERSION = '.var_export($valore, true));
        }
    }

    public function test_outside_production_nothing_is_checked(): void
    {
        $this->app['env'] = 'local';
        config(['app.debug' => true, 'sterlinaoro.wp_base_url' => 'http://x', 'sterlinaoro.expo_access_token' => null]);

        (new AppServiceProvider($this->app))->boot();

        $this->assertTrue(config('app.debug'));
    }
}
