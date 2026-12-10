<?php

namespace Tests\Feature;

use App\Providers\AppServiceProvider;
use App\Support\ChiaveLimiter;
use Illuminate\Cache\RateLimiter as CacheRateLimiter;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class ExpiredRecordsPruneTest extends TestCase
{
    use RefreshDatabase;

    /** Porta i limiter sullo store `database`, così le righe finiscono davvero nella tabella `cache`. */
    protected function setUp(): void
    {
        parent::setUp();

        config(['cache.limiter' => 'database']);
        $this->app->forgetInstance(CacheRateLimiter::class);
        RateLimiter::clearResolvedInstance(CacheRateLimiter::class);
        (new AppServiceProvider($this->app))->boot();
    }

    private function richiediCodiceEInstallazione(): void
    {
        $this->postJson('/v1/auth/code', ['email' => 'Mario@Example.it'])->assertSuccessful();
        $this->postJson('/v1/installations', ['platform' => 'ios'])->assertCreated();
    }

    private function chiaviCache(): array
    {
        return DB::table('cache')->pluck('key')->all();
    }

    public function test_limiter_rows_are_purged_after_their_window(): void
    {
        $this->richiediCodiceEInstallazione();
        $this->assertNotEmpty($this->chiaviCache());

        $this->travel(2)->hours();
        $this->artisan('expired-records:prune')->assertSuccessful();

        $this->assertSame([], $this->chiaviCache());
    }

    public function test_prune_keeps_rows_still_valid(): void
    {
        $this->richiediCodiceEInstallazione();
        $prima = count($this->chiaviCache());
        DB::table('cache_locks')->insert(['key' => 'lock-attivo', 'owner' => 'x', 'expiration' => now()->addMinutes(5)->timestamp]);
        DB::table('cache_locks')->insert(['key' => 'lock-scaduto', 'owner' => 'x', 'expiration' => now()->subMinute()->timestamp]);

        $this->artisan('expired-records:prune')->assertSuccessful();

        $this->assertCount($prima, $this->chiaviCache());
        $this->assertSame(['lock-attivo'], DB::table('cache_locks')->pluck('key')->all());
    }

    public function test_expired_sessions_are_purged(): void
    {
        $riga = fn (string $id, int $ultima) => DB::table('sessions')->insert([
            'id' => $id, 'ip_address' => '203.0.113.9', 'user_agent' => 'ua', 'payload' => '', 'last_activity' => $ultima,
        ]);
        $riga('vecchia', now()->subMinutes(config('session.lifetime') + 1)->timestamp);
        $riga('recente', now()->subMinutes(5)->timestamp);

        $this->artisan('expired-records:prune')->assertSuccessful();

        $this->assertSame(['recente'], DB::table('sessions')->pluck('id')->all());
    }

    public function test_limiter_keys_do_not_contain_plain_email_or_ip(): void
    {
        $this->richiediCodiceEInstallazione();
        $chiavi = $this->chiaviCache();
        $prefisso = (string) config('cache.prefix');

        foreach ([
            md5('auth-code'.'email:mario@example.it'),
            md5('auth-code'.'ip:127.0.0.1'),
            md5('installations'.'ip:127.0.0.1'),
        ] as $inChiaro) {
            $this->assertNotContains($prefisso.$inChiaro, $chiavi);
            $this->assertNotContains($inChiaro, $chiavi);
        }
        $this->assertContains(
            $prefisso.md5('auth-code'.ChiaveLimiter::per('email', 'mario@example.it')),
            $chiavi
        );
    }

    public function test_prune_command_is_scheduled_hourly(): void
    {
        $eventi = collect($this->app->make(Schedule::class)->events())
            ->filter(fn (ScheduledEvent $e) => str_contains($e->command, 'expired-records:prune'));

        $this->assertCount(1, $eventi);
        $this->assertSame('0 * * * *', $eventi->first()->expression);
    }

    public function test_auth_code_limiter_still_blocks_the_sixth_request(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/v1/auth/code', ['email' => 'mario@example.it'])->assertSuccessful();
        }
        $this->postJson('/v1/auth/code', ['email' => 'mario@example.it'])->assertStatus(429);
    }
}
