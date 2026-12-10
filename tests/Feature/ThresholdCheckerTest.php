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
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ThresholdCheckerTest extends TestCase
{
    use RefreshDatabase;

    private const EXPO = 'https://exp.host/--/api/v2/push/send';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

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

    public function test_ticket_count_mismatch_falls_back_to_single_sends(): void
    {
        // Risposta con un biglietto per due messaggi: blocco rifiutato, si rinvia un messaggio alla volta.
        Http::fake([self::EXPO => Http::response(['data' => $this->oks(1)])]);
        $this->many(2);

        $this->assertSame(2, $this->run_(111.00));
        $this->assertSame(0, Threshold::where('active', true)->count());
        Http::assertSentCount(3);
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

    /** Expo rifiuta (400) ogni richiesta che contiene il token estraneo; accetta le altre. */
    private function fakeExpoRejectingForeign(?ArrayObject $sizes = null): void
    {
        Http::fake([self::EXPO => function (Request $req) use ($sizes) {
            $to = array_column($req->data(), 'to');
            $sizes?->append(count($to));

            return in_array('ExponentPushToken[foreign]', $to, true)
                ? Http::response(['errors' => [['code' => 'PUSH_TOO_MANY_EXPERIENCE_IDS', 'message' => 'x',
                    'details' => ['@other/app' => ['ExponentPushToken[foreign]']]]]], 400)
                : Http::response(['data' => array_map(fn () => ['status' => 'ok', 'id' => 't'], $to)]);
        }]);
    }

    public function test_foreign_token_does_not_block_other_alerts(): void
    {
        $this->fakeExpoRejectingForeign();
        $victim = $this->installation('ExponentPushToken[victim]');
        $vt = $this->threshold($victim, 'max', '110.00');
        $attacker = $this->installation('ExponentPushToken[foreign]');
        $at = $this->threshold($attacker, 'max', '10.00');

        $this->assertSame(2, $this->run_(111.00));

        $this->assertFalse($this->reload($vt)->active);
        $this->assertNotNull($this->reload($vt)->triggered_at);
        $this->assertSame('ExponentPushToken[victim]', $victim->refresh()->push_token);
        $this->assertNull($attacker->refresh()->push_token);
        $this->assertFalse($this->reload($at)->active);
        $this->assertNotNull($this->reload($at)->triggered_at);
    }

    public function test_poisoned_first_chunk_does_not_stop_second_chunk(): void
    {
        $this->fakeExpoRejectingForeign();
        $this->many(150);
        $first = Threshold::orderBy('installation_id')->orderBy('kind')->firstOrFail();
        Installation::whereKey($first->installation_id)->update(['push_token' => 'ExponentPushToken[foreign]']);

        $this->assertSame(150, $this->run_(111.00));

        $this->assertSame(0, Threshold::where('active', true)->count());
        $this->assertNull(Installation::find($first->installation_id)->push_token);
        $this->assertSame(1, Installation::whereNull('push_token')->count());
    }

    public function test_expo_5xx_still_stops_the_run(): void
    {
        Http::fake([self::EXPO => Http::response('down', 503)]);
        $this->many(150);

        $this->assertSame(0, $this->run_(111.00));

        $this->assertSame(150, Threshold::where('active', true)->count());
        Http::assertSentCount(1);
    }

    public function test_single_send_5xx_during_fallback_stops_the_run(): void
    {
        $n = 0;
        Http::fake([self::EXPO => function (Request $req) use (&$n) {
            $n++;
            if ($n === 1) {
                return Http::response(['errors' => [['code' => 'X']]], 400); // blocco rifiutato
            }

            return $n <= 3 ? Http::response(['data' => [['status' => 'ok']]]) : Http::response('down', 503);
        }]);
        $this->many(5);

        // Expo cade a metà fallback: l'eccezione ferma l'intero blocco, le soglie restano attive.
        $this->assertSame(0, $this->run_(111.00));

        $this->assertSame(5, Threshold::where('active', true)->count());
        Http::assertSentCount(4);
    }

    public function test_fallback_logs_counts_only(): void
    {
        $logs = new ArrayObject;
        Event::listen(MessageLogged::class, fn (MessageLogged $e) => $logs->append([$e->level, $e->message, $e->context]));
        $this->fakeExpoRejectingForeign();
        $this->threshold($this->installation('ExponentPushToken[victim]'), 'max', '110.00');
        $attacker = $this->installation('ExponentPushToken[foreign]');
        $this->threshold($attacker, 'max', '10.00');

        $this->run_(111.00);

        $warnings = array_filter($logs->getArrayCopy(), fn ($l) => $l[0] === 'warning');
        $this->assertNotEmpty($warnings);
        $dump = json_encode(array_values($warnings));
        $this->assertStringNotContainsString('ExponentPushToken', $dump);
        $this->assertStringNotContainsString('foreign', $dump);
        $this->assertStringNotContainsString('PUSH_TOO_MANY', $dump);
        $this->assertStringNotContainsString('@other/app', $dump);
        $fallback = array_values(array_filter($warnings, fn ($l) => isset($l[2]['dimensione'])));
        $this->assertCount(1, $fallback);
        $this->assertSame(2, $fallback[0][2]['dimensione']);
        $this->assertSame(1, $fallback[0][2]['rifiutati']);
    }

    /** Corpo di errore nel formato di Expo. */
    private function expoError(string $code = 'X', array $extra = []): array
    {
        return ['errors' => [array_merge(['code' => $code, 'message' => 'x'], $extra)]];
    }

    /** Primo blocco rifiutato (400, senza details), poi le risposte dei singoli prese in ordine dalla lista. */
    private function fakeChunkRejectedThenSingles(array $singles): void
    {
        $n = 0;
        Http::fake([self::EXPO => function () use (&$n, $singles) {
            return $n++ === 0 ? Http::response($this->expoError(), 400) : ($singles[$n - 2] ?? Http::response(['data' => [['status' => 'ok']]]));
        }]);
    }

    private function assertNothingRetired(int $total): void
    {
        $this->assertSame($total, Threshold::where('active', true)->count());
        $this->assertSame(0, Installation::whereNull('push_token')->count());
        $this->assertSame(0, Threshold::whereNotNull('triggered_at')->count());
    }

    public function test_single_send_malformed_2xx_stops_the_run(): void
    {
        $this->fakeChunkRejectedThenSingles([Http::response(['data' => []], 200)]);
        $this->many(3);

        $this->assertSame(0, $this->run_(111.00));

        $this->assertNothingRetired(3);
    }

    /** Fake con la divisione per progetto: il token estraneo sta in un altro progetto. */
    private function foreignDetails(): array
    {
        return $this->expoError('PUSH_TOO_MANY_EXPERIENCE_IDS', ['details' => ['@other/app' => ['ExponentPushToken[foreign]']]]);
    }

    public function test_mixed_projects_are_split_by_details(): void
    {
        $n = 0;
        Http::fake([self::EXPO => function (Request $req) use (&$n) {
            $n++;
            $to = array_column($req->data(), 'to');
            if (count($to) === 3) {
                return Http::response($this->foreignDetails(), 400);
            }

            return Http::response(['data' => array_map(fn () => ['status' => 'ok'], $to)]);
        }]);
        $this->threshold($this->installation('ExponentPushToken[a]'), 'max', '110.00');
        $this->threshold($this->installation('ExponentPushToken[foreign]'), 'max', '110.00');
        $this->threshold($this->installation('ExponentPushToken[b]'), 'max', '110.00');

        $this->assertSame(3, $this->run_(111.00));

        Http::assertSentCount(3); // blocco + 2 gruppi, nessun invio singolo
        $this->assertSame(0, Threshold::where('active', true)->count());
        $this->assertSame(0, Installation::whereNull('push_token')->count());
    }

    public static function authStatuses(): array
    {
        return [[401], [403]];
    }

    #[DataProvider('authStatuses')]
    public function test_misconfigured_credentials_clear_nothing(int $status): void
    {
        $logs = new ArrayObject;
        Event::listen(MessageLogged::class, fn (MessageLogged $e) => $logs->append([$e->level, $e->context]));
        Http::fake([self::EXPO => Http::response($this->expoError('UNAUTHORIZED'), $status)]);
        $this->many(150);

        $this->assertSame(0, $this->run_(111.00));

        Http::assertSentCount(2); // una richiesta per blocco
        $this->assertNothingRetired(150);
        $withCount = array_values(array_filter($logs->getArrayCopy(), fn ($l) => $l[0] === 'warning' && isset($l[1]['non_inviati'])));
        // ThresholdChecker chiama send() una volta per blocco: un riepilogo per chiamata.
        $this->assertCount(2, $withCount);
        $this->assertSame(150, $withCount[0][1]['non_inviati'] + $withCount[1][1]['non_inviati']);
        $this->assertStringNotContainsString('ExponentPushToken', json_encode($withCount));
    }

    public function test_all_foreign_chunk_does_not_block_next_chunk(): void
    {
        Http::fake([self::EXPO => Http::sequence()
            ->push($this->expoError('UNAUTHORIZED'), 401)
            ->push(['data' => $this->oks(50)])]);
        $this->many(150);
        $order = Threshold::orderBy('installation_id')->orderBy('kind')->pluck('installation_id')->all();

        $this->assertSame(50, $this->run_(111.00));

        Http::assertSentCount(2);
        $this->assertSame(100, Threshold::where('active', true)->count());
        $this->assertTrue(Threshold::whereIn('installation_id', array_slice($order, 0, 100))->where('active', true)->count() === 100);
        $this->assertSame(0, Installation::whereNull('push_token')->count());
        $this->assertSame(50, Threshold::whereIn('installation_id', array_slice($order, 100))->where('active', false)->whereNotNull('triggered_at')->count());
    }

    private function mixedThree(): array
    {
        $a = $this->installation('ExponentPushToken[a]');
        $f = $this->installation('ExponentPushToken[foreign]');
        $b = $this->installation('ExponentPushToken[b]');
        foreach ([$a, $f, $b] as $i) {
            $this->threshold($i, 'max', '110.00');
        }

        return [$a, $f, $b];
    }

    public function test_foreign_group_rejected_when_our_group_delivered(): void
    {
        Http::fake([self::EXPO => function (Request $req) {
            $to = array_column($req->data(), 'to');
            if (count($to) > 1 && in_array('ExponentPushToken[foreign]', $to, true)) {
                return Http::response($this->foreignDetails(), 400);
            }

            return in_array('ExponentPushToken[foreign]', $to, true)
                ? Http::response($this->expoError('UNAUTHORIZED'), 401)
                : Http::response(['data' => array_map(fn () => ['status' => 'ok'], $to)]);
        }]);
        [$a, $f, $b] = $this->mixedThree();

        $this->assertSame(3, $this->run_(111.00));

        $this->assertNull($f->refresh()->push_token);
        $this->assertSame('ExponentPushToken[a]', $a->refresh()->push_token);
        $this->assertSame('ExponentPushToken[b]', $b->refresh()->push_token);
        $this->assertSame(0, Threshold::where('active', true)->count());
    }

    public function test_split_with_all_groups_unauthorized_clears_nothing(): void
    {
        Http::fake([self::EXPO => function (Request $req) {
            return count($req->data()) > 1
                ? Http::response($this->foreignDetails(), 400)
                : Http::response($this->expoError('UNAUTHORIZED'), 401);
        }]);
        $this->mixedThree();

        $this->assertSame(0, $this->run_(111.00));

        $this->assertNothingRetired(3);
    }

    public function test_single_403_rejected_only_with_evidence(): void
    {
        // Caso A: un singolo ok e uno 403 (corpo Expo): solo il 403 viene azzerato.
        $this->fakeChunkRejectedThenSingles([Http::response($this->expoError('FORBIDDEN'), 403)]);
        $this->many(3);

        $this->assertSame(3, $this->run_(111.00));

        $this->assertSame(1, Installation::whereNull('push_token')->count());
        $this->assertSame(0, Threshold::where('active', true)->count());
    }

    public function test_single_403_without_evidence_clears_nothing(): void
    {
        // Caso B: tutti i singoli 403: nessuna prova che i messaggi siano il problema.
        $forbidden = Http::response($this->expoError('FORBIDDEN'), 403);
        $this->fakeChunkRejectedThenSingles([$forbidden, $forbidden, $forbidden]);
        $this->many(3);

        $this->assertSame(0, $this->run_(111.00));

        $this->assertNothingRetired(3);
    }

    public function test_non_expo_401_stops_the_run(): void
    {
        $this->fakeChunkRejectedThenSingles([Http::response('<html>Unauthorized</html>', 401)]);
        $this->many(3);

        $this->assertSame(0, $this->run_(111.00));

        $this->assertNothingRetired(3);
    }

    public function test_ticket_order_is_preserved_across_groups(): void
    {
        Http::fake([self::EXPO => function (Request $req) {
            $to = array_column($req->data(), 'to');
            if (count($to) === 3) {
                return Http::response($this->foreignDetails(), 400);
            }

            return in_array('ExponentPushToken[foreign]', $to, true)
                ? Http::response($this->expoError('UNAUTHORIZED'), 401)
                : Http::response(['data' => array_map(fn () => ['status' => 'ok'], $to)]);
        }]);
        [$a, $f, $b] = $this->mixedThree();

        $this->run_(111.00);

        $this->assertSame('ExponentPushToken[a]', $a->refresh()->push_token);
        $this->assertSame('ExponentPushToken[b]', $b->refresh()->push_token);
        $this->assertNull($f->refresh()->push_token);
        $this->assertSame(0, Threshold::where('active', true)->count());
    }

    public function test_non_expo_error_body_stops_the_run(): void
    {
        $this->fakeChunkRejectedThenSingles([Http::response('<html>Forbidden</html>', 403)]);
        $this->many(3);

        $this->assertSame(0, $this->run_(111.00));

        $this->assertNothingRetired(3);
    }

    public function test_poisoned_chunk_cost_is_bounded(): void
    {
        $this->fakeExpoRejectingForeignWithDetails();
        $this->many(100);
        $first = Threshold::orderBy('installation_id')->orderBy('kind')->firstOrFail();
        Installation::whereKey($first->installation_id)->update(['push_token' => 'ExponentPushToken[foreign]']);

        $this->assertSame(100, $this->run_(111.00));

        $this->assertLessThanOrEqual(3, count(Http::recorded()));
        $this->assertSame(0, Threshold::where('active', true)->count());
    }

    private function fakeExpoRejectingForeignWithDetails(): void
    {
        Http::fake([self::EXPO => function (Request $req) {
            $to = array_column($req->data(), 'to');

            return in_array('ExponentPushToken[foreign]', $to, true) && count($to) > 1
                ? Http::response($this->foreignDetails(), 400)
                : (in_array('ExponentPushToken[foreign]', $to, true)
                    ? Http::response($this->expoError('PUSH_TOO_MANY_EXPERIENCE_IDS'), 400)
                    : Http::response(['data' => array_map(fn () => ['status' => 'ok'], $to)]));
        }]);
    }

    public function test_reject_without_evidence_keeps_tokens(): void
    {
        // Nostro errore sistematico: ogni singolo risponde 400 con corpo Expo e nel giro non c'e' nessun ok.
        $bad = Http::response($this->expoError('INVALID_PAYLOAD'), 400);
        $this->fakeChunkRejectedThenSingles([$bad, $bad, $bad]);
        $this->many(3);
        $logs = new ArrayObject;
        Event::listen(MessageLogged::class, fn (MessageLogged $e) => $logs->append([$e->level, $e->message, $e->context]));

        $this->assertSame(0, $this->run_(111.00));

        $this->assertNothingRetired(3);
        Http::assertSentCount(4);
        // Il riepilogo di Expo Push: tutti i messaggi non inviati, nessuno rifiutato (nessuna prova).
        $riepiloghi = array_values(array_filter($logs->getArrayCopy(), fn ($l) => $l[0] === 'warning' && isset($l[2]['non_inviati'])));
        $this->assertCount(1, $riepiloghi);
        $this->assertSame(3, $riepiloghi[0][2]['non_inviati']);
        $this->assertSame(0, $riepiloghi[0][2]['rifiutati']);
    }

    public function test_reject_without_evidence_on_a_single_message_keeps_the_token(): void
    {
        Http::fake([self::EXPO => Http::response($this->expoError('GONE'), 404)]);
        $this->many(1);

        $this->assertSame(0, $this->run_(111.00));

        $this->assertNothingRetired(1);
    }

    public static function rejectOrders(): array
    {
        return ['rifiutato, ok' => [0], 'ok, rifiutato' => [1]];
    }

    #[DataProvider('rejectOrders')]
    public function test_reject_with_evidence_retires_only_the_rejected(int $rejectedAt): void
    {
        $ok = Http::response(['data' => [['status' => 'ok']]]);
        $bad = Http::response($this->expoError('X'), 400);
        $this->fakeChunkRejectedThenSingles($rejectedAt === 0 ? [$bad, $ok] : [$ok, $bad]);
        $list = $this->many(2);
        // I messaggi partono nell'ordine delle chiavi delle installazioni (id non sequenziali).
        usort($list, fn (Installation $a, Installation $b) => strcmp((string) $a->getKey(), (string) $b->getKey()));

        $this->assertSame(2, $this->run_(111.00));

        $this->assertNull($list[$rejectedAt]->refresh()->push_token);
        $this->assertNotNull($list[1 - $rejectedAt]->refresh()->push_token);
        $this->assertSame(0, Threshold::where('active', true)->count());
    }
}
