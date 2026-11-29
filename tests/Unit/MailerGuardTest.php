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
        config(['mail.default' => $mailer]);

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
}
