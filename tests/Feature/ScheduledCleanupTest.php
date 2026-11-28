<?php

namespace Tests\Feature;

use App\Models\Price;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ScheduledCleanupTest extends TestCase
{
    use RefreshDatabase;

    private function code(string $email, $expiresAt): void
    {
        DB::table('login_codes')->insert([
            'email' => $email, 'code_hash' => 'h', 'expires_at' => $expiresAt, 'attempts' => 0, 'created_at' => now(),
        ]);
    }

    public function test_login_codes_prune_deletes_only_expired_codes(): void
    {
        $this->code('scaduto@example.it', now()->subMinute());
        $this->code('valido@example.it', now()->addMinutes(5));

        $this->artisan('login-codes:prune')->assertSuccessful();

        $this->assertSame(['valido@example.it'], DB::table('login_codes')->pluck('email')->all());
    }

    public function test_prices_prune_deletes_prices_older_than_30_days(): void
    {
        $mk = fn (int $days) => Price::create(['recorded_at' => now()->subDays($days), 'eur_oz' => 3000, 'eur_g' => 96.4]);
        $mk(31);
        $recent = $mk(29);

        $this->artisan('prices:prune')->assertSuccessful();

        $this->assertSame([$recent->id], Price::pluck('id')->all());
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function scheduledCommands(): array
    {
        return [
            'prices:import' => ['prices:import', '*/2 * * * *'],
            'login-codes:prune' => ['login-codes:prune', '*/15 * * * *'],
            'installations:prune' => ['installations:prune', '0 3 * * *'],
            'prices:prune' => ['prices:prune', '15 3 * * *'],
        ];
    }

    #[DataProvider('scheduledCommands')]
    public function test_command_is_scheduled_with_a_10_minute_overlap_lock(string $command, string $expression): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn (ScheduledEvent $e) => str_ends_with((string) $e->command, ' '.$command));

        $this->assertNotNull($event, "$command non pianificato");
        $this->assertSame($expression, $event->expression);
        $this->assertTrue($event->withoutOverlapping);
        $this->assertSame(10, $event->expiresAt);
    }
}
