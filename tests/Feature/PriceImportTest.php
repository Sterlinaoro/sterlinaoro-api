<?php

namespace Tests\Feature;

use App\Models\Price;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class PriceImportTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://wp.test/wp-json/gold-prices/v1/latest/eur';

    protected function setUp(): void
    {
        parent::setUp();
        config(['sterlinaoro.wp_base_url' => 'https://wp.test']);
    }

    private function ok(): array
    {
        return ['success' => true, 'results' => ['time' => '2026-11-28 14:41:07', 'eur' => '3341.72', 'eur_usd' => 1.0934]];
    }

    public function test_imports_new_price(): void
    {
        Http::fake([self::URL => Http::response($this->ok())]);

        $this->artisan('prices:import')->assertSuccessful();

        $this->assertSame(1, Price::count());
        $row = Price::first();
        $this->assertEqualsWithDelta(107.4387, (float) $row->eur_g, 0.0001);
        $this->assertEqualsWithDelta(3341.72, (float) $row->eur_oz, 0.0001);
        $this->assertSame('2026-11-28 14:41:07', $row->recorded_at->utc()->format('Y-m-d H:i:s'));
    }

    public function test_same_timestamp_not_duplicated(): void
    {
        Http::fake([self::URL => Http::response($this->ok())]);

        $this->artisan('prices:import')->assertSuccessful();
        $this->artisan('prices:import')->assertSuccessful();

        $this->assertSame(1, Price::count());
    }

    public function test_captcha_html_is_ignored(): void
    {
        Http::fake([self::URL => Http::response('<html><body>sgcaptcha</body></html>', 200, ['Content-Type' => 'text/html'])]);
        Log::spy();

        $this->artisan('prices:import')->assertSuccessful();

        $this->assertSame(0, Price::count());
        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($m) => str_contains($m, 'prezzo non valido') && ! str_contains($m, 'sgcaptcha'))
            ->once();
    }

    public function test_missing_eur_is_ignored(): void
    {
        Http::fake([self::URL => Http::response(['success' => true, 'results' => ['time' => '2026-11-28 14:41:07']])]);

        $this->artisan('prices:import')->assertSuccessful();

        $this->assertSame(0, Price::count());
    }
}
