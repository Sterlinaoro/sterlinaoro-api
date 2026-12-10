<?php

namespace Tests\Feature;

use Symfony\Component\HttpFoundation\Cookie;
use Tests\TestCase;

/** S7: con il cookie `secure` il nome ha il prefisso __Host-, altrimenti resta `sto_session`. */
class SessionCookieTest extends TestCase
{
    private function setEnv(?string $secure): void
    {
        if ($secure === null) {
            putenv('SESSION_SECURE_COOKIE');
            unset($_ENV['SESSION_SECURE_COOKIE'], $_SERVER['SESSION_SECURE_COOKIE']);
        } else {
            putenv("SESSION_SECURE_COOKIE={$secure}");
            $_ENV['SESSION_SECURE_COOKIE'] = $_SERVER['SESSION_SECURE_COOKIE'] = $secure;
        }
    }

    protected function tearDown(): void
    {
        $this->setEnv(null);
        parent::tearDown();
    }

    private function sessionCookie(): Cookie
    {
        $cookie = collect($this->get('/cancella-account')->headers->getCookies())
            ->first(fn ($c) => str_ends_with($c->getName(), 'sto_session'));
        $this->assertNotNull($cookie, 'cookie di sessione assente');

        return $cookie;
    }

    public function test_secure_cookie_uses_the_host_prefix(): void
    {
        $this->setEnv('true');
        $this->refreshApplication();

        $cookie = $this->sessionCookie();
        $this->assertSame('__Host-sto_session', $cookie->getName());
        $this->assertTrue($cookie->isSecure());
        $this->assertSame('/', $cookie->getPath());
        $this->assertNull($cookie->getDomain());
        $this->assertStringStartsWith('__Host-', $cookie->getName());
    }

    public function test_non_secure_cookie_has_no_prefix(): void
    {
        $this->setEnv('false');
        $this->refreshApplication();

        $cookie = $this->sessionCookie();
        $this->assertSame('sto_session', $cookie->getName());
        $this->assertFalse($cookie->isSecure());
    }
}
