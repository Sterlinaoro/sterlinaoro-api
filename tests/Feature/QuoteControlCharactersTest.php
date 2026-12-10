<?php

namespace Tests\Feature;

use App\Models\User;
use App\Quotes\QuoteNotificationMail;
use Illuminate\Foundation\Http\Middleware\TrimStrings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** S9 (R42): caratteri di controllo e limite di fino_g nella richiesta di quotazione; i messaggi sono quelli generici. */
class QuoteControlCharactersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['sterlinaoro.zoho.client_id' => 'cid', 'sterlinaoro.zoho.client_secret' => 'sec',
            'sterlinaoro.zoho.refresh_token' => 'rt']);
        Cache::flush();
        Http::fake([
            'accounts.zoho.eu/*' => Http::response(['access_token' => 'tok']),
            'www.zohoapis.eu/*' => Http::response(['data' => [['code' => 'SUCCESS', 'details' => ['id' => '999']]]], 201),
        ]);
        Mail::fake();
    }

    private function quote(array $over, ?array $voci = null)
    {
        $token = User::factory()->create()->createToken('app')->plainTextToken;
        $body = array_merge([
            'tipo' => 'vendo',
            'voci' => $voci ?? [['descrizione' => 'Sterlina', 'quantita' => 2, 'fino_g' => 7.3224]],
            'testo_libero' => null,
            'nome' => 'Mario', 'cognome' => 'Rossi', 'telefono' => '+39 333 1234567', 'citta' => 'Roma',
            'consenso' => true,
        ], $over);

        return $this->withToken($token)->postJson('/v1/quote-requests', $body);
    }

    public static function singleLineFields(): array
    {
        $out = [];
        foreach (['nome', 'cognome', 'citta'] as $campo) {
            foreach (["a\nb", "a\rb", "a\x07b", "a\x00b", "a\x1Fb", "a\x7Fb", "a\tb"] as $i => $valore) {
                $out["$campo #$i"] = [$campo, $valore];
            }
        }

        return $out;
    }

    #[DataProvider('singleLineFields')]
    public function test_single_line_fields_reject_control_characters(string $campo, string $valore): void
    {
        $this->quote([$campo => $valore])
            ->assertStatus(422)->assertJsonValidationErrors($campo)
            ->assertJsonPath("errors.$campo.0", 'Il formato del campo '.($campo === 'citta' ? 'città' : $campo).' non è valido.');

        Mail::assertNothingSent();
    }

    public function test_item_description_rejects_control_characters(): void
    {
        $this->quote([], [['descrizione' => "Sterlina\nTelefono: +39 000", 'quantita' => 1]])
            ->assertStatus(422)->assertJsonValidationErrors('voci.0.descrizione');
    }

    public function test_telefono_with_a_newline_is_rejected(): void
    {
        $this->quote(['telefono' => "+39 333\n1234567"])->assertStatus(422)->assertJsonValidationErrors('telefono');
    }

    /**
     * In PCRE `$` accetta un `\n` finale. TrimStrings lo toglierebbe prima della convalida: qui lo si spegne, così la
     * prova non dipende da quel middleware (la regola deve reggere da sola).
     */
    #[DataProvider('trailingNewlineFields')]
    public function test_a_trailing_newline_is_rejected_without_trim_strings(string $campo, string $valore, ?array $voci): void
    {
        $this->withoutMiddleware(TrimStrings::class);

        $this->quote([$campo => $valore], $voci)->assertStatus(422)->assertJsonValidationErrors($campo);
        Mail::assertNothingSent();
    }

    public static function trailingNewlineFields(): array
    {
        return [
            'nome' => ['nome', "Mario\n", null],
            'cognome' => ['cognome', "Rossi\n", null],
            'citta' => ['citta', "Roma\n", null],
            'telefono' => ['telefono', "+39 3331234567\n", null],
            'descrizione' => ['voci.0.descrizione', "Sterlina\n", [['descrizione' => "Sterlina\n", 'quantita' => 1]]],
        ];
    }

    public function test_single_line_fields_keep_accents_and_punctuation(): void
    {
        $this->quote(['nome' => "Niccolò d'Alessandro", 'cognome' => 'De Rossi-Bianchi', 'citta' => 'Forlì (FC)'])->assertCreated();
    }

    public function test_free_text_with_crlf_passes_and_arrives_normalized(): void
    {
        $this->quote(['testo_libero' => "riga uno\r\nriga due\rriga tre\nriga quattro"])->assertCreated();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/crm/v6/Leads')
            && str_contains($r['data'][0]['Description'], "Note: riga uno\nriga due\nriga tre\nriga quattro")
            && ! str_contains($r['data'][0]['Description'], "\r"));
        Mail::assertSent(QuoteNotificationMail::class, fn (QuoteNotificationMail $m) => $m->request['testo_libero'] === "riga uno\nriga due\nriga tre\nriga quattro"
            && ! str_contains($m->render(), "\r"));
    }

    public static function badFreeText(): array
    {
        return ['bell' => ["a\x07b"], 'nul' => ["a\x00b"], 'escape' => ["a\x1Bb"], 'delete' => ["a\x7Fb"], 'tab' => ["a\tb"]];
    }

    #[DataProvider('badFreeText')]
    public function test_free_text_rejects_control_characters_other_than_newline(string $testo): void
    {
        $this->quote(['testo_libero' => $testo])
            ->assertStatus(422)->assertJsonValidationErrors('testo_libero')
            ->assertJsonPath('errors.testo_libero.0', 'Il formato del campo testo libero non è valido.');

        Mail::assertNothingSent();
    }

    /** Contratto con l'app: PESO_MAX_G = 100000 (src/portfolio/quoteDraft.ts), testo A-141 «da 5 a 100000 g». */
    public function test_fino_g_is_bounded(): void
    {
        // json_encode non sa scrivere INF: il letterale 1e999 si manda come JSON grezzo (PHP lo decodifica in INF).
        $token = User::factory()->create()->createToken('app')->plainTextToken;
        $raw = '{"tipo":"vendo","voci":[{"descrizione":"x","quantita":1,"fino_g":1e999}],"nome":"Mario","cognome":"Rossi",'
            .'"telefono":"+39 333 1234567","citta":"Roma","consenso":true}';
        $this->call('POST', '/v1/quote-requests', [], [], [], [
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        ], $raw)->assertStatus(422)->assertJsonValidationErrors('voci.0.fino_g');

        $r = $this->quote([], [['descrizione' => 'x', 'quantita' => 1, 'fino_g' => 100001]])->assertStatus(422);
        $this->assertSame('Il campo fino (g) non può essere maggiore di 100000.', $r->json('errors')['voci.0.fino_g'][0]);

        $this->quote([], [['descrizione' => 'x', 'quantita' => 1, 'fino_g' => 100000]])->assertCreated();
    }

    public function test_fino_g_as_text_inf_is_rejected(): void
    {
        $this->quote([], [['descrizione' => 'x', 'quantita' => 1, 'fino_g' => '1e999']])
            ->assertStatus(422)->assertJsonValidationErrors('voci.0.fino_g');
    }
}
