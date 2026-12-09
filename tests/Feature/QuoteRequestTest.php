<?php

namespace Tests\Feature;

use App\Models\User;
use App\Quotes\QuoteNotificationMail;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class QuoteRequestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sterlinaoro.zoho.client_id' => 'cid', 'sterlinaoro.zoho.client_secret' => 'sec',
            'sterlinaoro.zoho.refresh_token' => 'rt']);
        Cache::flush();
    }

    private function auth(?User $user = null): array
    {
        $user ??= User::factory()->create();

        return ['Authorization' => 'Bearer '.$user->createToken('app')->plainTextToken];
    }

    private function body(array $over = []): array
    {
        return array_merge([
            'tipo' => 'vendo',
            'voci' => [['descrizione' => 'Sterlina Nuovo Conio', 'quantita' => 2, 'fino_g' => 7.3224]],
            'testo_libero' => null,
            'nome' => 'Mario', 'cognome' => 'Rossi', 'telefono' => '+39 333 1234567', 'citta' => 'Roma',
            'consenso' => true,
        ], $over);
    }

    private function zohoOk(): void
    {
        Http::fake([
            'accounts.zoho.eu/*' => Http::response(['access_token' => 'tok']),
            'www.zohoapis.eu/*' => Http::response(['data' => [['code' => 'SUCCESS', 'details' => ['id' => '999']]]], 201),
        ]);
    }

    private function zohoDown(): void
    {
        Http::fake([
            'accounts.zoho.eu/*' => Http::response(['access_token' => 'tok']),
            'www.zohoapis.eu/*' => Http::response(['x' => 1], 500),
        ]);
    }

    public function test_creates_lead_and_sends_email(): void
    {
        $this->zohoOk();
        Mail::fake();
        $user = User::factory()->create();

        $this->postJson('/v1/quote-requests', $this->body(), $this->auth($user))
            ->assertCreated()->assertExactJson(['stato' => 'ricevuta']);

        $this->assertDatabaseHas('quote_requests', ['user_id' => $user->id, 'status' => 'lead_creato', 'zoho_lead_id' => '999']);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/crm/v6/Leads')
            && $r->hasHeader('Authorization', 'Zoho-oauthtoken tok')
            && $r['trigger'] === ['workflow']
            && $r['data'][0]['Lead_Source'] === 'App'
            && $r['data'][0]['Email'] === $user->email);
        Mail::assertSent(QuoteNotificationMail::class, function (QuoteNotificationMail $m) {
            $m->assertTo('servizioclienti@sterlinaoro.it');

            return str_contains($m->render(), 'https://crm.zoho.eu/crm/org/tab/Leads/999')
                && str_contains($m->render(), "Nuova richiesta di quotazione ricevuta dall'app.")
                && $m->envelope()->subject === '[SterlinaOro App] Nuova richiesta — Vendita — Mario Rossi';
        });
    }

    public function test_zoho_401_refreshes_token_and_retries_once(): void
    {
        Cache::put('zoho.access_token', 'vecchio', 3000);
        Http::fake([
            'accounts.zoho.eu/*' => Http::response(['access_token' => 'nuovo']),
            'www.zohoapis.eu/*' => Http::sequence()
                ->push(['code' => 'INVALID_TOKEN'], 401)
                ->push(['data' => [['code' => 'SUCCESS', 'details' => ['id' => '555']]]], 201),
        ]);
        Mail::fake();

        $this->postJson('/v1/quote-requests', $this->body(), $this->auth())->assertCreated();

        $this->assertDatabaseHas('quote_requests', ['status' => 'lead_creato', 'zoho_lead_id' => '555']);
        Http::assertSentCount(3);
    }

    public function test_zoho_failure_still_emails_with_warning(): void
    {
        $this->zohoDown();
        Mail::fake();

        $this->postJson('/v1/quote-requests', $this->body(), $this->auth())->assertCreated();

        $this->assertDatabaseHas('quote_requests', ['status' => 'lead_non_creato', 'zoho_lead_id' => null]);
        Mail::assertSent(QuoteNotificationMail::class, fn (QuoteNotificationMail $m) => str_contains($m->envelope()->subject, 'LEAD NON IN ZOHO')
            && str_contains($m->render(), 'Lead NON creato su Zoho CRM'));
    }

    public function test_incomplete_zoho_config_logs_warning_and_still_emails(): void
    {
        config(['sterlinaoro.zoho.refresh_token' => null]);
        Http::fake();
        Mail::fake();
        $warnings = [];
        Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$warnings) {
            if ($e->level === 'warning') {
                $warnings[] = $e->message.' '.json_encode($e->context);
            }
        });

        $this->postJson('/v1/quote-requests', $this->body(), $this->auth())->assertCreated();

        Http::assertNothingSent();
        $this->assertDatabaseHas('quote_requests', ['status' => 'lead_non_creato']);
        Mail::assertSent(QuoteNotificationMail::class);
        $this->assertCount(1, array_filter($warnings, fn ($w) => str_contains($w, 'configurazione Zoho incompleta')));
        foreach ($warnings as $w) {
            $this->assertStringNotContainsString('cid', $w);
            $this->assertStringNotContainsString('sec', $w);
        }
    }

    public function test_both_fail_returns_502(): void
    {
        $this->zohoDown();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));

        $this->postJson('/v1/quote-requests', $this->body(), $this->auth())
            ->assertStatus(502)->assertExactJson(['error' => 'invio_non_riuscito']);

        $this->assertDatabaseCount('quote_requests', 0);
    }

    public function test_email_failure_with_lead_still_201(): void
    {
        $this->zohoOk();
        Mail::shouldReceive('to')->andThrow(new \RuntimeException('smtp down'));

        $this->postJson('/v1/quote-requests', $this->body(), $this->auth())->assertCreated();
        $this->assertDatabaseHas('quote_requests', ['status' => 'lead_creato']);
    }

    public function test_requires_items_or_free_text(): void
    {
        $this->zohoOk();
        Mail::fake();
        $this->postJson('/v1/quote-requests', $this->body(['voci' => [], 'testo_libero' => null]), $this->auth())
            ->assertStatus(422);
        $this->postJson('/v1/quote-requests', $this->body(['voci' => [], 'testo_libero' => 'Voglio vendere']), $this->auth())
            ->assertCreated();
    }

    public function test_requires_auth_and_consent_and_city(): void
    {
        $this->postJson('/v1/quote-requests', $this->body())->assertUnauthorized();
        $this->postJson('/v1/quote-requests', $this->body(['consenso' => false]), $this->auth())->assertStatus(422);
        $this->postJson('/v1/quote-requests', $this->body(['citta' => '']), $this->auth())->assertStatus(422);
    }

    public function test_no_request_content_is_stored(): void
    {
        $this->zohoOk();
        Mail::fake();
        $this->postJson('/v1/quote-requests', $this->body(), $this->auth())->assertCreated();

        $this->assertEqualsCanonicalizing(
            ['id', 'user_id', 'status', 'zoho_lead_id', 'created_at', 'idempotency_key_hash'],
            Schema::getColumnListing('quote_requests')
        );
        foreach ((array) DB::table('quote_requests')->first() as $value) {
            $this->assertStringNotContainsString('333', (string) $value);
        }
    }

    public function test_rate_limit_5_per_hour(): void
    {
        $this->zohoOk();
        Mail::fake();
        $headers = $this->auth();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/v1/quote-requests', $this->body(), $headers)->assertCreated();
        }
        $this->postJson('/v1/quote-requests', $this->body(), $headers)->assertStatus(429);
    }

    public function test_validation_messages_are_in_italian(): void
    {
        $body = $this->body();
        unset($body['nome']);

        $this->postJson('/v1/quote-requests', $body, $this->auth())
            ->assertStatus(422)
            ->assertJsonPath('errors.nome.0', 'Il campo nome è obbligatorio.');
    }

    /** S-20..S-26 (testi approvati il 9/12), alla lettera. */
    public static function approvedValidationMessages(): array
    {
        return [
            'S-20 obbligatorio' => [['nome' => ''], 'nome', 'Il campo nome è obbligatorio.'],
            'S-21 nome troppo lungo' => [['nome' => str_repeat('a', 61)], 'nome', 'Il campo nome non può superare 60 caratteri.'],
            'S-21 descrizione troppo lunga' => [['voci' => [['descrizione' => str_repeat('a', 121), 'quantita' => 1]]], 'voci.0.descrizione', 'Il campo descrizione non può superare 120 caratteri.'],
            'S-21 testo libero' => [['testo_libero' => str_repeat('a', 1001)], 'testo_libero', 'Il testo non può superare 1000 caratteri.'],
            'S-22 telefono' => [['telefono' => 'abc'], 'telefono', 'Il telefono non è valido: usa solo cifre, spazi e +, da 6 a 20 caratteri.'],
            'S-23 quantita testo' => [['voci' => [['descrizione' => 'x', 'quantita' => 'tre']]], 'voci.0.quantita', 'La quantità deve essere un numero intero da 1 a 10000.'],
            'S-23 quantita zero' => [['voci' => [['descrizione' => 'x', 'quantita' => 0]]], 'voci.0.quantita', 'La quantità deve essere un numero intero da 1 a 10000.'],
            'S-23 quantita troppo alta' => [['voci' => [['descrizione' => 'x', 'quantita' => 10001]]], 'voci.0.quantita', 'La quantità deve essere un numero intero da 1 a 10000.'],
            'S-24 troppe voci' => [['voci' => array_fill(0, 31, ['descrizione' => 'x', 'quantita' => 1])], 'voci', 'Puoi inviare al massimo 30 voci per richiesta.'],
            'S-25 tipo' => [['tipo' => 'regalo'], 'tipo', 'Scegli se vuoi vendere o comprare.'],
            'S-26 consenso' => [['consenso' => false], 'consenso', 'Devi accettare l\'informativa sulla privacy per continuare.'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('approvedValidationMessages')]
    public function test_approved_validation_messages(array $over, string $field, string $message): void
    {
        $response = $this->postJson('/v1/quote-requests', $this->body($over), $this->auth())->assertStatus(422);

        // La chiave del campo contiene punti (voci.0.quantita): si legge direttamente dall'array.
        $this->assertSame($message, $response->json('errors')[$field][0] ?? null);
    }

    private const KEY = '3f2b8c1e-5a47-4d0e-9b6a-1c2d3e4f5a6b';
    private const KEY2 = '9a1c7e55-0b3d-4f8a-8c2e-7d6f5e4d3c2b';

    public function test_same_key_creates_one_lead_and_one_email(): void
    {
        $this->zohoOk();
        Mail::fake();
        $headers = $this->auth() + ['Idempotency-Key' => self::KEY];

        $this->postJson('/v1/quote-requests', $this->body(), $headers)
            ->assertCreated()->assertExactJson(['stato' => 'ricevuta']);
        $this->postJson('/v1/quote-requests', $this->body(), $headers)
            ->assertOk()->assertExactJson(['stato' => 'ricevuta', 'ripetuta' => true]);

        Http::assertSentCount(2); // un token e un solo lead
        Mail::assertSentCount(1);
        $this->assertDatabaseCount('quote_requests', 1);
    }

    public function test_different_keys_create_two_leads(): void
    {
        $this->zohoOk();
        Mail::fake();
        $auth = $this->auth();

        $this->postJson('/v1/quote-requests', $this->body(), $auth + ['Idempotency-Key' => self::KEY])->assertCreated();
        $this->postJson('/v1/quote-requests', $this->body(), $auth + ['Idempotency-Key' => self::KEY2])->assertCreated();

        Mail::assertSentCount(2);
        $this->assertDatabaseCount('quote_requests', 2);
    }

    public function test_invalid_key_is_rejected(): void
    {
        $this->zohoOk();
        Mail::fake();

        $this->postJson('/v1/quote-requests', $this->body(), $this->auth() + ['Idempotency-Key' => 'abc'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('idempotency_key');

        Mail::assertNothingSent();
        $this->assertDatabaseCount('quote_requests', 0);
    }

    public function test_after_502_the_same_key_can_be_retried(): void
    {
        $headers = $this->auth() + ['Idempotency-Key' => self::KEY];

        $this->zohoDown();
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('smtp down'));
        $this->postJson('/v1/quote-requests', $this->body(), $headers)->assertStatus(502);
        $this->assertDatabaseCount('quote_requests', 0);

        Http::swap(new \Illuminate\Http\Client\Factory());
        Cache::flush();
        $this->zohoOk();
        Mail::shouldReceive('to')->once()->andReturn(\Mockery::mock(['send' => null]));
        $this->postJson('/v1/quote-requests', $this->body(), $headers)
            ->assertCreated()->assertExactJson(['stato' => 'ricevuta']);
        $this->assertDatabaseHas('quote_requests', ['status' => 'lead_creato']);
    }

    public function test_key_is_stored_only_as_hash(): void
    {
        $this->zohoOk();
        Mail::fake();
        $key = strtoupper(self::KEY);

        $this->postJson('/v1/quote-requests', $this->body(), $this->auth() + ['Idempotency-Key' => $key])->assertCreated();

        $row = DB::table('quote_requests')->first();
        $this->assertSame(hash('sha256', strtolower($key)), $row->idempotency_key_hash);
        foreach ((array) $row as $value) {
            $this->assertStringNotContainsStringIgnoringCase(self::KEY, (string) $value);
        }
    }

    public function test_same_key_of_another_user_does_not_block(): void
    {
        $this->zohoOk();
        Mail::fake();

        $this->postJson('/v1/quote-requests', $this->body(), $this->auth() + ['Idempotency-Key' => self::KEY])->assertCreated();
        $this->app['auth']->forgetGuards(); // la guardia Sanctum tiene in cache il primo utente
        $this->postJson('/v1/quote-requests', $this->body(), $this->auth() + ['Idempotency-Key' => self::KEY])->assertCreated();

        Mail::assertSentCount(2);
    }

    public function test_stale_in_progress_row_does_not_block_forever(): void
    {
        $this->zohoOk();
        Mail::fake();
        $user = User::factory()->create();
        DB::table('quote_requests')->insert([
            'user_id' => $user->id, 'status' => 'in_corso',
            'idempotency_key_hash' => hash('sha256', self::KEY),
            'created_at' => now()->subMinutes(11),
        ]);

        $this->postJson('/v1/quote-requests', $this->body(), $this->auth($user) + ['Idempotency-Key' => self::KEY])
            ->assertCreated();
        Mail::assertSentCount(1);
        $this->assertDatabaseCount('quote_requests', 1);
        $this->assertDatabaseHas('quote_requests', ['status' => 'lead_creato']);
    }

    public function test_recent_in_progress_row_answers_409_without_zoho_or_email(): void
    {
        $this->zohoOk();
        Mail::fake();
        $user = User::factory()->create();
        DB::table('quote_requests')->insert([
            'user_id' => $user->id, 'status' => 'in_corso',
            'idempotency_key_hash' => hash('sha256', self::KEY),
            'created_at' => now()->subMinutes(2),
        ]);

        $this->postJson('/v1/quote-requests', $this->body(), $this->auth($user) + ['Idempotency-Key' => self::KEY])
            ->assertStatus(409)->assertExactJson(['stato' => 'in_corso']);
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_completed_row_older_than_10_minutes_is_still_repeated(): void
    {
        $this->zohoOk();
        Mail::fake();
        $user = User::factory()->create();
        DB::table('quote_requests')->insert([
            'user_id' => $user->id, 'status' => 'lead_creato', 'zoho_lead_id' => '1',
            'idempotency_key_hash' => hash('sha256', self::KEY),
            'created_at' => now()->subMinutes(30),
        ]);

        $this->postJson('/v1/quote-requests', $this->body(), $this->auth($user) + ['Idempotency-Key' => self::KEY])
            ->assertOk()->assertExactJson(['stato' => 'ricevuta', 'ripetuta' => true]);
        Mail::assertNothingSent();
        Http::assertNothingSent();
    }

    public function test_blank_key_is_rejected(): void
    {
        $this->zohoOk();
        Mail::fake();
        $auth = $this->auth();

        foreach (['', '   '] as $blank) {
            $this->postJson('/v1/quote-requests', $this->body(), $auth + ['Idempotency-Key' => $blank])
                ->assertStatus(422)->assertJsonValidationErrors('idempotency_key');
        }
        Mail::assertNothingSent();
        $this->assertDatabaseCount('quote_requests', 0);
    }
}
