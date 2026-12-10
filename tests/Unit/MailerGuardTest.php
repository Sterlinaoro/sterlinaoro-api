<?php

namespace Tests\Unit;

use App\Providers\AppServiceProvider;
use RuntimeException;
use Tests\TestCase;

/** In produzione il mailer `log`/`array` scriverebbe i dati delle quotazioni nel log o li perderebbe: vietato. */
class MailerGuardTest extends TestCase
{
    private function bootIn(string $env, string $mailer): void
    {
        $this->app['env'] = $env;
        // Il resto della configurazione e' valido: qui si prova solo il controllo sul mailer (gli altri: ProductionConfigGuardTest).
        config([
            'mail.default' => $mailer,
            'app.debug' => false,
            'sterlinaoro.wp_base_url' => 'https://www.example.test',
            'sterlinaoro.expo_access_token' => 'x',
        ]);

        (new AppServiceProvider($this->app))->boot();
    }

    public function test_log_mailer_in_production_is_refused(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MAIL_MAILER=smtp');

        $this->bootIn('production', 'log');
    }

    public function test_array_mailer_in_production_is_refused(): void
    {
        $this->expectException(RuntimeException::class);

        $this->bootIn('production', 'array');
    }

    public function test_smtp_mailer_in_production_is_accepted(): void
    {
        $this->bootIn('production', 'smtp');

        $this->assertSame('smtp', config('mail.default'));
    }

    public function test_log_mailer_outside_production_is_accepted(): void
    {
        $this->bootIn('local', 'log');

        $this->assertSame('log', config('mail.default'));
    }

    public function test_failover_mailer_is_rejected_in_production(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('MAIL_MAILER=smtp');

        $this->bootIn('production', 'failover');
    }

    public function test_only_smtp_is_accepted_in_production(): void
    {
        $eccezione = null;
        try {
            $this->bootIn('production', 'sendmail');
        } catch (RuntimeException $e) {
            $eccezione = $e;
        }
        $this->assertNotNull($eccezione, 'Il mailer sendmail non dovrebbe essere ammesso in produzione.');
        $this->assertStringContainsString('MAIL_MAILER=smtp', $eccezione->getMessage());

        $this->bootIn('production', 'smtp');
        $this->assertSame('smtp', config('mail.default'));
    }
}
