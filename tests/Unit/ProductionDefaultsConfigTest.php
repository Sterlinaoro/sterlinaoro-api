<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** R46: una variabile vuota (`KEY=` nel .env) vale «non impostata»: restano i default di produzione. */
class ProductionDefaultsConfigTest extends TestCase
{
    private array $salvate = [];

    private function setEnv(string $nome, ?string $valore): void
    {
        $this->salvate[$nome] ??= getenv($nome);
        if ($valore === null) {
            putenv($nome);
            unset($_ENV[$nome], $_SERVER[$nome]);
        } else {
            putenv("{$nome}={$valore}");
            $_ENV[$nome] = $_SERVER[$nome] = $valore;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->salvate as $nome => $valore) {
            $this->setEnv($nome, $valore === false ? null : $valore);
        }
        parent::tearDown();
    }

    private function config(string $file, string $appEnv, array $env): array
    {
        $this->setEnv('APP_ENV', $appEnv);
        foreach ($env as $nome => $valore) {
            $this->setEnv($nome, $valore);
        }

        return require config_path($file);
    }

    public static function valoriNonImpostati(): array
    {
        return ['vuoto' => [''], 'assente' => [null]];
    }

    #[DataProvider('valoriNonImpostati')]
    public function test_session_defaults_to_secure_in_production_when_unset_or_empty(?string $valore): void
    {
        $c = $this->config('session.php', 'production', ['SESSION_SECURE_COOKIE' => $valore]);

        $this->assertTrue($c['secure']);
        $this->assertStringStartsWith('__Host-', $c['cookie']);
    }

    #[DataProvider('valoriNonImpostati')]
    public function test_session_defaults_to_not_secure_outside_production(?string $valore): void
    {
        $c = $this->config('session.php', 'local', ['SESSION_SECURE_COOKIE' => $valore]);

        $this->assertFalse($c['secure']);
        $this->assertSame('sto_session', $c['cookie']);
    }

    public function test_session_explicit_false_stays_false_in_production(): void
    {
        foreach (['false', '0'] as $v) {
            $c = $this->config('session.php', 'production', ['SESSION_SECURE_COOKIE' => $v]);
            $this->assertFalse($c['secure'], $v);
            $this->assertSame('sto_session', $c['cookie'], $v);
        }
        $c = $this->config('session.php', 'local', ['SESSION_SECURE_COOKIE' => 'true']);
        $this->assertTrue($c['secure']);
        $this->assertSame('__Host-sto_session', $c['cookie']);
    }

    #[DataProvider('valoriNonImpostati')]
    public function test_require_https_defaults_to_on_in_production_when_unset_or_empty(?string $valore): void
    {
        $this->assertTrue($this->config('sterlinaoro.php', 'production', ['STO_REQUIRE_HTTPS' => $valore])['require_https']);
        $this->assertFalse($this->config('sterlinaoro.php', 'local', ['STO_REQUIRE_HTTPS' => $valore])['require_https']);
    }

    public function test_require_https_explicit_values_win(): void
    {
        $this->assertFalse($this->config('sterlinaoro.php', 'production', ['STO_REQUIRE_HTTPS' => 'false'])['require_https']);
        $this->assertTrue($this->config('sterlinaoro.php', 'local', ['STO_REQUIRE_HTTPS' => 'true'])['require_https']);
    }
}
