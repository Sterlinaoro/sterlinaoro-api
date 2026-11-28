<?php

namespace Tests\Feature;

use App\Alerts\ThresholdChecker;
use ArrayObject;
use App\Models\Installation;
use App\Models\Threshold;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ThresholdCheckerTest extends TestCase
{
    use RefreshDatabase;

    private const EXPO = 'https://exp.host/--/api/v2/push/send';

    private function installation(?string $token = 'ExponentPushToken[abc]'): Installation
    {
        return Installation::create(['secret_hash' => hash('sha256', 's'), 'push_token' => $token, 'platform' => 'ios']);
    }

    private function threshold(Installation $i, string $kind, string $price): Threshold
    {
        return Threshold::create(['installation_id' => $i->id, 'kind' => $kind, 'price_eur_g' => $price, 'active' => true]);
    }

    private function run_(float $price): int
    {
        return app(ThresholdChecker::class)->run($price);
    }

    public function test_max_triggers_when_price_reaches_it(): void
    {
        Http::fake([self::EXPO => Http::response(['data' => [['status' => 'ok', 'id' => 'x']]])]);
        $i = $this->installation();
        $t = $this->threshold($i, 'max', '110.00');

        $this->assertSame(1, $this->run_(110.00));

        Http::assertSent(function (Request $r) {
            $m = $r->data()[0];

            return $r->hasHeader('Accept', 'application/json')
                && $m['to'] === 'ExponentPushToken[abc]'
                && $m['title'] === 'SterlinaOro'
                && $m['body'] === 'Il tuo oro ha raggiunto la soglia massima che hai impostato. Apri l\'app per vedere il valore.'
                && $m['data'] === ['tipo' => 'soglia', 'soglia' => 'max']
                && $m['sound'] === 'default' && $m['priority'] === 'high' && $m['channelId'] === 'avvisi';
        });
        $t->refresh();
        $this->assertFalse($t->active);
        $this->assertNotNull($t->triggered_at);
    }

    public function test_min_triggers_when_price_falls_to_it(): void
    {
        Http::fake([self::EXPO => Http::response(['data' => [['status' => 'ok']]])]);
        $i = $this->installation();
        $t = $this->threshold($i, 'min', '100.00');

        $this->assertSame(1, $this->run_(100.00));

        Http::assertSent(fn (Request $r) => $r->data()[0]['body'] === 'Il tuo oro è sceso sotto la soglia minima che hai impostato. Apri l\'app per vedere il valore.'
            && $r->data()[0]['data']['soglia'] === 'min');
        $this->assertFalse($t->refresh()->active);
    }

    public function test_price_between_thresholds_sends_nothing(): void
    {
        Http::fake();
        $i = $this->installation();
        $min = $this->threshold($i, 'min', '100.00');
        $max = $this->threshold($i, 'max', '110.00');

        $this->assertSame(0, $this->run_(105.00));

        Http::assertNothingSent();
        $this->assertTrue($min->refresh()->active);
        $this->assertTrue($max->refresh()->active);
    }

    public function test_triggered_threshold_is_not_sent_twice(): void
    {
        Http::fake([self::EXPO => Http::response(['data' => [['status' => 'ok']]])]);
        $i = $this->installation();
        $this->threshold($i, 'max', '110.00');

        $this->assertSame(1, $this->run_(111.00));
        $this->assertSame(0, $this->run_(112.00));

        Http::assertSentCount(1);
    }

    public function test_expo_down_keeps_threshold_active(): void
    {
        Http::fake([self::EXPO => Http::response('down', 503)]);
        $i = $this->installation();
        $t = $this->threshold($i, 'max', '110.00');

        $this->assertSame(0, $this->run_(111.00));

        $t->refresh();
        $this->assertTrue($t->active);
        $this->assertNull($t->triggered_at);
    }

    public function test_device_not_registered_clears_token_and_marks_triggered(): void
    {
        Http::fake([self::EXPO => Http::response(['data' => [['status' => 'error', 'message' => 'x', 'details' => ['error' => 'DeviceNotRegistered']]]])]);
        $i = $this->installation();
        $t = $this->threshold($i, 'max', '110.00');

        $this->assertSame(1, $this->run_(111.00));

        $this->assertNull($i->refresh()->push_token);
        $this->assertFalse($t->refresh()->active);
        $this->assertNotNull($t->triggered_at);
    }

    public function test_other_error_keeps_threshold_active(): void
    {
        Http::fake([self::EXPO => Http::response(['data' => [['status' => 'error', 'details' => ['error' => 'MessageRateExceeded']]]])]);
        $i = $this->installation();
        $t = $this->threshold($i, 'max', '110.00');

        $this->assertSame(0, $this->run_(111.00));

        $this->assertTrue($t->refresh()->active);
        $this->assertNotNull($i->refresh()->push_token);
    }

    public function test_installation_without_token_marks_triggered_without_sending(): void
    {
        Http::fake();
        $i = $this->installation(null);
        $t = $this->threshold($i, 'max', '110.00');

        $this->assertSame(1, $this->run_(111.00));

        Http::assertNothingSent();
        $this->assertFalse($t->refresh()->active);
        $this->assertNotNull($t->triggered_at);
    }

    public function test_import_runs_threshold_check_only_for_new_price(): void
    {
        config(['sterlinaoro.wp_base_url' => 'https://wp.test']);
        Http::fake(['wp.test/*' => Http::response(['success' => true, 'results' => ['time' => '2026-11-28 14:41:07', 'eur' => '3341.72', 'eur_usd' => 1.0934]])]);
        $calls = new ArrayObject();
        $this->app->bind(ThresholdChecker::class, fn () => new class($calls) extends ThresholdChecker {
            public function __construct(private ArrayObject $calls) {}

            public function run(float $eurG): int
            {
                $this->calls->append($eurG);

                return 0;
            }
        });

        $this->artisan('prices:import')->assertSuccessful();
        $this->artisan('prices:import')->assertSuccessful();

        $this->assertCount(1, $calls);
        $this->assertEqualsWithDelta(107.4387, $calls[0], 0.0001);
    }
}
