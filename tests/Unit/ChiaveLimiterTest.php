<?php

namespace Tests\Unit;

use App\Support\ChiaveLimiter;
use RuntimeException;
use Tests\TestCase;

class ChiaveLimiterTest extends TestCase
{
    public function test_chiave_limiter_ip_normalisation(): void
    {
        // IPv6 mappato su IPv4: lo stesso client dell'IPv4 contenuto.
        $this->assertSame(ChiaveLimiter::perIp('192.0.2.1'), ChiaveLimiter::perIp('::ffff:192.0.2.1'));
        $this->assertNotSame(ChiaveLimiter::perIp('192.0.2.1'), ChiaveLimiter::perIp('192.0.2.2'));
        // IPv6: stesso /64 una chiave sola, /64 diversi chiavi diverse.
        $this->assertSame(ChiaveLimiter::perIp('2001:db8::1'), ChiaveLimiter::perIp('2001:db8::ffff'));
        $this->assertNotSame(ChiaveLimiter::perIp('2001:db8:0:1::1'), ChiaveLimiter::perIp('2001:db8::1'));
        // Forma non canonica dello stesso indirizzo.
        $this->assertSame(ChiaveLimiter::perIp('2001:db8::1'), ChiaveLimiter::perIp('2001:0DB8:0:0:0:0:0:1'));
        // Valori assenti o non validi: chiave unica, nessuna eccezione.
        $this->assertSame(ChiaveLimiter::perIp(null), ChiaveLimiter::perIp('non-un-ip'));
        $this->assertSame(64, strlen(ChiaveLimiter::perIp(null)));
    }

    public function test_empty_app_key_is_refused(): void
    {
        config(['app.key' => '']);

        $this->expectException(RuntimeException::class);
        ChiaveLimiter::per('email', 'mario@example.it');
    }
}
