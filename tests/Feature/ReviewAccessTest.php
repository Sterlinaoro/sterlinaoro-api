<?php

namespace Tests\Feature;

use App\Auth\ReviewAccess;
use App\Jobs\SendAccountDeletionCode;
use App\Models\User;
use Dotenv\Dotenv;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class ReviewAccessTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'revisore@example.it';

    private const CODE = '482915';

    private function enableReview(): void
    {
        config([
            'sterlinaoro.review_email' => self::EMAIL,
            'sterlinaoro.review_code_hash' => password_hash(self::CODE, PASSWORD_BCRYPT),
        ]);
    }

    private function verify(string $email, string $code)
    {
        return $this->postJson('/v1/auth/verify', ['email' => $email, 'richiesta' => str_repeat('a', 32), 'codice' => $code, 'accetto_termini' => true]);
    }

    public function test_review_code_logs_in_only_the_review_email(): void
    {
        $this->enableReview();

        // Email con maiuscole e spazi: il confronto avviene dopo normalize().
        $this->verify(' Revisore@Example.IT ', self::CODE)
            ->assertOk()->assertJson(['nuovo_account' => true])->assertJsonStructure(['token']);

        $this->verify('altro@example.it', self::CODE)
            ->assertStatus(422)->assertExactJson(['error' => 'codice_non_valido']);

        $this->assertSame(1, User::count());
    }

    public function test_review_access_is_off_when_email_is_empty(): void
    {
        config([
            'sterlinaoro.review_email' => '',
            'sterlinaoro.review_code_hash' => password_hash(self::CODE, PASSWORD_BCRYPT),
        ]);
        $this->verify(self::EMAIL, self::CODE)->assertStatus(422);

        // Hash vuoto con email impostata: spento anche cosi, e la richiesta del codice segue il flusso normale.
        config(['sterlinaoro.review_email' => self::EMAIL, 'sterlinaoro.review_code_hash' => '']);
        $this->verify(self::EMAIL, self::CODE)->assertStatus(422);

        Mail::fake();
        $this->postJson('/v1/auth/code', ['email' => self::EMAIL])->assertStatus(202);
        Mail::assertSentCount(1);
        $this->assertSame(1, DB::table('login_codes')->count());
        $this->assertSame(0, User::count());
    }

    public function test_review_email_gets_the_usual_response_row_and_mail(): void
    {
        $this->enableReview();
        Mail::fake();

        $normal = $this->postJson('/v1/auth/code', ['email' => 'mario@example.it']);
        DB::table('login_codes')->delete();
        Mail::fake();

        $review = $this->postJson('/v1/auth/code', ['email' => self::EMAIL]);

        // Stessa risposta byte per byte: la richiesta e' casuale e si maschera in entrambe, ma deve esserci (32 esadecimali).
        $review->assertStatus(202)->assertExactJson(['stato' => 'inviato', 'richiesta' => $review->json('richiesta')]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $review->json('richiesta'));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $normal->json('richiesta'));
        $maschera = fn ($r) => str_replace($r->json('richiesta'), 'RICHIESTA', $r->getContent());
        $this->assertSame($normal->getStatusCode(), $review->getStatusCode());
        $this->assertSame($maschera($normal), $maschera($review));
        // R45: stesso percorso di un'email normale, riga e invio compresi (la casella e' nostra).
        Mail::assertSentCount(1);
        $this->assertSame(1, DB::table('login_codes')->count());
    }

    public function test_review_email_gets_no_email_from_account_deletion_page(): void
    {
        $this->enableReview();
        Mail::fake();
        User::create(['email' => self::EMAIL, 'terms_accepted_at' => now()]);

        SendAccountDeletionCode::dispatchSync(self::EMAIL, str_repeat('a', 32));

        Mail::assertNothingSent();
        $this->assertSame(0, DB::table('login_codes')->count());
    }

    public function test_review_code_attempts_are_limited(): void
    {
        $this->enableReview();

        for ($i = 0; $i < 5; $i++) {
            $this->verify(self::EMAIL, 'sbagliato-'.$i)->assertStatus(422);
        }

        // Limite raggiunto: anche il codice giusto e' rifiutato, con la stessa risposta di un codice sbagliato.
        $this->verify(self::EMAIL, self::CODE)
            ->assertStatus(422)->assertExactJson(['error' => 'codice_non_valido']);
        $this->assertSame(0, User::count());

        // Passati 15 minuti il blocco cade.
        $this->travel(16)->minutes();
        $this->verify(self::EMAIL, self::CODE)->assertOk();
    }

    public function test_review_limit_counts_only_failures(): void
    {
        $this->enableReview();

        for ($i = 0; $i < 8; $i++) {
            $this->verify(self::EMAIL, self::CODE)->assertOk();
        }
        $this->assertSame(0, RateLimiter::attempts('review-login'));
    }

    public function test_review_code_never_reaches_the_logs(): void
    {
        $this->enableReview();
        $logged = [];
        Log::listen(function ($event) use (&$logged) {
            $logged[] = $event->message.' '.json_encode($event->context);
        });

        Log::info('canary');
        $this->postJson('/v1/auth/code', ['email' => self::EMAIL])->assertStatus(202);
        $this->verify(self::EMAIL, 'sbagliato')->assertStatus(422);
        $this->verify(self::EMAIL, self::CODE)->assertOk();
        for ($i = 0; $i < 5; $i++) {
            $this->verify(self::EMAIL, 'sbagliato')->assertStatus(422);
        }

        $dump = implode("\n", $logged);
        $this->assertStringContainsString('canary', $dump);
        $this->assertStringNotContainsString(self::CODE, $dump);
        $this->assertStringNotContainsString(self::EMAIL, $dump);
        $this->assertStringNotContainsString((string) config('sterlinaoro.review_code_hash'), $dump);
    }

    public function test_invalid_review_hash_fails_closed_without_leaking(): void
    {
        foreach (['482915', '$2y$12$troncato', password_hash(self::CODE, PASSWORD_ARGON2I)] as $badHash) {
            config(['sterlinaoro.review_email' => self::EMAIL, 'sterlinaoro.review_code_hash' => $badHash]);
            // L'avviso e' limitato a uno per finestra (S2): a ogni giro si riparte da una finestra nuova.
            Cache::forget(ReviewAccess::HASH_WARNING_KEY);
            Mail::fake();
            $logged = [];
            Log::listen(function ($event) use (&$logged) {
                $logged[] = $event->level.' '.$event->message.' '.json_encode($event->context);
            });

            Log::info('canary');
            $this->verify(self::EMAIL, self::CODE)->assertStatus(422)->assertExactJson(['error' => 'codice_non_valido']);
            $this->postJson('/v1/auth/code', ['email' => self::EMAIL])->assertStatus(202);

            // Hash non valido ma configurato: la richiesta del codice segue il percorso normale (R45).
            Mail::assertSentCount(1);
            $this->assertSame(0, User::count());
            $dump = implode("
", $logged);
            $this->assertStringContainsString('canary', $dump);
            $this->assertStringContainsString('warning', $dump);
            $this->assertStringNotContainsString(self::CODE, $dump);
            $this->assertStringNotContainsString($badHash, $dump);
            $this->assertStringNotContainsString(self::EMAIL, $dump);
        }
    }

    public function test_review_hash_with_dollar_signs_works_when_loaded_from_env_file(): void
    {
        $hash = password_hash(self::CODE, PASSWORD_BCRYPT);
        $this->assertStringContainsString('$', $hash);

        // Tra apici singoli l'hash arriva intatto alla config (precauzione: phpdotenv interpola solo `${...}`).
        $parsed = Dotenv::parse("STO_REVIEW_CODE_HASH='{$hash}'\n");
        $this->assertSame($hash, $parsed['STO_REVIEW_CODE_HASH']);

        config(['sterlinaoro.review_email' => self::EMAIL, 'sterlinaoro.review_code_hash' => $parsed['STO_REVIEW_CODE_HASH']]);
        $this->verify(self::EMAIL, self::CODE)->assertOk();
    }
}
