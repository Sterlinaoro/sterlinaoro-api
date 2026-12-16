<?php

namespace Tests\Feature;

use App\Auth\LoginCodeService;
use App\Jobs\SendAccountDeletionCode;
use App\Mail\AccountDeletionCodeMail;
use App\Mail\LoginCodeMail;
use App\Models\User;
use App\Support\ChiaveLimiter;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/** D3 del report ASVS: verifica dei codici con limite per IP, tetto per email, legame con la richiesta, log. */
class CodeVerificationHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'mario@example.it';

    /** Chiede un codice dall'API e restituisce [richiesta, codice]. */
    private function chiediCodice(string $email = self::EMAIL): array
    {
        Mail::fake();
        $risposta = $this->postJson('/v1/auth/code', ['email' => $email])->assertStatus(202);
        $code = Mail::sent(LoginCodeMail::class)->first()->code;

        return [$risposta->json('richiesta'), $code];
    }

    private function verifica(string $richiesta, string $codice, string $email = self::EMAIL)
    {
        return $this->postJson('/v1/auth/verify', ['email' => $email, 'richiesta' => $richiesta, 'codice' => $codice, 'accetto_termini' => true]);
    }

    private function sbagliato(string $giusto): string
    {
        return $giusto === '000000' ? '111111' : '000000';
    }

    private function chiaveTetto(string $email = self::EMAIL, string $scopo = 'accesso'): string
    {
        return ChiaveLimiter::per('verify-fail-'.$scopo, $email);
    }

    public function test_verify_is_throttled_per_ip(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->verifica(str_repeat('a', 32), '000000')->assertStatus(422);
        }

        $this->verifica(str_repeat('a', 32), '000000')->assertStatus(429);
    }

    public function test_verify_throttle_groups_ipv6_by_64(): void
    {
        for ($i = 1; $i <= 30; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '2001:db8::'.dechex($i)])
                ->verifica(str_repeat('a', 32), '000000')->assertStatus(422);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8::1f'])
            ->verifica(str_repeat('a', 32), '000000')->assertStatus(429);
    }

    public function test_installations_limit_groups_ipv6_by_64(): void
    {
        for ($i = 1; $i <= 10; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '2001:db8::'.dechex($i)])
                ->postJson('/v1/installations', ['platform' => 'ios'])->assertCreated();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8::b'])
            ->postJson('/v1/installations', ['platform' => 'ios'])->assertStatus(429);
    }

    public function test_auth_code_returns_richiesta(): void
    {
        Mail::fake();

        // Anche per un'email senza account: la risposta non rivela se esiste.
        $risposta = $this->postJson('/v1/auth/code', ['email' => 'nessuno@example.it'])->assertStatus(202);

        $risposta->assertJsonPath('stato', 'inviato');
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $risposta->json('richiesta'));
    }

    public function test_verify_without_valid_richiesta_answers_like_a_wrong_code(): void
    {
        [, $code] = $this->chiediCodice();

        $this->postJson('/v1/auth/verify', ['email' => self::EMAIL, 'codice' => $code, 'accetto_termini' => true])
            ->assertStatus(422)->assertExactJson(['error' => 'codice_non_valido']);
        $this->postJson('/v1/auth/verify', ['email' => self::EMAIL, 'richiesta' => ['x'], 'codice' => $code, 'accetto_termini' => true])
            ->assertStatus(422)->assertExactJson(['error' => 'codice_non_valido']);
        $this->postJson('/v1/auth/verify', ['email' => self::EMAIL, 'richiesta' => str_repeat('a', 65), 'codice' => $code, 'accetto_termini' => true])
            ->assertStatus(422)->assertExactJson(['error' => 'codice_non_valido']);
        $this->assertSame(0, User::count());
    }

    public function test_wrong_richiesta_does_not_touch_victim_counters(): void
    {
        [$richiesta, $code] = $this->chiediCodice();

        for ($i = 0; $i < 10; $i++) {
            $this->verifica(str_repeat('b', 32), $this->sbagliato($code))->assertStatus(422);
        }

        $this->assertEquals(0, DB::table('login_codes')->where('email', self::EMAIL)->value('attempts'));
        $this->assertSame(0, RateLimiter::attempts($this->chiaveTetto()));

        $this->verifica($richiesta, $code)->assertOk();
    }

    public function test_failure_cap_blocks_new_codes_for_24h(): void
    {
        for ($r = 0; $r < 4; $r++) {
            [$richiesta, $code] = $this->chiediCodice();
            for ($i = 0; $i < 5; $i++) {
                $this->verifica($richiesta, $this->sbagliato($code))->assertStatus(422);
            }
        }
        $this->assertSame(20, RateLimiter::attempts($this->chiaveTetto()));
        $idRiga = DB::table('login_codes')->value('id');

        Mail::fake();
        $this->postJson('/v1/auth/code', ['email' => self::EMAIL])->assertStatus(429);
        Mail::assertNothingSent();
        $this->assertSame([$idRiga], DB::table('login_codes')->pluck('id')->all());

        $this->travel(24)->hours();
        $this->travel(1)->seconds();

        $nuova = $this->postJson('/v1/auth/code', ['email' => self::EMAIL])->assertStatus(202);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $nuova->json('richiesta'));
        Mail::assertSent(LoginCodeMail::class, 1);
    }

    public function test_locked_email_refuses_even_a_correct_code(): void
    {
        [$richiesta, $code] = $this->chiediCodice();
        RateLimiter::hit($this->chiaveTetto(), 86400);
        for ($i = 1; $i < LoginCodeService::MAX_FAILURES; $i++) {
            RateLimiter::hit($this->chiaveTetto(), 86400);
        }

        $this->verifica($richiesta, $code)->assertStatus(422)->assertExactJson(['error' => 'codice_non_valido']);
        $this->assertEquals(0, DB::table('login_codes')->value('attempts'));
        $this->assertSame(LoginCodeService::MAX_FAILURES, RateLimiter::attempts($this->chiaveTetto()));
    }

    public function test_correct_code_resets_failure_counter(): void
    {
        [$richiesta, $code] = $this->chiediCodice();
        for ($i = 0; $i < 3; $i++) {
            $this->verifica($richiesta, $this->sbagliato($code))->assertStatus(422);
        }
        $this->assertSame(3, RateLimiter::attempts($this->chiaveTetto()));

        $this->verifica($richiesta, $code)->assertOk();

        $this->assertSame(0, RateLimiter::attempts($this->chiaveTetto()));
    }

    /**
     * Stesso difetto del contatore dei revisori (produzione, 16/12): RateLimiter::hit, quando un'altra richiesta ha
     * appena creato il contatore e il proprio incremento restituisce 1, lo riscrive a 1 con put e cancella gli errori
     * arrivati nel frattempo. La richiesta concorrente si simula nell'istante di quella riscrittura (evento WritingKey
     * del contatore): un contatore che si limita a incrementare non riscrive mai e non perde nulla.
     */
    public function test_a_concurrent_failure_is_not_lost_at_the_start_of_the_window(): void
    {
        [$richiesta, $code] = $this->chiediCodice();
        $chiave = $this->chiaveTetto();

        // Un'altra richiesta ha appena creato il contatore (a 0) e non l'ha ancora incrementato.
        Cache::add($chiave, 0, LoginCodeService::FAILURE_WINDOW_SECONDS);
        $concorrenti = 0;
        Event::listen(WritingKey::class, function (WritingKey $e) use ($chiave, &$concorrenti) {
            if ($e->key === $chiave && $concorrenti === 0) {
                $concorrenti++;
                Cache::increment($chiave); // l'errore dell'altra richiesta
            }
        });

        $this->verifica($richiesta, $this->sbagliato($code))->assertStatus(422);

        $this->assertSame(1 + $concorrenti, RateLimiter::attempts($chiave));
    }

    public function test_failed_verify_logs_security_event(): void
    {
        [$richiesta, $code] = $this->chiediCodice();
        $hmac = substr(ChiaveLimiter::per('log-email', self::EMAIL), 0, 16);
        $eventi = [];
        Log::spy();
        Log::shouldReceive('warning')->andReturnUsing(function ($message, $context = []) use (&$eventi) {
            $eventi[] = [$message, $context];
        });

        // Richiesta sbagliata, poi codice sbagliato.
        $this->verifica(str_repeat('c', 32), $this->sbagliato($code))->assertStatus(422);
        $this->verifica($richiesta, $this->sbagliato($code))->assertStatus(422);

        $this->assertSame([
            ['Verifica del codice non riuscita', ['motivo' => 'richiesta', 'scopo' => 'accesso', 'email_hmac' => $hmac]],
            ['Verifica del codice non riuscita', ['motivo' => 'codice', 'scopo' => 'accesso', 'email_hmac' => $hmac]],
        ], $eventi);

        // Fino al tetto: l'evento del tetto compare una volta sola, poi la verifica e' "bloccato".
        $eventi = [];
        for ($i = 0; $i < 4; $i++) {
            [$richiesta, $code] = $this->chiediCodice();
            for ($j = 0; $j < 5; $j++) {
                $this->verifica($richiesta, $this->sbagliato($code));
            }
        }
        $tetto = array_values(array_filter($eventi, fn ($e) => $e[0] === 'Tetto di errori del codice raggiunto'));
        $this->assertSame([['Tetto di errori del codice raggiunto', ['scopo' => 'accesso', 'email_hmac' => $hmac]]], $tetto);

        $eventi = [];
        $this->verifica($richiesta, $code)->assertStatus(422);
        $this->assertSame([['Verifica del codice non riuscita', ['motivo' => 'bloccato', 'scopo' => 'accesso', 'email_hmac' => $hmac]]], $eventi);

        $this->assertStringNotContainsString(self::EMAIL, json_encode($eventi));
        $this->assertStringNotContainsString($richiesta, json_encode($eventi));
    }

    public function test_lost_claim_does_not_count_toward_the_failure_cap(): void
    {
        [$richiesta, $code] = $this->chiediCodice();
        $hmac = substr(ChiaveLimiter::per('log-email', self::EMAIL), 0, 16);
        $eventi = [];
        Log::spy();
        Log::shouldReceive('warning')->andReturnUsing(function ($message, $context = []) use (&$eventi) {
            $eventi[] = [$message, $context];
        });

        // Verifica parallela: tra la ricerca della riga e il consumo del posto un'altra richiesta esaurisce i tentativi.
        $fatto = false;
        DB::beforeExecuting(function ($query) use (&$fatto) {
            if (! $fatto && str_starts_with($query, 'update "login_codes" set "attempts" = "attempts" + 1')) {
                $fatto = true;
                DB::table('login_codes')->update(['attempts' => LoginCodeService::MAX_ATTEMPTS]);
            }
        });

        $this->verifica($richiesta, $this->sbagliato($code))->assertStatus(422);

        $this->assertTrue($fatto);
        $this->assertSame(0, RateLimiter::attempts($this->chiaveTetto()));
        $this->assertSame([['Verifica del codice non riuscita', ['motivo' => 'richiesta', 'scopo' => 'accesso', 'email_hmac' => $hmac]]], $eventi);
    }

    public function test_deletion_code_cannot_log_in_via_api_even_with_its_richiesta(): void
    {
        Mail::fake();
        User::factory()->create(['email' => self::EMAIL]);

        $this->post('/cancella-account/codice', ['email' => self::EMAIL])->assertOk();
        $code = Mail::sent(AccountDeletionCodeMail::class)->first()->code;

        // Con una richiesta qualsiasi e anche con quella della pagina (scopo "cancellazione"): sempre 422.
        $this->verifica(str_repeat('d', 32), $code)->assertStatus(422);
        $this->verifica(session('cancellazione.richiesta'), $code)->assertStatus(422);
        $this->assertSame(0, \App\Models\User::first()->tokens()->count());
    }

    public function test_non_ascii_email_is_rejected_everywhere(): void
    {
        Queue::fake();
        $invalido = 'Inserisci un indirizzo email valido.';

        foreach (['mário@example.it', 'ｍario@example.it'] as $email) {
            $this->postJson('/v1/auth/code', ['email' => $email])
                ->assertStatus(422)->assertJsonPath('errors.email.0', $invalido);
            $this->postJson('/v1/auth/verify', ['email' => $email, 'richiesta' => str_repeat('a', 32), 'codice' => '123456'])
                ->assertStatus(422)->assertJsonPath('errors.email.0', $invalido);
            $this->post('/cancella-account/codice', ['email' => $email])
                ->assertOk()->assertSee($invalido)->assertDontSee("Se l'indirizzo è registrato");
            $this->post('/cancella-account/conferma', ['email' => $email, 'codice' => '123456'])
                ->assertOk()->assertSee('Codice non valido o scaduto.')->assertDontSee('Account cancellato.');
        }

        $this->assertDatabaseCount('login_codes', 0);
        Queue::assertNothingPushed();
    }

    public function test_collation_migration_is_mysql_only(): void
    {
        // Su SQLite la migrazione non fa nulla: annullarla e rieseguirla lascia lo schema com'e.
        $colonne = Schema::getColumnListing('login_codes');

        Artisan::call('migrate:rollback', ['--step' => 1]);
        Artisan::call('migrate');

        $this->assertSame($colonne, Schema::getColumnListing('login_codes'));
        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(
            1,
            DB::table('migrations')->where('migration', 'like', '%utf8mb4_bin%')->count()
        );
    }

    /** 4 giri della pagina (codice, job, 5 conferme sbagliate) con IP diversi: il tetto "cancellazione" scatta. */
    private function esauriscePagina(string $email): void
    {
        for ($giro = 0; $giro < 4; $giro++) {
            $server = ['REMOTE_ADDR' => '192.0.2.'.(++$this->ipProgressivo)];
            $this->flushSession();
            $this->withServerVariables($server)->post('/cancella-account/codice', ['email' => $email])->assertOk();
            Queue::pushed(SendAccountDeletionCode::class, fn ($j) => $j->email === $email)
                ->last()->handle(app(LoginCodeService::class));
            for ($i = 0; $i < 5; $i++) {
                $this->withServerVariables($server)
                    ->post('/cancella-account/conferma', ['email' => $email, 'codice' => '000000'])->assertOk();
            }
        }
    }

    private int $ipProgressivo = 0;

    /** Azzera il limite orario per email delle richieste di codice (5/h), che altrimenti confonderebbe il 429. */
    private function azzeraThrottleCodice(string $email): void
    {
        $chiave = md5('auth-code'.ChiaveLimiter::per('email', $email));
        $this->assertGreaterThan(0, RateLimiter::attempts($chiave));
        RateLimiter::clear($chiave);
    }

    public function test_deletion_failures_do_not_block_app_login(): void
    {
        Mail::fake();
        Queue::fake();
        User::factory()->create(['email' => self::EMAIL]);

        foreach ([self::EMAIL, 'nessuno@example.it'] as $email) {
            // Codice di accesso/iscrizione in corso, emesso prima dall'API.
            $this->postJson('/v1/auth/code', ['email' => $email])->assertStatus(202);
            $this->assertSame(1, DB::table('login_codes')->where('email', $email)->where('scopo', 'accesso')->count());

            $this->esauriscePagina($email);
            $this->azzeraThrottleCodice($email);

            $this->post('/cancella-account/codice', ['email' => $email])->assertStatus(429);
            $nuova = $this->postJson('/v1/auth/code', ['email' => $email])->assertStatus(202);
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $nuova->json('richiesta'));
            $this->assertSame(0, RateLimiter::attempts($this->chiaveTetto($email)));
        }
    }

    public function test_deletion_page_issue_keeps_the_pending_login_code(): void
    {
        Mail::fake();
        Queue::fake();
        $this->postJson('/v1/auth/code', ['email' => 'nessuno@example.it'])->assertStatus(202);

        $this->post('/cancella-account/codice', ['email' => 'nessuno@example.it'])->assertOk();
        Queue::pushed(SendAccountDeletionCode::class)->first()->handle(app(LoginCodeService::class));

        $this->assertSame(['accesso', 'cancellazione'], DB::table('login_codes')->orderBy('id')->pluck('scopo')->all());
    }

    public function test_login_failures_do_not_block_deletion_page(): void
    {
        Mail::fake();
        Queue::fake();
        User::factory()->create(['email' => self::EMAIL]);

        for ($r = 0; $r < 4; $r++) {
            $res = $this->postJson('/v1/auth/code', ['email' => self::EMAIL])->assertStatus(202);
            $code = Mail::sent(LoginCodeMail::class)->last()->code;
            for ($i = 0; $i < 5; $i++) {
                $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.(++$this->ipProgressivo)])
                    ->verifica($res->json('richiesta'), $this->sbagliato($code))->assertStatus(422);
            }
        }
        $this->azzeraThrottleCodice(self::EMAIL);
        $this->postJson('/v1/auth/code', ['email' => self::EMAIL])->assertStatus(429);

        $this->post('/cancella-account/codice', ['email' => self::EMAIL])->assertOk();
        Queue::assertPushed(SendAccountDeletionCode::class, 1);
    }

    public function test_deletion_page_session_is_regenerated_after_code_request(): void
    {
        Queue::fake();
        $fissato = str_repeat('a', 40);

        $this->withCookie(config('session.cookie'), $fissato)
            ->post('/cancella-account/codice', ['email' => self::EMAIL])->assertOk();

        $this->assertNotSame($fissato, session()->getId());
        $this->assertNotNull(session('cancellazione.richiesta'));
    }

    public function test_deletion_confirm_reads_richiesta_from_session(): void
    {
        Mail::fake();
        User::factory()->create(['email' => self::EMAIL]);
        $this->post('/cancella-account/codice', ['email' => self::EMAIL])->assertOk();
        $code = Mail::sent(AccountDeletionCodeMail::class)->first()->code;
        $sessione = session()->all();

        // Sessione nuova: nessuna richiesta, nessuna cancellazione (anche se il form ne portasse una).
        $this->flushSession();
        $this->post('/cancella-account/conferma', ['email' => self::EMAIL, 'codice' => $code, 'richiesta' => $sessione['cancellazione']['richiesta']])
            ->assertOk()->assertSee('Codice non valido o scaduto.')->assertDontSee('Account cancellato.');
        $this->assertDatabaseHas('users', ['email' => self::EMAIL]);

        // Con la sessione del passo precedente: cancellato, e la richiesta esce dalla sessione.
        $this->withSession($sessione)
            ->post('/cancella-account/conferma', ['email' => self::EMAIL, 'codice' => $code])
            ->assertOk()->assertSee('Account cancellato.');
        $this->assertDatabaseMissing('users', ['email' => self::EMAIL]);
        $this->assertNull(session('cancellazione.richiesta'));
    }

    public function test_deletion_page_send_code_is_refused_when_email_is_locked(): void
    {
        Mail::fake();
        for ($i = 0; $i < LoginCodeService::MAX_FAILURES; $i++) {
            RateLimiter::hit($this->chiaveTetto(self::EMAIL, 'cancellazione'), 86400);
        }

        $this->post('/cancella-account/codice', ['email' => self::EMAIL])
            ->assertStatus(429)->assertSee('Troppi tentativi');
        Mail::assertNothingSent();
    }

    public function test_job_passes_the_richiesta_to_issue(): void
    {
        Mail::fake();
        User::factory()->create(['email' => self::EMAIL]);
        $richiesta = LoginCodeService::nuovaRichiesta();

        (new SendAccountDeletionCode(self::EMAIL, $richiesta))->handle(app(LoginCodeService::class));

        $this->assertSame(
            hash_hmac('sha256', $richiesta, config('app.key')),
            DB::table('login_codes')->value('richiesta_hash')
        );
    }
}
