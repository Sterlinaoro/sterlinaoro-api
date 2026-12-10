<?php

namespace Tests\Feature;

use App\Auth\LoginCodeService;
use App\Jobs\SendAccountDeletionCode;
use App\Mail\AccountDeletionCodeMail;
use App\Mail\LoginCodeMail;
use App\Models\User;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SendAccountDeletionCodeTest extends TestCase
{
    use RefreshDatabase;

    public function test_registered_email_gets_one_code_and_one_mail(): void
    {
        Mail::fake();
        User::factory()->create(['email' => 'mario@example.it']);

        (new SendAccountDeletionCode('mario@example.it', str_repeat('a', 32)))->handle(app(LoginCodeService::class));

        // Mail propria della cancellazione (S-06/S-07), non quella del codice di accesso.
        Mail::assertSent(AccountDeletionCodeMail::class, 1);
        Mail::assertSent(AccountDeletionCodeMail::class, fn (AccountDeletionCodeMail $m) => $m->hasTo('mario@example.it'));
        Mail::assertNotSent(LoginCodeMail::class);
        $this->assertDatabaseCount('login_codes', 1);
        $this->assertDatabaseHas('login_codes', ['email' => 'mario@example.it']);
    }

    public function test_unregistered_email_gets_a_code_row_but_no_mail(): void
    {
        Mail::fake();

        (new SendAccountDeletionCode('nessuno@example.it', str_repeat('a', 32)))->handle(app(LoginCodeService::class));

        // Stesso lavoro sul database dei registrati (riga con richiesta_hash), ma nessuna email.
        Mail::assertNothingSent();
        $this->assertDatabaseCount('login_codes', 1);
        $this->assertNotNull(DB::table('login_codes')->where('email', 'nessuno@example.it')->value('richiesta_hash'));
    }

    public function test_job_is_queued_encrypted_with_retries(): void
    {
        $job = new SendAccountDeletionCode('mario@example.it', str_repeat('a', 32));

        $this->assertInstanceOf(ShouldQueue::class, $job);
        $this->assertInstanceOf(ShouldBeEncrypted::class, $job);
        $this->assertSame(3, $job->tries);
        $this->assertSame(30, $job->backoff);
    }

    public function test_queue_worker_is_scheduled_every_minute_without_overlap(): void
    {
        $event = $this->event('queue:work');

        $this->assertSame('* * * * *', $event->expression);
        $this->assertStringContainsString('--stop-when-empty', $event->command);
        $this->assertStringContainsString('--max-time=50', $event->command);
        $this->assertStringContainsString('--tries=3', $event->command);
        $this->assertStringContainsString('--queue=default', $event->command);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(10, $event->expiresAt);
    }

    public function test_failed_jobs_are_pruned_daily(): void
    {
        $event = $this->event('queue:prune-failed');

        $this->assertSame('0 0 * * *', $event->expression);
        $this->assertStringContainsString('--hours=24', $event->command);
    }

    private function event(string $command): ScheduledEvent
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (ScheduledEvent $e) => str_contains((string) $e->command, ' '.$command));
        $this->assertNotNull($event, "$command non pianificato");

        return $event;
    }
}
