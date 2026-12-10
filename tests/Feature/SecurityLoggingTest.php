<?php

namespace Tests\Feature;

use App\Alerts\ThresholdChecker;
use App\Logging\MaskEmails;
use App\Mail\LoginCodeMail;
use App\Models\Installation;
use ArrayObject;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use ReflectionMethod;
use Tests\TestCase;

/** S4: eventi di sicurezza registrati come warning con identificativi HMAC, rotazione dei log, nessun dato in chiaro. */
class SecurityLoggingTest extends TestCase
{
    use RefreshDatabase;

    private const EMAIL = 'mario.rossi@example.it';

    /** @var ArrayObject<int, array{0: string, 1: string, 2: array}> */
    private ArrayObject $log;

    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new ArrayObject;
        Event::listen(MessageLogged::class, fn (MessageLogged $e) => $this->log->append([$e->level, $e->message, $e->context]));
    }

    /** @return array<int, array{0: string, 1: string, 2: array}> */
    private function warnings(?string $messaggio = null): array
    {
        return array_values(array_filter(
            $this->log->getArrayCopy(),
            fn ($l) => $l[0] === 'warning' && ($messaggio === null || $l[1] === $messaggio),
        ));
    }

    /** Nessun dato in chiaro: né email, né IP, né i valori inviati. */
    private function assertClean(array $righe, array $vietati = []): void
    {
        $dump = json_encode($righe);
        foreach (array_merge([self::EMAIL, 'mario.rossi', '127.0.0.1'], $vietati) as $v) {
            $this->assertStringNotContainsString($v, $dump);
        }
    }

    public function test_the_default_stack_rotates_daily_for_14_days_and_keeps_the_mask_tap(): void
    {
        // Senza LOG_STACK e LOG_DAILY_DAYS (il .env locale potrebbe impostarle): valgono i default del file.
        $salvate = [];
        foreach (['LOG_STACK', 'LOG_DAILY_DAYS'] as $nome) {
            $salvate[$nome] = [getenv($nome), $_ENV[$nome] ?? null, $_SERVER[$nome] ?? null];
            putenv($nome);
            unset($_ENV[$nome], $_SERVER[$nome]);
        }
        try {
            $config = require base_path('config/logging.php');
        } finally {
            foreach ($salvate as $nome => [$putenv, $env, $server]) {
                $putenv === false || putenv("$nome=$putenv");
                $env === null || $_ENV[$nome] = $env;
                $server === null || $_SERVER[$nome] = $server;
            }
        }

        $this->assertSame(['daily'], $config['channels']['stack']['channels']);
        $this->assertSame([MaskEmails::class], $config['channels']['stack']['tap']);
        $this->assertSame(14, $config['channels']['daily']['max_files']);
    }

    public function test_the_daily_channel_inside_the_stack_masks_emails_in_the_file(): void
    {
        $dir = sys_get_temp_dir().'/sto-log-'.bin2hex(random_bytes(4));
        config([
            'logging.channels.stack.channels' => ['daily'],
            'logging.channels.daily.path' => $dir.'/laravel.log',
        ]);
        Log::forgetChannel('stack');
        Log::forgetChannel('daily');

        Log::channel('stack')->warning('prova '.self::EMAIL);

        $files = glob($dir.'/laravel-*.log');
        $this->assertCount(1, $files, 'il canale daily scrive un file per giorno');
        $contenuto = file_get_contents($files[0]);
        $this->assertStringContainsString('m***@example.it', $contenuto);
        $this->assertStringNotContainsString(self::EMAIL, $contenuto);
        File::deleteDirectory($dir);
    }

    public function test_a_wrong_code_is_one_warning_without_email_or_ip(): void
    {
        Mail::fake();
        $richiesta = $this->postJson('/v1/auth/code', ['email' => self::EMAIL])->assertStatus(202)->json('richiesta');
        $codice = Mail::sent(LoginCodeMail::class)->first()->code;
        $sbagliato = $codice === '000000' ? '111111' : '000000';

        $this->postJson('/v1/auth/verify', ['email' => self::EMAIL, 'richiesta' => $richiesta, 'codice' => $sbagliato, 'accetto_termini' => true])
            ->assertStatus(422);

        $w = $this->warnings();
        $this->assertCount(1, $w);
        $this->assertSame('Verifica del codice non riuscita', $w[0][1]);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $w[0][2]['email_hmac']);
        $this->assertClean($w, [$codice, $sbagliato, $richiesta]);
    }

    public function test_a_429_is_one_warning_with_route_and_ip_hmac_only(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/v1/installations', ['platform' => 'ios'])->assertCreated();
        }
        $this->assertSame([], $this->warnings());

        $this->postJson('/v1/installations', ['platform' => 'ios'])->assertStatus(429);

        $w = $this->warnings();
        $this->assertCount(1, $w);
        $this->assertSame('Limite di richieste superato', $w[0][1]);
        $this->assertSame('v1/installations', $w[0][2]['rotta']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $w[0][2]['ip_hmac']);
        $this->assertClean($w);
    }

    public function test_a_429_from_the_per_email_limit_is_logged_too(): void
    {
        Mail::fake();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/v1/auth/code', ['email' => self::EMAIL])->assertStatus(202);
        }

        $this->postJson('/v1/auth/code', ['email' => self::EMAIL])->assertStatus(429);

        $w = $this->warnings('Limite di richieste superato');
        $this->assertCount(1, $w);
        $this->assertSame('v1/auth/code', $w[0][2]['rotta']);
        $this->assertClean($w);
    }

    public function test_a_portfolio_field_rejection_logs_route_and_field_names_never_values(): void
    {
        $this->postJson('/v1/auth/code', [
            'email' => self::EMAIL,
            'voci' => [['Grammi' => 987654, 'descrizione' => 'segreto-del-cliente']],
            'fino_g' => 4242,
        ])->assertStatus(422)->assertExactJson(['error' => 'campo_non_ammesso']);

        $w = $this->warnings();
        $this->assertCount(1, $w);
        $this->assertSame('Campi di portafoglio rifiutati', $w[0][1]);
        $this->assertSame('v1/auth/code', $w[0][2]['rotta']);
        $this->assertSame(['fino_g', 'grammi', 'voci'], $w[0][2]['campi']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $w[0][2]['ip_hmac']);
        $this->assertClean($w, ['987654', 'segreto-del-cliente', '4242']);
    }

    public function test_a_clean_request_logs_nothing_of_this_kind(): void
    {
        Mail::fake();
        $this->postJson('/v1/auth/code', ['email' => self::EMAIL])->assertStatus(202);

        $this->assertSame([], $this->warnings());
    }

    public function test_a_database_exception_in_the_threshold_checker_logs_only_its_class(): void
    {
        Http::preventStrayRequests();
        DB::beforeExecuting(function () {
            throw new QueryException('sqlite', 'select * from installations where push_token = ?', ['ExponentPushToken[SEGRETO-123]'],
                new \PDOException('SQLSTATE[HY000]: ExponentPushToken[SEGRETO-123] duplicato'));
        });

        $this->assertSame(0, app(ThresholdChecker::class)->run(100.0));

        $w = $this->warnings('Controllo soglie interrotto');
        $this->assertCount(1, $w);
        $this->assertSame(QueryException::class, $w[0][2]['error']);
        $this->assertClean($w, ['SEGRETO', 'ExponentPushToken', 'SQLSTATE', 'select']);
    }

    public function test_the_credential_secret_is_a_sensitive_parameter(): void
    {
        $parametri = (new ReflectionMethod(Installation::class, 'findByCredential'))->getParameters();

        $segreto = array_values(array_filter($parametri, fn ($p) => $p->getName() === 'secret'))[0];
        $this->assertNotEmpty($segreto->getAttributes(\SensitiveParameter::class));
    }

    public function test_100_throttled_requests_from_one_ip_write_one_line(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/v1/installations', ['platform' => 'ios'])->assertCreated();
        }

        for ($i = 0; $i < 100; $i++) {
            $this->postJson('/v1/installations', ['platform' => 'ios'])->assertStatus(429);
        }

        $this->assertCount(1, $this->warnings('Limite di richieste superato'));
        $this->assertCount(1, $this->warnings());
    }

    public function test_the_same_event_is_written_again_after_a_minute(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->getJson('/v1/health?grammi=1')->assertStatus(422);
        }
        $this->assertCount(1, $this->warnings('Campi di portafoglio rifiutati'));

        $this->travel(61)->seconds();
        $this->getJson('/v1/health?grammi=1')->assertStatus(422);

        $this->assertCount(2, $this->warnings('Campi di portafoglio rifiutati'));
    }

    public function test_an_hourly_cap_limits_the_lines_and_writes_one_suspension_line(): void
    {
        config(['sterlinaoro.security_log_hourly_cap' => 3]);

        for ($i = 1; $i <= 8; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.$i])->getJson('/v1/health?grammi=1')->assertStatus(422);
        }

        $this->assertCount(3, $this->warnings('Campi di portafoglio rifiutati'));
        $sospese = $this->warnings("Avvisi di sicurezza sospesi fino all'ora successiva");
        $this->assertCount(1, $sospese);
        $this->assertCount(4, $this->warnings());
        $this->assertClean($sospese);
        $this->assertStringNotContainsString('198.51.100', json_encode($this->warnings()));

        // L'ora dopo si riparte.
        $this->travel(61)->minutes();
        $this->getJson('/v1/health?grammi=1')->assertStatus(422);
        $this->assertCount(4, $this->warnings('Campi di portafoglio rifiutati'));
    }

    public function test_ten_addresses_of_the_same_ipv6_64_write_one_line(): void
    {
        // Chi ruota gli indirizzi dentro la propria /64 non deve moltiplicare le righe (e consumare il tetto orario).
        for ($i = 1; $i <= 10; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:2::'.dechex($i)])->getJson('/v1/health?grammi=1')->assertStatus(422);
        }
        $this->assertCount(1, $this->warnings('Campi di portafoglio rifiutati'));

        // Un'altra /64 scrive la sua riga.
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:3::1'])->getJson('/v1/health?grammi=1')->assertStatus(422);
        $righe = $this->warnings('Campi di portafoglio rifiutati');
        $this->assertCount(2, $righe);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', $righe[0][2]['ip_hmac']);
        $this->assertStringNotContainsString('2001:db8', json_encode($this->warnings()));
    }

    public function test_health_is_limited_to_60_per_minute_per_ip(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->getJson('/v1/health');
        }
        $this->getJson('/v1/health')->assertStatus(429);

        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->getJson('/v1/health')->assertSuccessful();
    }

    public function test_an_empty_log_stack_variable_means_daily(): void
    {
        $nome = 'LOG_STACK';
        $salvate = [getenv($nome), $_ENV[$nome] ?? null, $_SERVER[$nome] ?? null];
        putenv("$nome=");
        $_ENV[$nome] = $_SERVER[$nome] = '';
        try {
            $config = require base_path('config/logging.php');
        } finally {
            $salvate[0] === false ? putenv($nome) : putenv("$nome={$salvate[0]}");
            $salvate[1] === null ? $this->dimentica($_ENV, $nome) : $_ENV[$nome] = $salvate[1];
            $salvate[2] === null ? $this->dimentica($_SERVER, $nome) : $_SERVER[$nome] = $salvate[2];
        }

        $this->assertSame(['daily'], $config['channels']['stack']['channels']);
    }

    private function dimentica(array &$a, string $k): void
    {
        unset($a[$k]);
    }
}
