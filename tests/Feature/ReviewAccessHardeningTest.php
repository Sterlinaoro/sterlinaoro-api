<?php

namespace Tests\Feature;

use App\Auth\ReviewAccess;
use App\Mail\LoginCodeMail;
use App\Models\User;
use Illuminate\Cache\Events\WritingKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** S2: accesso dei revisori indistinguibile nei tempi, limite atomico, avviso unico, pulizia a fine revisione. */
class ReviewAccessHardeningTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'revisore@example.it';

    private const CODE = '482915';

    private string $hashVero;

    protected function setUp(): void
    {
        parent::setUp();
        $this->hashVero = password_hash(self::CODE, PASSWORD_BCRYPT);
        config(['sterlinaoro.review_email' => self::EMAIL, 'sterlinaoro.review_code_hash' => $this->hashVero]);
    }

    private function verify(string $email, string $code)
    {
        return $this->postJson('/v1/auth/verify', ['email' => $email, 'richiesta' => str_repeat('a', 32), 'codice' => $code, 'accetto_termini' => true]);
    }

    /** Conta i Hash::check per hash controllato. @return array{vero: int, fisso: int, altri: int} */
    private function contaHashCheck(): \ArrayObject
    {
        $conteggi = new \ArrayObject(['vero' => 0, 'fisso' => 0, 'altri' => 0]);
        Hash::partialMock()->shouldReceive('check')->andReturnUsing(function ($valore, $hash) use ($conteggi) {
            $conteggi[match ($hash) {
                $this->hashVero => 'vero',
                ReviewAccess::HASH_FISSO => 'fisso',
                default => 'altri',
            }]++;

            return password_verify($valore, $hash);
        });

        return $conteggi;
    }

    /**
     * Produzione, 16/12: 6 codici sbagliati in parallelo all'inizio della finestra lasciavano il contatore a 3, cioe' 6
     * controlli sull'hash vero. RateLimiter::increment, quando un'altra richiesta ha appena creato il contatore e il
     * proprio incremento restituisce 1, lo riscrive a 1 con put e cancella gli incrementi arrivati nel frattempo.
     * La richiesta concorrente si simula nell'istante di quella riscrittura (evento WritingKey del contatore): un
     * contatore che si limita a incrementare non riscrive mai e non perde nulla.
     */
    public function test_a_concurrent_attempt_is_not_lost_at_the_start_of_the_window(): void
    {
        // Un'altra richiesta ha appena creato il contatore (a 0) e non l'ha ancora incrementato.
        Cache::add('review-login', 0, 900);
        $concorrenti = 0;
        Event::listen(WritingKey::class, function (WritingKey $e) use (&$concorrenti) {
            if ($e->key === 'review-login' && $concorrenti === 0) {
                $concorrenti++;
                Cache::increment('review-login'); // l'incremento dell'altra richiesta
            }
        });

        $this->assertFalse(app(ReviewAccess::class)->verify('000000'));

        $this->assertSame(1 + $concorrenti, RateLimiter::attempts('review-login'));
    }

    public function test_never_more_than_five_checks_on_the_real_hash_per_window(): void
    {
        $conteggi = $this->contaHashCheck();

        for ($i = 0; $i < 9; $i++) {
            $this->verify(self::EMAIL, '00000'.$i)->assertStatus(422);
        }

        $this->assertSame(5, $conteggi['vero']);
        // Ogni tentativo fa comunque un solo controllo bcrypt: oltre il limite contro l'hash fisso, cosi i tempi non cambiano.
        $this->assertSame(4, $conteggi['fisso']);
        $this->assertSame(0, $conteggi['altri']);

        // Il codice giusto, a limite raggiunto, resta rifiutato senza toccare l'hash vero.
        $this->verify(self::EMAIL, self::CODE)->assertStatus(422);
        $this->assertSame(5, $conteggi['vero']);
    }

    public function test_normal_emails_also_check_against_the_fixed_hash(): void
    {
        $conteggi = $this->contaHashCheck();

        $this->verify('mario@example.it', '123456')->assertStatus(422);

        $this->assertSame(1, $conteggi['fisso']);
        $this->assertSame(0, $conteggi['vero']);
        $this->assertSame('bcrypt', password_get_info(ReviewAccess::HASH_FISSO)['algoName']);
        $this->assertFalse(password_verify('123456', ReviewAccess::HASH_FISSO));
    }

    public static function accessoSpento(): array
    {
        return ['senza email' => [null, true], 'senza hash' => [self::EMAIL, false], 'entrambi vuoti' => ['', false]];
    }

    #[DataProvider('accessoSpento')]
    public function test_with_review_access_off_a_normal_email_makes_no_bcrypt_check(?string $email, bool $conHash): void
    {
        config(['sterlinaoro.review_email' => $email, 'sterlinaoro.review_code_hash' => $conHash ? $this->hashVero : null]);
        $conteggi = $this->contaHashCheck();

        $this->verify('mario@example.it', '123456')->assertStatus(422);

        $this->assertSame(['vero' => 0, 'fisso' => 0, 'altri' => 0], $conteggi->getArrayCopy());
    }

    public function test_the_parity_check_uses_the_cost_of_the_real_hash(): void
    {
        $costo4 = password_hash(self::CODE, PASSWORD_BCRYPT, ['cost' => 4]);
        config(['sterlinaoro.review_code_hash' => $costo4]);
        $costi = [];
        Hash::partialMock()->shouldReceive('check')->andReturnUsing(function ($valore, $hash) use (&$costi) {
            $costi[] = password_get_info($hash)['options']['cost'];

            return password_verify($valore, $hash);
        });

        $this->verify('mario@example.it', '123456')->assertStatus(422);

        $this->assertSame([4], $costi);
    }

    public function test_auth_code_for_review_follows_the_normal_path_row_and_mail(): void
    {
        Mail::fake();

        $this->postJson('/v1/auth/code', ['email' => 'mario@example.it'])->assertStatus(202);
        $this->postJson('/v1/auth/code', ['email' => self::EMAIL])->assertStatus(202);

        // Stesso lavoro: una riga e una LoginCodeMail per ciascuno, anche per l'email dei revisori.
        $this->assertSame(2, DB::table('login_codes')->count());
        $this->assertSame(1, DB::table('login_codes')->where('email', self::EMAIL)->count());
        Mail::assertSent(LoginCodeMail::class, 2);
        Mail::assertSent(LoginCodeMail::class, fn ($m) => $m->hasTo(self::EMAIL));
    }

    public function test_review_email_signs_in_only_with_the_fixed_code_not_the_emailed_one(): void
    {
        Mail::fake();
        $richiesta = $this->postJson('/v1/auth/code', ['email' => self::EMAIL])->assertStatus(202)->json('richiesta');
        $inviato = Mail::sent(LoginCodeMail::class)->first()->code;
        $this->assertNotSame(self::CODE, $inviato);

        $this->postJson('/v1/auth/verify', ['email' => self::EMAIL, 'richiesta' => $richiesta, 'codice' => $inviato, 'accetto_termini' => true])
            ->assertStatus(422)->assertExactJson(['error' => 'codice_non_valido']);
        $this->assertSame(0, User::count());

        $this->postJson('/v1/auth/verify', ['email' => self::EMAIL, 'richiesta' => $richiesta, 'codice' => self::CODE, 'accetto_termini' => true])
            ->assertOk();
    }

    public function test_invalid_hash_warning_is_logged_once_per_window(): void
    {
        config(['sterlinaoro.review_code_hash' => '482915']);
        $avvisi = 0;
        Log::spy();
        Log::shouldReceive('warning')->andReturnUsing(function ($message) use (&$avvisi) {
            $avvisi += str_contains($message, 'non è un hash bcrypt valido') ? 1 : 0;
        });

        for ($i = 0; $i < 4; $i++) {
            $this->verify(self::EMAIL, self::CODE)->assertStatus(422);
        }
        $this->assertSame(1, $avvisi);

        $this->travel(16)->minutes();
        $this->verify(self::EMAIL, self::CODE)->assertStatus(422);
        $this->assertSame(2, $avvisi);
    }

    public function test_cleanup_deletes_the_review_account_with_its_tokens(): void
    {
        $revisore = User::create(['email' => self::EMAIL, 'terms_accepted_at' => now()]);
        $revisore->createToken('app');
        $revisore->createToken('app');
        $altro = User::create(['email' => 'mario@example.it', 'terms_accepted_at' => now()]);
        $altro->createToken('app');

        $this->artisan('review:cleanup')->expectsOutput('Account dei revisori cancellati: 1')->assertSuccessful();

        $this->assertSame(['mario@example.it'], User::pluck('email')->all());
        $this->assertSame(1, DB::table('personal_access_tokens')->count());

        $this->artisan('review:cleanup')->expectsOutput('Account dei revisori cancellati: 0')->assertSuccessful();
        $this->assertSame(1, User::count());
    }

    public function test_cleanup_with_no_review_email_configured_deletes_nothing(): void
    {
        config(['sterlinaoro.review_email' => '']);
        User::create(['email' => 'mario@example.it', 'terms_accepted_at' => now()]);

        $this->artisan('review:cleanup')->expectsOutput('Account dei revisori cancellati: 0')->assertSuccessful();
        $this->assertSame(1, User::count());
    }
}
