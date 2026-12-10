<?php

namespace Tests\Feature;

use App\Mail\LoginCodeMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AuthCodeTest extends TestCase
{
    use RefreshDatabase;

    /** Richiesta dell'ultimo codice chiesto con requestCode(). */
    private string $richiesta = '';

    private function requestCode(string $email = 'mario@example.it'): string
    {
        Mail::fake();
        $this->richiesta = $this->postJson('/v1/auth/code', ['email' => $email])->assertStatus(202)->json('richiesta');
        $code = null;
        Mail::assertSent(LoginCodeMail::class, function (LoginCodeMail $m) use (&$code) {
            $code = $m->code;

            return true;
        });

        return $code;
    }

    /** Risposta esatta: solo `stato` e `richiesta` (32 caratteri esadecimali). */
    private function assertExactRichiesta($risposta): void
    {
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $risposta->json('richiesta'));
        $risposta->assertExactJson(['stato' => 'inviato', 'richiesta' => $risposta->json('richiesta')]);
    }

    public function test_code_request_always_202_and_sends_mail(): void
    {
        Mail::fake();

        $risposta = $this->postJson('/v1/auth/code', ['email' => ' Mario@Example.IT '])
            ->assertStatus(202);
        $this->assertExactRichiesta($risposta);

        Mail::assertSent(LoginCodeMail::class, fn (LoginCodeMail $m) => $m->hasTo('mario@example.it'));
        $this->assertMatchesRegularExpression('/^\d{6}$/', Mail::sent(LoginCodeMail::class)->first()->code);
    }

    public function test_login_mail_has_the_approved_subject_and_body(): void
    {
        // S-04 e S-05 (testi approvati il 9/12): il codice da solo su una riga.
        $mail = new LoginCodeMail('123456');

        $mail->assertHasSubject('Il tuo codice di accesso a SterlinaOro');
        $this->assertSame(
            "Il tuo codice è: 123456\n\nVale 10 minuti. Se non l'hai chiesto tu, ignora questa email.",
            trim($mail->render())
        );
    }

    public function test_rate_limited_api_route_keeps_the_json_429(): void
    {
        Mail::fake();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/v1/auth/code', ['email' => 'mario@example.it'])->assertStatus(202);
        }

        $this->postJson('/v1/auth/code', ['email' => 'mario@example.it'])
            ->assertStatus(429)
            ->assertHeader('Content-Type', 'application/json')
            ->assertJsonStructure(['message']);
    }

    public function test_invalid_email_message_is_the_approved_one(): void
    {
        // S-28 (testo approvato il 9/12): uguale a quello della pagina di cancellazione.
        foreach (['', 'non-una-email'] as $email) {
            $this->postJson('/v1/auth/code', ['email' => $email])
                ->assertStatus(422)
                ->assertJsonPath('errors.email.0', 'Inserisci un indirizzo email valido.');
        }
    }

    public function test_email_is_normalized(): void
    {
        $code = $this->requestCode(' Mario@Example.IT ');
        $this->postJson('/v1/auth/verify', ['email' => 'mario@example.it', 'richiesta' => $this->richiesta, 'codice' => $code, 'accetto_termini' => true])
            ->assertOk()->assertJson(['nuovo_account' => true]);

        $code = $this->requestCode('mario@example.it');
        $this->postJson('/v1/auth/verify', ['email' => ' MARIO@example.it ', 'richiesta' => $this->richiesta, 'codice' => $code])
            ->assertOk()->assertJson(['nuovo_account' => false]);

        $this->assertSame(1, User::count());
    }

    public function test_verify_creates_account_only_with_terms(): void
    {
        $code = $this->requestCode();

        $this->postJson('/v1/auth/verify', ['email' => 'mario@example.it', 'richiesta' => $this->richiesta, 'codice' => $code])
            ->assertStatus(422)->assertExactJson(['error' => 'termini_richiesti']);
        $this->assertSame(0, User::count());

        $this->postJson('/v1/auth/verify', ['email' => 'mario@example.it', 'richiesta' => $this->richiesta, 'codice' => $code, 'accetto_termini' => true])
            ->assertOk()
            ->assertJsonStructure(['token', 'nuovo_account'])
            ->assertJson(['nuovo_account' => true]);

        $user = User::first();
        $this->assertNotNull($user->terms_accepted_at);
        $this->assertNotNull($user->last_seen_at);
        $this->assertSame(1, $user->tokens()->count());
        $this->assertSame('app', $user->tokens()->first()->name);
        $this->assertSame(0, DB::table('login_codes')->count());
    }

    public function test_wrong_code_counts_attempts_and_locks_after_5(): void
    {
        $code = $this->requestCode();
        $wrong = $code === '000000' ? '111111' : '000000';

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/v1/auth/verify', ['email' => 'mario@example.it', 'richiesta' => $this->richiesta, 'codice' => $wrong, 'accetto_termini' => true])
                ->assertStatus(422)->assertExactJson(['error' => 'codice_non_valido']);
        }

        $this->postJson('/v1/auth/verify', ['email' => 'mario@example.it', 'richiesta' => $this->richiesta, 'codice' => $code, 'accetto_termini' => true])
            ->assertStatus(422)->assertExactJson(['error' => 'codice_non_valido']);
        $this->assertSame(0, User::count());
    }

    public function test_verify_without_active_code_is_invalid(): void
    {
        $this->postJson('/v1/auth/verify', ['email' => 'mario@example.it', 'richiesta' => $this->richiesta, 'codice' => '123456', 'accetto_termini' => true])
            ->assertStatus(422)->assertExactJson(['error' => 'codice_non_valido']);
    }

    public function test_code_expires_after_10_minutes(): void
    {
        $code = $this->requestCode();

        $this->travel(11)->minutes();

        $this->postJson('/v1/auth/verify', ['email' => 'mario@example.it', 'richiesta' => $this->richiesta, 'codice' => $code, 'accetto_termini' => true])
            ->assertStatus(422)->assertExactJson(['error' => 'codice_non_valido']);
    }

    public function test_new_code_replaces_previous_ones(): void
    {
        $this->requestCode();
        $this->requestCode();

        $this->assertSame(1, DB::table('login_codes')->count());
    }

    public function test_rate_limit_per_email(): void
    {
        Mail::fake();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/v1/auth/code', ['email' => 'mario@example.it'])->assertStatus(202);
        }

        $this->postJson('/v1/auth/code', ['email' => ' MARIO@example.it '])->assertStatus(429);
    }

    public function test_code_is_stored_hashed(): void
    {
        $code = $this->requestCode();

        $row = DB::table('login_codes')->first();
        $this->assertNotSame($code, $row->code_hash);
        $this->assertSame(hash_hmac('sha256', $code, config('app.key')), $row->code_hash);
        $this->assertSame('mario@example.it', $row->email);
        $this->assertStringNotContainsString($code, json_encode((array) $row));
    }

    public function test_mail_failure_still_202_and_logs_no_email(): void
    {
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp rejected mario@example.it'));
        Log::shouldReceive('error')->once()->withArgs(function ($message, $context = []) {
            return ! str_contains($message.json_encode($context), '@')
                && ($context['exception'] ?? null) === \RuntimeException::class;
        });

        $risposta = $this->postJson('/v1/auth/code', ['email' => 'mario@example.it'])
            ->assertStatus(202);
        $this->assertExactRichiesta($risposta);
    }

    public function test_correct_code_works_on_fifth_attempt_and_terms_retry_keeps_attempts(): void
    {
        $code = $this->requestCode();
        $wrong = $code === '000000' ? '111111' : '000000';
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/v1/auth/verify', ['email' => 'mario@example.it', 'richiesta' => $this->richiesta, 'codice' => $wrong])->assertStatus(422);
        }
        $this->postJson('/v1/auth/verify', ['email' => 'mario@example.it', 'richiesta' => $this->richiesta, 'codice' => $code])
            ->assertStatus(422)->assertExactJson(['error' => 'termini_richiesti']);
        $this->postJson('/v1/auth/verify', ['email' => 'mario@example.it', 'richiesta' => $this->richiesta, 'codice' => $code, 'accetto_termini' => true])
            ->assertOk();
    }

    public function test_invalid_email_is_rejected(): void
    {
        $this->postJson('/v1/auth/code', ['email' => 'non-una-email'])->assertStatus(422);
    }
}
