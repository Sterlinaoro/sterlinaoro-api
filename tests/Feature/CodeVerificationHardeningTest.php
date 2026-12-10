<?php

namespace Tests\Feature;

use App\Auth\LoginCodeService;
use App\Jobs\SendAccountDeletionCode;
use App\Mail\AccountDeletionCodeMail;
use App\Mail\LoginCodeMail;
use App\Models\User;
use App\Support\ChiaveLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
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

    private function chiaveTetto(string $email = self::EMAIL): string
    {
        return ChiaveLimiter::per('verify-fail', $email);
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
            ['Verifica del codice non riuscita', ['motivo' => 'richiesta', 'email_hmac' => $hmac]],
            ['Verifica del codice non riuscita', ['motivo' => 'codice', 'email_hmac' => $hmac]],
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
        $this->assertSame([['Tetto di errori del codice raggiunto', ['email_hmac' => $hmac]]], $tetto);

        $eventi = [];
        $this->verifica($richiesta, $code)->assertStatus(422);
        $this->assertSame([['Verifica del codice non riuscita', ['motivo' => 'bloccato', 'email_hmac' => $hmac]]], $eventi);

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
        $this->assertSame([['Verifica del codice non riuscita', ['motivo' => 'richiesta', 'email_hmac' => $hmac]]], $eventi);
    }

    public function test_deletion_code_cannot_log_in_via_api(): void
    {
        Mail::fake();
        User::factory()->create(['email' => self::EMAIL]);

        $this->post('/cancella-account/codice', ['email' => self::EMAIL])->assertOk();
        $code = Mail::sent(AccountDeletionCodeMail::class)->first()->code;

        // Con una richiesta qualsiasi, e anche con quella della pagina: la richiesta non lascia il server.
        $this->verifica(str_repeat('d', 32), $code)->assertStatus(422);
        $this->verifica(session('cancellazione.richiesta'), $code)->assertOk();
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
            RateLimiter::hit($this->chiaveTetto(), 86400);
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
