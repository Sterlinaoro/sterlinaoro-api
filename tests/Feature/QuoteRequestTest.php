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
            ['id', 'user_id', 'status', 'zoho_lead_id', 'created_at'],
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
}
