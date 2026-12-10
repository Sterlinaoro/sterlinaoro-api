<?php

namespace Tests\Feature;

use App\Auth\LoginCodeService;
use App\Support\ChiaveLimiter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** S19: secondo livello IPv6 sulla /48 e allarme sul totale dei codici sbagliati. */
class Ipv6NetworkTierTest extends TestCase
{
    use RefreshDatabase;

    private function verifica(string $ip)
    {
        return $this->withServerVariables(['REMOTE_ADDR' => $ip])
            ->postJson('/v1/auth/verify', ['email' => 'mario@example.it', 'richiesta' => str_repeat('a', 32), 'codice' => '000000']);
    }

    public function test_per_ip48_normalizes_only_ipv6(): void
    {
        $this->assertSame(ChiaveLimiter::perIp48('2001:db8:1:1::1'), ChiaveLimiter::perIp48('2001:db8:1:ffff:aaaa::2'));
        $this->assertNotSame(ChiaveLimiter::perIp48('2001:db8:1::1'), ChiaveLimiter::perIp48('2001:db8:2::1'));
        $this->assertNotSame(ChiaveLimiter::perIp48('2001:db8:1::1'), ChiaveLimiter::perIp('2001:db8:1::1'));
        $this->assertNull(ChiaveLimiter::perIp48('192.0.2.1'));
        $this->assertNull(ChiaveLimiter::perIp48('::ffff:192.0.2.1'));
        $this->assertNull(ChiaveLimiter::perIp48('non-un-ip'));
        $this->assertNull(ChiaveLimiter::perIp48(null));
    }

    public function test_verify_is_limited_to_120_per_hour_on_a_48_network(): void
    {
        // 120 indirizzi in 120 /64 diverse della stessa /48: nessuno supera i 30 per /64.
        for ($i = 1; $i <= 120; $i++) {
            $this->verifica('2001:db8:1:'.dechex($i).'::1')->assertStatus(422);
        }

        $this->verifica('2001:db8:1:ff::1')->assertStatus(429);
        // Un'altra /48 non e' toccata.
        $this->verifica('2001:db8:2::1')->assertStatus(422);
    }

    public function test_ipv4_has_no_second_tier(): void
    {
        // 121 indirizzi IPv4 della stessa /24 (e /16): ognuno ha il suo limite per indirizzo e basta.
        for ($i = 1; $i <= 121; $i++) {
            $this->verifica('192.0.'.intdiv($i, 250).'.'.($i % 250 + 1))->assertStatus(422);
        }
    }

    public function test_auth_code_is_limited_to_80_per_hour_on_a_48_network(): void
    {
        Mail::fake();

        for ($i = 1; $i <= 80; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:'.dechex($i).'::1'])
                ->postJson('/v1/auth/code', ['email' => "utente{$i}@example.it"])->assertStatus(202);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:1:ff::1'])
            ->postJson('/v1/auth/code', ['email' => 'utente999@example.it'])->assertStatus(429);
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:2::1'])
            ->postJson('/v1/auth/code', ['email' => 'utente999@example.it'])->assertStatus(202);
    }

    public function test_alert_when_wrong_codes_per_hour_exceed_the_threshold(): void
    {
        config(['sterlinaoro.verify_fail_alert' => 3]);
        $this->travelTo(now()->startOfHour()->addMinutes(10));
        $errori = [];
        Log::spy();
        Log::shouldReceive('error')->andReturnUsing(function ($message, $context = []) use (&$errori) {
            $errori[] = [$message, $context];
        });
        $servizio = app(LoginCodeService::class);

        // Tre codici sbagliati (accesso e cancellazione): alla soglia, non oltre.
        Mail::fake();
        $richiestaAccesso = $servizio->issue('mario@example.it');
        $richiestaCancellazione = $servizio->issue('mario@example.it', forDeletion: true);
        for ($i = 0; $i < 2; $i++) {
            $servizio->verify('mario@example.it', $richiestaAccesso, LoginCodeService::SCOPO_ACCESSO, '00000'.$i);
        }
        $servizio->verify('mario@example.it', $richiestaCancellazione, LoginCodeService::SCOPO_CANCELLAZIONE, '000000');
        $this->assertSame([], $errori);

        // Il quarto supera la soglia: un solo errore con il conteggio, anche con altri sbagli.
        $servizio->verify('mario@example.it', $richiestaCancellazione, LoginCodeService::SCOPO_CANCELLAZIONE, '000001');
        $servizio->verify('mario@example.it', $richiestaCancellazione, LoginCodeService::SCOPO_CANCELLAZIONE, '000002');
        $this->assertSame([['Picco di codici sbagliati', ['conteggio' => 4]]], $errori);

        // L'ora dopo si riparte e puo suonare di nuovo.
        $this->travel(1)->hours();
        $errori = [];
        foreach (range(1, 4) as $i) {
            $r = $servizio->issue('luigi@example.it');
            $servizio->verify('luigi@example.it', $r, LoginCodeService::SCOPO_ACCESSO, '00000'.$i);
        }
        $this->assertSame([['Picco di codici sbagliati', ['conteggio' => 4]]], $errori);
    }

    public function test_default_alert_threshold_is_200(): void
    {
        $this->assertSame(200, config('sterlinaoro.verify_fail_alert'));
    }
}
