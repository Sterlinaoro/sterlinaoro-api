<?php

namespace Tests\Feature;

use App\Auth\LoginCodeService;
use App\Jobs\SendAccountDeletionCode;
use App\Mail\AccountDeletionCodeMail;
use App\Models\User;
use App\Support\ChiaveLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class AccountDeletionPageTest extends TestCase
{
    use RefreshDatabase;

    private const SENT = "Se l'indirizzo è registrato, ti abbiamo inviato un codice.";

    public function test_page_shows_email_form_and_explanation(): void
    {
        $this->get('/cancella-account')
            ->assertOk()
            ->assertSee('lang="it"', false)
            ->assertSee('noindex', false)
            ->assertSee('180 giorni')
            ->assertSee('name="email"', false);
    }

    public function test_welcome_route_is_gone(): void
    {
        $this->get('/')->assertNotFound();
    }

    public function test_full_flow_deletes_account(): void
    {
        Mail::fake();
        Queue::fake();
        $user = User::factory()->create(['email' => 'mario@example.it']);
        $user->createToken('app');
        $user->quoteRequests()->create(['status' => 'lead_non_creato', 'created_at' => now()]);

        $this->post('/cancella-account/codice', ['email' => ' Mario@Example.IT '])
            ->assertOk()->assertSee(self::SENT);
        Queue::assertPushed(SendAccountDeletionCode::class, 1);
        Queue::pushed(SendAccountDeletionCode::class)->first()->handle(app(LoginCodeService::class));

        $code = Mail::sent(AccountDeletionCodeMail::class)->first()->code;

        $this->post('/cancella-account/conferma', ['email' => 'mario@example.it', 'codice' => $code])
            ->assertOk()->assertSee('Account cancellato.');

        $this->assertDatabaseMissing('users', ['email' => 'mario@example.it']);
        $this->assertDatabaseCount('personal_access_tokens', 0);
        $this->assertDatabaseCount('quote_requests', 0);
        $this->assertDatabaseCount('login_codes', 0);
    }

    public function test_known_and_unknown_emails_each_push_one_job_and_send_nothing_during_the_request(): void
    {
        Mail::fake();
        Queue::fake();
        User::factory()->create(['email' => 'mario@example.it']);

        $known = $this->post('/cancella-account/codice', ['email' => 'mario@example.it']);
        $unknown = $this->post('/cancella-account/codice', ['email' => 'nessuno@example.it']);

        $known->assertOk()->assertSee(self::SENT);
        $unknown->assertOk()->assertSee(self::SENT);
        Queue::assertPushed(SendAccountDeletionCode::class, 2);
        Queue::assertPushed(SendAccountDeletionCode::class, fn ($j) => $j->email === 'mario@example.it');
        Queue::assertPushed(SendAccountDeletionCode::class, fn ($j) => $j->email === 'nessuno@example.it');
        Mail::assertNothingSent();
        $this->assertDatabaseCount('login_codes', 0);
    }

    public function test_registered_and_unregistered_responses_are_identical(): void
    {
        Queue::fake();
        User::factory()->create(['email' => 'mario@example.it']);

        $normalize = fn (string $body, string $email) => preg_replace(
            '/name="_token" value="[^"]*"/', '', str_replace($email, 'EMAIL', $body)
        );
        $known = $this->post('/cancella-account/codice', ['email' => 'mario@example.it']);
        $unknown = $this->post('/cancella-account/codice', ['email' => 'nessuno@example.it']);

        $this->assertSame($known->getStatusCode(), $unknown->getStatusCode());
        $this->assertSame(
            $normalize($known->getContent(), 'mario@example.it'),
            $normalize($unknown->getContent(), 'nessuno@example.it')
        );
    }

    public function test_wrong_code_does_not_delete(): void
    {
        Mail::fake();
        Queue::fake();
        User::factory()->create(['email' => 'mario@example.it']);
        $this->post('/cancella-account/codice', ['email' => 'mario@example.it']);
        Queue::pushed(SendAccountDeletionCode::class)->first()->handle(app(LoginCodeService::class));
        $code = Mail::sent(AccountDeletionCodeMail::class)->first()->code;
        $wrong = $code === '000000' ? '111111' : '000000';

        $this->post('/cancella-account/conferma', ['email' => 'mario@example.it', 'codice' => $wrong])
            ->assertOk()->assertSee('Codice non valido o scaduto.')->assertDontSee('Account cancellato.');

        $this->assertDatabaseHas('users', ['email' => 'mario@example.it']);
    }

    public function test_confirm_for_unknown_user_fails_without_deleting(): void
    {
        $this->post('/cancella-account/conferma', ['email' => 'nessuno@example.it', 'codice' => '123456'])
            ->assertOk()->assertSee('Codice non valido o scaduto.');
    }

    public function test_confirm_does_the_same_work_for_registered_and_unregistered_emails(): void
    {
        // Flusso reale della pagina, ciascuna email nella sua sessione: richiesta del codice, job accodato, conferma
        // sbagliata. Stessa risposta e stesso lavoro sul database; l'email parte solo per l'account registrato.
        Mail::fake();
        Queue::fake();
        User::factory()->create(['email' => 'mario@example.it']);
        $normalizza = fn (string $body, string $email) => preg_replace(
            '/name="_token" value="[^"]*"/', '', str_replace($email, 'EMAIL', $body)
        );
        $corpi = [];

        foreach (['mario@example.it', 'nessuno@example.it'] as $email) {
            $this->flushSession();
            $this->post('/cancella-account/codice', ['email' => $email])->assertOk();
            Queue::pushed(SendAccountDeletionCode::class, fn ($j) => $j->email === $email)
                ->first()->handle(app(LoginCodeService::class));

            $corpi[$email] = $this->post('/cancella-account/conferma', ['email' => $email, 'codice' => '000000'])
                ->assertOk()->assertSee('Codice non valido o scaduto.')->assertDontSee('Account cancellato.')
                ->getContent();

            $riga = DB::table('login_codes')->where('email', $email)->first();
            $this->assertNotNull($riga);
            $this->assertNotNull($riga->richiesta_hash);
            $this->assertContains((int) $riga->attempts, [0, 1]); // 0 solo se '000000' fosse il codice vero
        }

        $this->assertSame(
            $normalizza($corpi['mario@example.it'], 'mario@example.it'),
            $normalizza($corpi['nessuno@example.it'], 'nessuno@example.it')
        );
        Mail::assertSent(AccountDeletionCodeMail::class, 1);
        Mail::assertSent(AccountDeletionCodeMail::class, fn ($m) => $m->hasTo('mario@example.it'));
        $this->assertDatabaseCount('users', 1);
    }

    public function test_deletion_page_does_not_reveal_account_existence_via_cap(): void
    {
        Mail::fake();
        Queue::fake();
        User::factory()->create(['email' => 'mario@example.it']);
        $ip = 0;

        foreach (['mario@example.it', 'nessuno@example.it'] as $email) {
            for ($giro = 0; $giro < 4; $giro++) {
                // Un IP diverso per ogni giro: il limite di 30 verifiche all'ora per IP non interferisce.
                $server = ['REMOTE_ADDR' => '192.0.2.'.(++$ip)];
                $this->flushSession();
                $this->withServerVariables($server)->post('/cancella-account/codice', ['email' => $email])->assertOk();
                Queue::pushed(SendAccountDeletionCode::class, fn ($j) => $j->email === $email)
                    ->last()->handle(app(LoginCodeService::class));
                for ($i = 0; $i < 5; $i++) {
                    $this->withServerVariables($server)
                        ->post('/cancella-account/conferma', ['email' => $email, 'codice' => '000000'])->assertOk();
                }
            }

            // Si azzera il limite orario per email delle richieste di codice (5/h): il 429 deve venire dal tetto di errori.
            $chiaveThrottle = md5('auth-code'.ChiaveLimiter::per('email', $email));
            $this->assertGreaterThan(0, RateLimiter::attempts($chiaveThrottle));
            RateLimiter::clear($chiaveThrottle);

            // Tetto raggiunto allo stesso modo per entrambe: 429 sulla richiesta di codice della pagina.
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.(++$ip)])
                ->post('/cancella-account/codice', ['email' => $email])->assertStatus(429);
            // Il tetto della pagina e' solo della pagina: l'accesso dall'app resta possibile, in entrambi i casi.
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.(++$ip)])
                ->postJson('/v1/auth/code', ['email' => $email])->assertStatus(202);
        }
    }

    /** Form action e risorse sono relativi: non seguono lo schema (http/https) della richiesta e la CSP `'self'` li accetta. */
    public function test_pages_use_relative_urls_for_forms_and_resources(): void
    {
        Queue::fake();
        $pagine = [
            'modulo email' => $this->get('/cancella-account'),
            'modulo codice' => $this->post('/cancella-account/codice', ['email' => 'mario@example.it']),
        ];
        for ($i = 0; $i < 5; $i++) {
            $this->post('/cancella-account/codice', ['email' => 'mario@example.it']);
        }
        $pagine['429'] = $this->post('/cancella-account/codice', ['email' => 'mario@example.it'])->assertStatus(429);

        foreach ($pagine as $nome => $risposta) {
            $html = $risposta->getContent();
            $this->assertSame(0, preg_match('/(?:href|action|src)="(?:https?:)?\/\//i', $html), "{$nome}: URL assoluto");
            $this->assertStringContainsString('href="/pagina.css"', $html, $nome);
        }
        $this->assertStringContainsString('action="/cancella-account/codice"', $pagine['modulo email']->getContent());
        $this->assertStringContainsString('action="/cancella-account/conferma"', $pagine['modulo codice']->getContent());
    }

    public function test_invalid_email_is_rejected(): void
    {
        Queue::fake();
        $this->post('/cancella-account/codice', ['email' => 'non-una-email'])
            ->assertOk()->assertSee('indirizzo email valido')->assertDontSee(self::SENT);
        Queue::assertNothingPushed();
    }

    public function test_over_the_limit_the_code_route_answers_429_with_the_italian_page(): void
    {
        Queue::fake();
        for ($i = 0; $i < 5; $i++) {
            $this->post('/cancella-account/codice', ['email' => 'mario@example.it'])->assertOk();
        }

        $this->post('/cancella-account/codice', ['email' => 'mario@example.it'])
            ->assertStatus(429)
            ->assertSee('lang="it"', false)
            ->assertSee('<title>Troppi tentativi – SterlinaOro</title>', false)
            ->assertSee('<h1>Troppi tentativi</h1>', false)
            ->assertSee('Hai fatto troppi tentativi. Per sicurezza, riprova più tardi.', false)
            ->assertDontSee('tra circa un', false)
            ->assertSee('Torna alla pagina di cancellazione')
            ->assertSee('href="/cancella-account"', false)
            ->assertDontSee('Too Many Requests');
    }

    public function test_over_the_limit_the_confirm_route_answers_429_with_the_italian_page(): void
    {
        for ($i = 0; $i < 30; $i++) {
            $this->post('/cancella-account/conferma', ['email' => 'mario@example.it', 'codice' => '000000'])->assertOk();
        }

        $this->post('/cancella-account/conferma', ['email' => 'mario@example.it', 'codice' => '000000'])
            ->assertStatus(429)
            ->assertSee('Troppi tentativi')
            ->assertDontSee('Too Many Requests');
    }

    public function test_csrf_is_enforced(): void
    {
        // Il middleware CSRF si disattiva da solo quando l'app gira in ambiente di test.
        $this->app['env'] = 'production';
        $this->post('/cancella-account/codice', ['email' => 'mario@example.it'])->assertStatus(419);
    }
}
