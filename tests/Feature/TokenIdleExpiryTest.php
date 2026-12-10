<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** S1 (ASVS 7.3.1): il token Sanctum scade dopo 180 giorni senza uso. */
class TokenIdleExpiryTest extends TestCase
{
    use RefreshDatabase;

    private function nuovoToken(string $email = 'mario@example.it'): string
    {
        return User::factory()->create(['email' => $email])->createToken('app')->plainTextToken;
    }

    private function account(string $token)
    {
        // Il guard di Sanctum ricorda l'utente nella stessa istanza dell'app: una richiesta per volta come in produzione.
        $this->app['auth']->forgetGuards();

        return $this->withToken($token)->getJson('/v1/account');
    }

    public function test_default_is_180_days(): void
    {
        $this->assertSame(180, config('sterlinaoro.token_idle_days'));
    }

    public function test_token_never_used_expires_after_180_days_from_creation(): void
    {
        $token = $this->nuovoToken();

        $this->travel(179)->days();
        $this->account($token)->assertOk();

        $altro = $this->nuovoToken('altro@example.it');
        $this->travel(181)->days();
        $this->account($altro)->assertStatus(401);
    }

    public function test_token_used_on_day_179_is_valid_for_another_180_days(): void
    {
        $token = $this->nuovoToken();

        $this->travel(179)->days();
        $this->account($token)->assertOk();

        // Giorno 358: 179 giorni dall'ultimo uso.
        $this->travel(179)->days();
        $this->account($token)->assertOk();

        // Dall'ultimo uso (giorno 358) passano 181 giorni: scaduto.
        $this->travel(181)->days();
        $this->account($token)->assertStatus(401);
    }

    public function test_last_used_at_is_updated_on_every_use(): void
    {
        $token = $this->nuovoToken();
        $this->assertNull(DB::table('personal_access_tokens')->value('last_used_at'));

        $this->travel(10)->days();
        $this->account($token)->assertOk();

        $this->assertEqualsWithDelta(now()->timestamp, strtotime(DB::table('personal_access_tokens')->value('last_used_at')), 5);
    }

    public function test_idle_days_setting_is_respected(): void
    {
        config(['sterlinaoro.token_idle_days' => 10]);
        $token = $this->nuovoToken();

        $this->travel(9)->days();
        $this->account($token)->assertOk();

        $this->travel(11)->days();
        $this->account($token)->assertStatus(401);
    }

    public function test_prune_removes_only_tokens_idle_for_more_than_180_days(): void
    {
        $user = User::factory()->create();
        $scadutoUsato = $user->createToken('a')->accessToken;
        $scadutoMaiUsato = $user->createToken('b')->accessToken;
        $attivoUsato = $user->createToken('c')->accessToken;
        $attivoMaiUsato = $user->createToken('d')->accessToken;
        $vecchioMaRecente = $user->createToken('e')->accessToken;

        $fa = fn (int $giorni) => now()->subDays($giorni)->toDateTimeString();
        DB::table('personal_access_tokens')->where('id', $scadutoUsato->id)->update(['created_at' => $fa(400), 'last_used_at' => $fa(181)]);
        DB::table('personal_access_tokens')->where('id', $scadutoMaiUsato->id)->update(['created_at' => $fa(181)]);
        DB::table('personal_access_tokens')->where('id', $attivoUsato->id)->update(['created_at' => $fa(400), 'last_used_at' => $fa(179)]);
        DB::table('personal_access_tokens')->where('id', $attivoMaiUsato->id)->update(['created_at' => $fa(179)]);
        DB::table('personal_access_tokens')->where('id', $vecchioMaRecente->id)->update(['created_at' => $fa(900), 'last_used_at' => $fa(1)]);

        $this->artisan('tokens:prune')->expectsOutput('Token scaduti per inattività cancellati: 2')->assertSuccessful();

        $this->assertEqualsCanonicalizing(
            [$attivoUsato->id, $attivoMaiUsato->id, $vecchioMaRecente->id],
            DB::table('personal_access_tokens')->pluck('id')->all()
        );

        $this->artisan('tokens:prune')->expectsOutput('Token scaduti per inattività cancellati: 0');
    }

    public function test_prune_is_scheduled_daily_without_overlapping(): void
    {
        $eventi = collect($this->app->make(Schedule::class)->events())
            ->filter(fn (ScheduledEvent $e) => str_contains($e->command, 'tokens:prune'));

        $this->assertCount(1, $eventi);
        $this->assertSame('20 3 * * *', $eventi->first()->expression);
        $this->assertTrue($eventi->first()->withoutOverlapping);
    }
}
