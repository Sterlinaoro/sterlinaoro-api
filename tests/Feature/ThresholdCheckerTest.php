<?php

namespace Tests\Feature;

use App\Alerts\ThresholdChecker;
use App\Models\Installation;
use App\Models\Threshold;
use ArrayObject;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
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

    /** Chiave composta: niente refresh() sull'istanza, si rilegge per installation_id + kind. */
    private function reload(Threshold $t): Threshold
    {
        return Threshold::where('installation_id', $t->installation_id)->where('kind', $t->kind)->firstOrFail();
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
        $t = $this->reload($t);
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
        $t = $this->reload($t);
        $this->assertFalse($t->active);
    }

    public function test_price_between_thresholds_sends_nothing(): void
    {
        Http::fake();
        $i = $this->installation();
        $min = $this->threshold($i, 'min', '100.00');
        $max = $this->threshold($i, 'max', '110.00');

        $this->assertSame(0, $this->run_(105.00));

        Http::assertNothingSent();
        $this->assertTrue($this->reload($min)->active);
        $this->assertTrue($this->reload($max)->active);
    }

    public function test_only_the_triggered_kind_of_the_installation_is_marked(): void
    {
        Http::fake([self::EXPO => Http::response(['data' => [['status' => 'ok']]])]);
        $i = $this->installation();
        $other = $this->installation('ExponentPushToken[def]');
        $min = $this->threshold($i, 'min', '100.00');
        $max = $this->threshold($i, 'max', '110.00');
        $otherMax = $this->threshold($other, 'max', '120.00');

        $this->assertSame(1, $this->run_(111.00));

        $this->assertFalse($this->reload($max)->active);
        $this->assertTrue($this->reload($min)->active);
        $this->assertTrue($this->reload($otherMax)->active);
    }

    public function test_threshold_changed_while_sending_stays_active(): void
    {
        $i = $this->installation();
        $t = $this->threshold($i, 'max', '110.00');
        // Durante l'invio l'utente sposta la soglia a 130 (PUT): la soglia nuova non deve risultare scattata.
        Http::fake([self::EXPO => function () use ($i) {
            Threshold::where('installation_id', $i->id)->where('kind', 'max')->update(['price_eur_g' => '130.00']);

            return Http::response(['data' => [['status' => 'ok']]]);
        }]);

        $this->run_(111.00);

        $t = $this->reload($t);
        $this->assertTrue($t->active);
        $this->assertSame('130.00', $t->price_eur_g);
        $this->assertNull($t->triggered_at);
    }

    public function test_device_not_registered_keeps_a_token_changed_while_sending(): void
    {
        $i = $this->installation();
        $this->threshold($i, 'max', '110.00');
        Http::fake([self::EXPO => function () use ($i) {
            Installation::whereKey($i->id)->update(['push_token' => 'ExponentPushToken[nuovo]']);

            return Http::response(['data' => [['status' => 'error', 'details' => ['error' => 'DeviceNotRegistered']]]]);
        }]);

        $this->run_(111.00);

        $this->assertSame('ExponentPushToken[nuovo]', $i->refresh()->push_token);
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

        $t = $this->reload($t);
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
        $t = $this->reload($t);
        $this->assertFalse($t->active);
        $this->assertNotNull($t->triggered_at);
    }

    public function test_other_error_keeps_threshold_active(): void
    {
        Http::fake([self::EXPO => Http::response(['data' => [['status' => 'error', 'details' => ['error' => 'MessageRateExceeded']]]])]);
        $i = $this->installation();
        $t = $this->threshold($i, 'max', '110.00');

        $this->assertSame(0, $this->run_(111.00));

        $this->assertTrue($this->reload($t)->active);
        $this->assertNotNull($i->refresh()->push_token);
    }

    public function test_installation_without_token_marks_triggered_without_sending(): void
    {
        Http::fake();
        $i = $this->installation(null);
        $t = $this->threshold($i, 'max', '110.00');

        $this->assertSame(1, $this->run_(111.00));

        Http::assertNothingSent();
        $t = $this->reload($t);
        $this->assertFalse($t->active);
        $this->assertNotNull($t->triggered_at);
    }

    public function test_import_runs_threshold_check_only_for_new_price(): void
    {
        config(['sterlinaoro.wp_base_url' => 'https://wp.test']);
        $this->travelTo(CarbonImmutable::parse('2026-11-28 18:00:00', 'UTC'));
        Http::fake(['wp.test/*' => Http::response(['success' => true, 'results' => ['time' => '2026-11-28 14:41:07', 'eur' => '3341.72', 'eur_usd' => 1.0934]])]);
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

        $this->artisan('prices:import')->assertSuccessful();
        $this->artisan('prices:import')->assertSuccessful();

        $this->assertCount(1, $calls);
        $this->assertEqualsWithDelta(107.4387, $calls[0], 0.0001);
    }

    /** @return array<int, Installation> */
    private function many(int $n): array
    {
        $list = [];
        for ($k = 0; $k < $n; $k++) {
            $i = Installation::create(['secret_hash' => hash('sha256', 's'), 'push_token' => 'ExponentPushToken['.$k.']', 'platform' => 'ios']);
            $this->threshold($i, 'max', '110.00');
            $list[] = $i;
        }

        return $list;
    }

    private function oks(int $n): array
    {
        return array_fill(0, $n, ['status' => 'ok']);
    }

    public function test_101_thresholds_use_two_requests_and_tickets_map_in_order(): void
    {
        $tickets = $this->oks(100);
        $tickets[56] = ['status' => 'error', 'details' => ['error' => 'DeviceNotRegistered']];
        Http::fake([self::EXPO => Http::sequence()
            ->push(['data' => $tickets])
            ->push(['data' => $this->oks(1)])]);
        $list = $this->many(101);
        // l'ordine dei messaggi segue l'ordine di lettura delle soglie (installation_id, kind)
        $order = Threshold::orderBy('installation_id')->orderBy('kind')->pluck('installation_id')->all();
        $cleared = $order[56];

        $this->assertSame(101, $this->run_(111.00));

        Http::assertSentCount(2);
        $sizes = [];
        Http::assertSent(function (Request $r) use (&$sizes) {
            $sizes[] = count($r->data());

            return true;
        });
        $this->assertSame([100, 1], $sizes);
        $this->assertSame(1, Installation::whereNull('push_token')->count());
        $this->assertNull(Installation::find($cleared)->push_token);
        $this->assertSame(0, Threshold::where('active', true)->count());
    }

    public function test_second_chunk_503_keeps_only_its_thresholds_active(): void
    {
        Http::fake([self::EXPO => Http::sequence()
            ->push(['data' => $this->oks(100)])
            ->push('down', 503)]);
        $this->many(101);

        $this->assertSame(100, $this->run_(111.00));

        $this->assertSame(1, Threshold::where('active', true)->count());
        $this->assertSame(100, Threshold::where('active', false)->whereNotNull('triggered_at')->count());
    }

    public function test_http_429_keeps_threshold_active(): void
    {
        Http::fake([self::EXPO => Http::response('slow down', 429)]);
        $this->many(1);

        $this->assertSame(0, $this->run_(111.00));
        $this->assertSame(1, Threshold::where('active', true)->count());
    }

    public function test_connection_exception_keeps_threshold_active(): void
    {
        $logs = $this->captureLogs();
        Http::fake([self::EXPO => fn () => throw new ConnectionException('boom')]);
        $this->many(1);

        $this->assertSame(0, $this->run_(111.00));
        $this->assertSame(1, Threshold::where('active', true)->count());
        $this->assertContains('Expo Push non disponibile, soglie lasciate attive', $logs->getArrayCopy());
        $this->assertNotContains('Controllo soglie interrotto', $logs->getArrayCopy());
    }

    public function test_ticket_count_mismatch_keeps_chunk_active(): void
    {
        Http::fake([self::EXPO => Http::response(['data' => $this->oks(1)])]);
        $this->many(2);

        $this->assertSame(0, $this->run_(111.00));
        $this->assertSame(2, Threshold::where('active', true)->count());
    }

    public function test_bearer_header_present_when_configured_and_absent_when_empty(): void
    {
        Http::fake([self::EXPO => Http::response(['data' => $this->oks(1)])]);
        $this->many(1);
        config(['sterlinaoro.expo_access_token' => 'secret-token']);
        $this->run_(111.00);
        Http::assertSent(fn (Request $r) => $r->hasHeader('Authorization', 'Bearer secret-token'));

        Http::fake([self::EXPO => Http::response(['data' => $this->oks(1)])]);
        Threshold::query()->update(['active' => true]);
        config(['sterlinaoro.expo_access_token' => '']);
        $this->run_(111.00);
        Http::assertSent(fn (Request $r) => ! $r->hasHeader('Authorization'));
    }

    public function test_run_never_throws_on_malformed_ticket(): void
    {
        Http::fake([self::EXPO => Http::response(['data' => ['oops']])]);
        $this->many(1);

        $this->assertSame(0, $this->run_(111.00));
        $this->assertSame(1, Threshold::where('active', true)->count());
    }

    private function captureLogs(): ArrayObject
    {
        $logs = new ArrayObject;
        Event::listen(MessageLogged::class, fn (MessageLogged $e) => $logs->append($e->message));

        return $logs;
    }

    public function test_unexpected_throwable_is_caught_by_outer_catch(): void
    {
        $logs = $this->captureLogs();
        $n = 0;
        Http::fake([self::EXPO => function () use (&$n) {
            if (++$n === 2) {
                throw new \RuntimeException('inatteso');
            }

            return Http::response(['data' => $this->oks(100)]);
        }]);
        $this->many(101);

        $this->assertSame(100, $this->run_(111.00));

        $this->assertSame(1, Threshold::where('active', true)->count());
        $this->assertSame(100, Threshold::where('active', false)->whereNotNull('triggered_at')->count());
        $this->assertContains('Controllo soglie interrotto', $logs->getArrayCopy());
    }

    public function test_one_notification_when_two_installations_set_the_same_token(): void
    {
        Http::fake([self::EXPO => Http::response(['data' => [['status' => 'ok']]])]);
        $token = 'ExponentPushToken[same]';
        $ids = [];
        foreach ([1, 2] as $n) {
            $r = $this->postJson('/v1/installations', ['platform' => 'ios'])->assertCreated();
            $h = ['Authorization' => 'Installation '.$r->json('installation_id').':'.$r->json('segreto')];
            $this->putJson('/v1/installation/push-token', ['push_token' => $token], $h)->assertNoContent();
            $this->putJson('/v1/installation/thresholds', ['min_eur_g' => null, 'max_eur_g' => 110], $h)->assertOk();
            $ids[] = $r->json('installation_id');
        }

        $this->run_(110.00);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $r) => count($r->data()) === 1 && $r->data()[0]['to'] === $token);
        $this->assertNull(Installation::find($ids[0])->getRawOriginal('push_token'));
        $this->assertSame($token, Installation::find($ids[1])->getRawOriginal('push_token'));
    }
}
