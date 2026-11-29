<?php

namespace Tests\Unit;

use Tests\TestCase;

class MailTimeoutTest extends TestCase
{
    public function test_il_timeout_smtp_predefinito_e_10_secondi(): void
    {
        $this->assertEquals(10, config('mail.mailers.smtp.timeout'));
    }
}
