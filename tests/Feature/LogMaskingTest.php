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
}
