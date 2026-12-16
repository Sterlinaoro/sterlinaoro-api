<?php

namespace Tests\Feature;

use App\Alerts\ThresholdChecker;
use App\Models\Price;
use ArrayObject;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PriceImportTest extends TestCase
{
    use RefreshDatabase;

    private const URL = 'https://wp.test/wp-json/gold-prices/v1/latest/eur';

    protected function setUp(): void
    {
        parent::setUp();
        config(['sterlinaoro.wp_base_url' => 'https://wp.test']);
        // 18:00 UTC = 19:00 a Roma: gli orari delle risposte (ora locale di WordPress) sono nel passato.
        $this->travelTo(CarbonImmutable::parse('2026-11-28 18:00:00', 'UTC'));
    }

    private function ok(string $time = '2026-11-28 14:41:07', string $eur = '3341.72'): array
    {
        return ['success' => true, 'results' => ['time' => $time, 'eur' => $eur, 'eur_usd' => 1.0934]];
    }

    private function importAt(string $time): ?string
    {
        Http::fake([self::URL.'*' => Http::response($this->ok($time))]);
        $this->artisan('prices:import')->assertSuccessful();

        return Price::first()?->recorded_at->utc()->format('Y-m-d H:i:s');
    }

    public function test_imports_new_price(): void
    {
        Http::fake([self::URL.'*' => Http::response($this->ok())]);

        $this->artisan('prices:import')->assertSuccessful();

        $this->assertSame(1, Price::count());
        $row = Price::first();
        $this->assertEqualsWithDelta(107.4387, (float) $row->eur_g, 0.0001);
        $this->assertEqualsWithDelta(3341.72, (float) $row->eur_oz, 0.0001);
        // 14:41:07 ora di Roma (CET, UTC+1) = 13:41:07 UTC
        $this->assertSame('2026-11-28 13:41:07', $row->recorded_at->utc()->format('Y-m-d H:i:s'));
    }

    public function test_wordpress_local_time_is_converted_to_utc_in_winter(): void
    {
        $this->assertSame('2026-11-28 16:53:07', $this->importAt('2026-11-28 17:53:07'));
    }

    public function test_wordpress_local_time_is_converted_to_utc_in_summer(): void
    {
        // CEST, UTC+2
        $this->assertSame('2026-07-15 12:00:00', $this->importAt('2026-07-15 14:00:00'));
    }

    public function test_wordpress_timezone_is_configurable(): void
    {
        config(['sterlinaoro.wp_timezone' => 'UTC']);

        $this->assertSame('2026-11-28 17:53:07', $this->importAt('2026-11-28 17:53:07'));
    }

    public function test_time_up_to_five_minutes_ahead_is_accepted(): void
    {
        // 19:04 a Roma = 18:04 UTC, 4 minuti dopo "adesso" (orologi non allineati)
        $this->assertSame('2026-11-28 18:04:00', $this->importAt('2026-11-28 19:04:00'));
    }

    public function test_future_time_is_rejected_with_single_warning(): void
    {
        // 19:06 a Roma = 18:06 UTC, oltre i 5 minuti di tolleranza
        Http::fake([self::URL.'*' => Http::response($this->ok('2026-11-28 19:06:00'))]);
        Log::spy();

        $this->artisan('prices:import')->assertSuccessful();

        $this->assertSame(0, Price::count());
        Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains($m, 'prezzo non valido'))->once();
    }

    public function test_same_timestamp_not_duplicated(): void
    {
        Http::fake([self::URL.'*' => Http::response($this->ok())]);

        $this->artisan('prices:import')->assertSuccessful();
        $this->artisan('prices:import')->assertSuccessful();

        $this->assertSame(1, Price::count());
    }

    public function test_captcha_html_is_ignored(): void
    {
        Http::fake([self::URL.'*' => Http::response('<html><body>sgcaptcha</body></html>', 200, ['Content-Type' => 'text/html'])]);
        Log::spy();

        $this->artisan('prices:import')->assertSuccessful();

        $this->assertSame(0, Price::count());
        Log::shouldHaveReceived('warning')
            ->withArgs(fn ($m) => str_contains($m, 'prezzo non valido') && ! str_contains($m, 'sgcaptcha'))
            ->once();
    }

    public function test_missing_eur_is_ignored(): void
    {
        Http::fake([self::URL.'*' => Http::response(['success' => true, 'results' => ['time' => '2026-11-28 14:41:07']])]);

        $this->artisan('prices:import')->assertSuccessful();

        $this->assertSame(0, Price::count());
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function invalidPayloads(): array
    {
        $r = fn (array $over) => ['success' => true, 'results' => $over + ['time' => '2026-11-28 14:41:07', 'eur' => '3341.72']];

        return [
            'malformed time' => [$r(['time' => 'garbage'])],
            'missing time' => [['success' => true, 'results' => ['eur' => '3341.72']]],
            'success false' => [['success' => false] + $r([])],
            'eur zero' => [$r(['eur' => '0'])],
            'eur negative' => [$r(['eur' => '-5'])],
            'eur non numeric' => [$r(['eur' => 'abc'])],
            'eur infinite' => [$r(['eur' => '1e999'])],
            'time next day' => [$r(['time' => '2026-11-29 09:00:00'])],
        ];
    }

    /** @dataProvider invalidPayloads */
    #[DataProvider('invalidPayloads')]
    public function test_invalid_payload_is_ignored_with_single_warning(array $payload): void
    {
        Http::fake([self::URL.'*' => Http::response($payload)]);
        Log::spy();

        $this->artisan('prices:import')->assertSuccessful();

        $this->assertSame(0, Price::count());
        Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains($m, 'prezzo non valido'))->once();
    }

    // --- Variazione anomala: il prezzo si salva ma il controllo delle soglie salta ---

    private function fakeChecker(): ArrayObject
    {
        $calls = new ArrayObject;
        $this->app->bind(ThresholdChecker::class, fn () => new class($calls) extends ThresholdChecker
        {
            public function __construct(private ArrayObject $calls) {}

            public function run(float $eurG): int
            {
                $this->calls->append($eurG);

                return 0;
            }
        });

        return $calls;
    }

    private function captureWarnings(): ArrayObject
    {
        $logs = new ArrayObject;
        Event::listen(MessageLogged::class, function (MessageLogged $e) use ($logs) {
            if ($e->level === 'warning') {
                $logs->append($e->message);
            }
        });

        return $logs;
    }

    /** Prezzo precedente tale che il nuovo (107,4387 €/g) valga $ratio volte il precedente. */
    private function previousPrice(float $ratio): void
    {
        $eurG = 3341.72 / 31.1035 / $ratio;
        Price::create(['recorded_at' => '2026-11-28 13:00:00', 'eur_oz' => $eurG * 31.1035, 'eur_g' => $eurG]);
    }

    public function test_jump_above_10_percent_stores_price_but_skips_threshold_check(): void
    {
        $calls = $this->fakeChecker();
        $logs = $this->captureWarnings();
        $this->previousPrice(1.11);
        Http::fake([self::URL.'*' => Http::response($this->ok())]);

        $this->artisan('prices:import')->assertSuccessful();

        $this->assertSame(2, Price::count());
        $this->assertCount(0, $calls);
        $this->assertContains('variazione anomala del prezzo: controllo soglie saltato', $logs->getArrayCopy());
    }

    public function test_drop_above_10_percent_skips_threshold_check(): void
    {
        $calls = $this->fakeChecker();
        $this->previousPrice(0.89);
        Http::fake([self::URL.'*' => Http::response($this->ok())]);

        $this->artisan('prices:import')->assertSuccessful();

        $this->assertSame(2, Price::count());
        $this->assertCount(0, $calls);
    }

    public function test_change_below_10_percent_runs_threshold_check(): void
    {
        $calls = $this->fakeChecker();
        $logs = $this->captureWarnings();
        $this->previousPrice(1.09);
        Http::fake([self::URL.'*' => Http::response($this->ok())]);

        $this->artisan('prices:import')->assertSuccessful();

        $this->assertCount(1, $calls);
        $this->assertEqualsWithDelta(107.4387, $calls[0], 0.0001);
        $this->assertNotContains('variazione anomala del prezzo: controllo soglie saltato', $logs->getArrayCopy());
    }

    public function test_first_price_ever_runs_threshold_check(): void
    {
        $calls = $this->fakeChecker();
        Http::fake([self::URL.'*' => Http::response($this->ok())]);

        $this->artisan('prices:import')->assertSuccessful();

        $this->assertCount(1, $calls);
    }
}
