<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Spec §9 (S14), prove guidate da una tabella su tutte le rotte reali dell'API (lette dal router, non elencate a mano):
 * una rotta nuova entra nelle prove da sola, e l'elenco chiuso qui sotto obbliga a rivederle.
 */
class Spec9RoutesTest extends TestCase
{
    use RefreshDatabase;

    /** Rotte con la credenziale dell'installazione. */
    private const INSTALLAZIONE = [
        'DELETE v1/installation', 'GET v1/installation/thresholds', 'PUT v1/installation/push-token', 'PUT v1/installation/thresholds',
    ];

    /** Rotte con il token dell'account. */
    private const ACCOUNT = [
        'DELETE v1/account', 'GET v1/account', 'GET v1/catalog', 'GET v1/prices/history', 'GET v1/prices/latest',
        'POST v1/auth/logout', 'POST v1/quote-requests',
    ];

    /** Senza credenziale. */
    private const PUBBLICHE = ['GET v1/health', 'POST v1/auth/code', 'POST v1/auth/verify', 'POST v1/installations'];

    /** @return array{installazione: array<string, string[]>, account: array<string, string[]>, pubbliche: array<string, string[]>} */
    private function rotte(): array
    {
        $gruppi = ['installazione' => [], 'account' => [], 'pubbliche' => []];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'v1/')) {
                continue;
            }
            $metodo = array_values(array_diff($route->methods(), ['HEAD']))[0];
            $mw = $route->middleware();
            $gruppo = in_array('auth.installation', $mw, true) ? 'installazione' : (in_array('auth:sanctum', $mw, true) ? 'account' : 'pubbliche');
            $gruppi[$gruppo]["$metodo {$route->uri()}"] = $mw;
        }

        return $gruppi;
    }

    /** @return array{0: string, 1: string} intestazione Installation e token Bearer */
    private function credenziali(?User $user = null): array
    {
        $r = $this->postJson('/v1/installations', ['platform' => 'ios'])->assertCreated();

        return [
            'Installation '.$r->json('installation_id').':'.$r->json('segreto'),
            'Bearer '.($user ?? User::factory()->create())->createToken('app')->plainTextToken,
        ];
    }

    private function chiama(string $rotta, array $intestazioni = [], array $dati = [], array $query = [], bool $json = true)
    {
        [$metodo, $uri] = explode(' ', $rotta);
        $uri = '/'.$uri.($query === [] ? '' : '?'.http_build_query($query));
        $this->app['auth']->forgetGuards(); // Sanctum ricorda l'utente della richiesta precedente

        if ($json) {
            return $this->withHeaders($intestazioni)->json($metodo, $uri, $dati);
        }

        $server = [];
        foreach ($intestazioni as $nome => $valore) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $nome))] = $valore;
        }

        return $this->call($metodo, $uri, $dati, [], [], $server + ['HTTP_ACCEPT' => 'application/json']);
    }

    public function test_the_route_table_is_the_reviewed_one(): void
    {
        $rotte = $this->rotte();

        $this->assertEqualsCanonicalizing(self::INSTALLAZIONE, array_keys($rotte['installazione']));
        $this->assertEqualsCanonicalizing(self::ACCOUNT, array_keys($rotte['account']));
        $this->assertEqualsCanonicalizing(self::PUBBLICHE, array_keys($rotte['pubbliche']));
    }

    public function test_every_installation_route_rejects_the_account_token(): void
    {
        [, $bearer] = $this->credenziali();

        foreach (array_keys($this->rotte()['installazione']) as $rotta) {
            $this->chiama($rotta, ['Authorization' => $bearer])
                ->assertStatus(401)->assertExactJson(['error' => 'installazione_non_valida']);
            $this->chiama($rotta)->assertStatus(401);
        }
    }

    public function test_every_account_route_rejects_the_installation_credential(): void
    {
        [$installazione] = $this->credenziali();

        foreach (array_keys($this->rotte()['account']) as $rotta) {
            $this->chiama($rotta, ['Authorization' => $installazione])
                ->assertStatus(401);
            $this->chiama($rotta)->assertStatus(401);
        }
    }

    public function test_the_right_credential_passes_authentication_on_its_own_routes(): void
    {
        [$installazione] = $this->credenziali();
        $utente = User::factory()->create();
        $rotte = $this->rotte();

        // Le rotte che distruggono la credenziale (logout, poi DELETE) per ultime; per l'account un token nuovo a ogni rotta.
        $distruttive = fn (string $r) => str_starts_with($r, 'DELETE ') ? 2 : (int) str_ends_with($r, '/logout');
        $installazioneRotte = array_keys($rotte['installazione']);
        usort($installazioneRotte, fn ($a, $b) => $distruttive($a) <=> $distruttive($b));
        $accountRotte = array_keys($rotte['account']);
        usort($accountRotte, fn ($a, $b) => $distruttive($a) <=> $distruttive($b));

        foreach ($installazioneRotte as $rotta) {
            $this->assertNotSame(401, $this->chiama($rotta, ['Authorization' => $installazione])->status(), $rotta);
        }
        foreach ($accountRotte as $rotta) {
            $bearer = 'Bearer '.$utente->createToken('app')->plainTextToken;
            $this->assertNotSame(401, $this->chiama($rotta, ['Authorization' => $bearer])->status(), $rotta);
        }
    }

    public function test_installation_creation_rejects_both_credentials(): void
    {
        [$installazione, $bearer] = $this->credenziali();

        foreach ([$installazione, $bearer] as $credenziale) {
            $this->chiama('POST v1/installations', ['Authorization' => $credenziale], ['platform' => 'ios'])
                ->assertStatus(401)->assertExactJson(['error' => 'credenziali_non_ammesse']);
        }
    }

    /** @return array<string, array{0: array<string, mixed>}> */
    public static function carichiDiPortafoglio(): array
    {
        return [
            'chiave semplice' => [['fino_g' => 1]],
            'maiuscole' => [['Fino_G' => 1]],
            'annidata' => [['x' => ['y' => [['grammi' => 2]]]]],
            'elenco voci' => [['voci' => [['descrizione' => 'x', 'quantita' => 1]]]],
        ];
    }

    #[DataProvider('carichiDiPortafoglio')]
    public function test_portfolio_fields_are_rejected_on_query_form_and_json_of_every_real_route(array $carico): void
    {
        Mail::fake();
        [$installazione, $bearer] = $this->credenziali();
        $rotte = $this->rotte();
        $rifiutate = 0;

        foreach ($rotte as $gruppo => $elenco) {
            foreach (array_keys($elenco) as $rotta) {
                $auth = ['Authorization' => match ($gruppo) {
                    'installazione' => $installazione, 'account' => $bearer, default => null,
                }];
                $auth = array_filter($auth);

                // La richiesta di preventivo e' l'unica che puo ricevere dati di portafoglio.
                $esente = $rotta === 'POST v1/quote-requests';

                $canali = ['query' => fn () => $this->chiama($rotta, $auth, [], $carico)];
                if (! str_starts_with($rotta, 'GET ')) {
                    $canali['form'] = fn () => $this->chiama($rotta, $auth, $carico, [], false);
                    $canali['json'] = fn () => $this->chiama($rotta, $auth, $carico);
                }

                foreach ($canali as $canale => $invia) {
                    $risposta = $invia();
                    if ($esente) {
                        $this->assertNotSame('campo_non_ammesso', json_decode($risposta->getContent(), true)['error'] ?? null, "$rotta ($canale)");

                        continue;
                    }
                    $risposta->assertStatus(422);
                    $this->assertSame('campo_non_ammesso', $risposta->json('error'), "$rotta ($canale)");
                    $rifiutate++;
                }
            }
        }

        // 14 rotte non esenti: tutte con query; le 7 non GET anche con form e JSON.
        $nonGet = count(array_filter(array_merge(...array_values(array_map('array_keys', $rotte))), fn ($r) => ! str_starts_with($r, 'GET ') && $r !== 'POST v1/quote-requests'));
        $this->assertSame(14 + 2 * $nonGet, $rifiutate);
    }

    public function test_a_clean_request_is_not_touched_by_the_portfolio_filter_on_any_real_route(): void
    {
        [$installazione, $bearer] = $this->credenziali();

        foreach ($this->rotte() as $gruppo => $elenco) {
            foreach (array_keys($elenco) as $rotta) {
                $auth = array_filter(['Authorization' => match ($gruppo) {
                    'installazione' => $installazione, 'account' => $bearer, default => null,
                }]);
                if ($rotta === 'DELETE v1/account' || $rotta === 'DELETE v1/installation' || $rotta === 'POST v1/installations') {
                    continue; // distruttive o con effetti: il filtro e' gia provato sopra
                }

                $r = $this->chiama($rotta, $auth, [], ['x' => 'y']);
                $this->assertNotSame('campo_non_ammesso', json_decode($r->getContent(), true)['error'] ?? null, $rotta);
            }
        }
    }

    public function test_21_code_requests_for_different_emails_from_one_ip_get_a_429(): void
    {
        Mail::fake();

        for ($i = 1; $i <= 20; $i++) {
            $this->postJson('/v1/auth/code', ['email' => "utente{$i}@example.it"])->assertStatus(202);
        }

        $this->postJson('/v1/auth/code', ['email' => 'utente21@example.it'])->assertStatus(429);
        // Un altro IP non e' toccato.
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])
            ->postJson('/v1/auth/code', ['email' => 'utente22@example.it'])->assertStatus(202);
    }

    public function test_21_code_requests_from_one_ipv6_64_network_get_a_429(): void
    {
        Mail::fake();

        for ($i = 1; $i <= 20; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:0:1::'.dechex($i)])
                ->postJson('/v1/auth/code', ['email' => "utente{$i}@example.it"])->assertStatus(202);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:0:1::ff'])
            ->postJson('/v1/auth/code', ['email' => 'utente21@example.it'])->assertStatus(429);
    }

    public function test_installation_logs_carry_no_account_data_even_with_an_account_in_the_same_process(): void
    {
        $voci = new \ArrayObject;
        Event::listen(MessageLogged::class, function (MessageLogged $e) use ($voci) {
            $voci->append($e->message.' '.json_encode($e->context, JSON_UNESCAPED_UNICODE));
        });
        Log::debug('canary');

        $utente = User::factory()->create(['email' => 'titolare.account@example.it']);
        [$installazione] = $this->credenziali($utente);
        // L'account e' autenticato per tutto il processo: nel contesto delle richieste dell'installazione c'e' un utente.
        Sanctum::actingAs($utente);
        $this->assertSame($utente->id, auth('sanctum')->id());

        $h = ['Authorization' => $installazione];
        $this->putJson('/v1/installation/push-token', ['push_token' => 'ExpoPushToken[abc]'], $h)->assertNoContent();
        $this->putJson('/v1/installation/thresholds', ['min_eur_g' => 90, 'max_eur_g' => 120], $h)->assertOk();
        // Eventi che scrivono nel log: campi di portafoglio rifiutati, credenziale errata, 429.
        $this->putJson('/v1/installation/thresholds', ['fino_g' => 1], $h)->assertStatus(422);
        $this->getJson('/v1/installation/thresholds', ['Authorization' => 'Installation '.str_repeat('0', 32).':'.str_repeat('0', 64)])->assertStatus(401);
        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/v1/installation/thresholds', $h);
        }
        $this->getJson('/v1/installation/thresholds', $h)->assertStatus(429);
        $this->artisan('installations:prune')->assertSuccessful();

        $this->assertContains('canary []', $voci->getArrayCopy(), 'il listener non cattura i log: la prova non verificherebbe nulla');
        $registrati = array_values(array_filter($voci->getArrayCopy(), fn ($v) => $v !== 'canary []'));
        $this->assertNotEmpty($registrati, 'gli eventi di sicurezza dovevano scrivere nel log');
        foreach ($registrati as $riga) {
            $this->assertStringNotContainsString('@', $riga);
            $this->assertStringNotContainsString('titolare', $riga);
            $this->assertStringNotContainsString('user_id', $riga);
            $this->assertDoesNotMatchRegularExpression('/"user[a-z_]*"/', $riga);
            $this->assertStringNotContainsString($installazione, $riga);
        }
    }
}
