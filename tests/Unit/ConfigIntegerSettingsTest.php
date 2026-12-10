<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Valori interi di config/sterlinaoro.php: intero >= 1, altrimenti il default (non 0: con 0 ogni token scadrebbe). */
class ConfigIntegerSettingsTest extends TestCase
{
    private const CHIAVI = [
        'STO_TOKEN_IDLE_DAYS' => ['token_idle_days', 180],
        'STO_CODE_MAIL_HOURLY_CAP' => ['code_mail_hourly_cap', 100],
        'STO_VERIFY_FAIL_ALERT' => ['verify_fail_alert', 200],
        'STO_SECURITY_LOG_HOURLY_CAP' => ['security_log_hourly_cap', 300],
    ];

    protected function tearDown(): void
    {
        foreach (array_keys(self::CHIAVI) as $variabile) {
            putenv($variabile);
            unset($_ENV[$variabile], $_SERVER[$variabile]);
        }
        parent::tearDown();
    }

    private function config(string $variabile, ?string $valore): array
    {
        $valore === null ? putenv($variabile) : putenv("$variabile=$valore");
        $_ENV[$variabile] = $_SERVER[$variabile] = $valore;
        if ($valore === null) {
            unset($_ENV[$variabile], $_SERVER[$variabile]);
        }

        return require base_path('config/sterlinaoro.php');
    }

    public static function valoriNonValidi(): array
    {
        $out = [];
        foreach (array_keys(self::CHIAVI) as $v) {
            foreach (['abc', '0', '-5', '1.5', '12abc', ' ', ''] as $valore) {
                $out["$v='$valore'"] = [$v, $valore];
            }
            $out["$v non impostata"] = [$v, null];
        }

        return $out;
    }

    #[DataProvider('valoriNonValidi')]
    public function test_non_numeric_zero_or_negative_values_use_the_default(string $variabile, ?string $valore): void
    {
        [$chiave, $default] = self::CHIAVI[$variabile];

        $this->assertSame($default, $this->config($variabile, $valore)[$chiave]);
    }

    public function test_a_valid_integer_is_used(): void
    {
        foreach (self::CHIAVI as $variabile => [$chiave]) {
            $this->assertSame(7, $this->config($variabile, '7')[$chiave]);
            $this->assertSame(1, $this->config($variabile, '1')[$chiave]);
        }
    }
}
