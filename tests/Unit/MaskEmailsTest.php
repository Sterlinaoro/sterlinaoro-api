<?php

namespace Tests\Unit;

use App\Logging\MaskEmails;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

class MaskEmailsTest extends TestCase
{
    public function test_masks_email_in_message(): void
    {
        $record = new LogRecord(new \DateTimeImmutable, 'app', Level::Info, 'login mario.rossi@example.it ok');

        $out = (new MaskEmails)($record);

        $this->assertSame('login m***@example.it ok', $out->message);
    }

    public function test_masks_email_in_context(): void
    {
        $record = new LogRecord(new \DateTimeImmutable, 'app', Level::Info, 'x', ['email' => 'mario@example.it', 'n' => ['a' => 'z@x.com']]);

        $out = (new MaskEmails)($record);

        $this->assertSame('m***@example.it', $out->context['email']);
        $this->assertSame('z***@x.com', $out->context['n']['a']);
    }
}
