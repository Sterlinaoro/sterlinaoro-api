<?php

namespace Tests\Feature;

use Tests\TestCase;

class HealthTest extends TestCase
{
    public function test_health_returns_ok(): void
    {
        $this->getJson('/v1/health')->assertOk()->assertExactJson(['ok' => true]);
    }

    public function test_hsts_header_on_https(): void
    {
        $this->getJson('https://localhost/v1/health')
            ->assertOk()
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000');
    }

    public function test_no_hsts_header_on_http(): void
    {
        $this->getJson('http://localhost/v1/health')
            ->assertOk()
            ->assertHeaderMissing('Strict-Transport-Security');
    }
}
