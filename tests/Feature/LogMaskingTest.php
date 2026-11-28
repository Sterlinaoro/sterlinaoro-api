<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Tests\TestCase;

class LogMaskingTest extends TestCase
{
    public function test_stack_channel_masks_emails(): void
    {
        $handler = new TestHandler;
        $monolog = Log::channel('stack')->getLogger();
        $monolog->pushHandler($handler);

        Log::channel('stack')->info('invio a mario.rossi@example.it');

        $this->assertSame('invio a m***@example.it', $handler->getRecords()[0]->message);
    }

    public function test_stack_channel_masks_emails_in_exceptions_and_previous(): void
    {
        $stream = fopen('php://memory', 'w+');
        $handler = new \Monolog\Handler\StreamHandler($stream);
        $handler->setFormatter(new \Monolog\Formatter\LineFormatter(null, null, true, true, true));
        Log::channel('stack')->getLogger()->pushHandler($handler);

        $previous = new \RuntimeException('zoho rifiuta luigi.verdi@example.it');
        $e = new \RuntimeException('errore per mario.rossi@example.it', 0, $previous);

        Log::channel('stack')->error('fallito', ['exception' => $e, 'nested' => ['exception' => $e]]);

        rewind($stream);
        $out = stream_get_contents($stream);

        $this->assertStringContainsString('m***@example.it', $out);
        $this->assertStringContainsString('l***@example.it', $out);
        $this->assertStringNotContainsString('mario.rossi@example.it', $out);
        $this->assertStringNotContainsString('luigi.verdi@example.it', $out);
    }
}
