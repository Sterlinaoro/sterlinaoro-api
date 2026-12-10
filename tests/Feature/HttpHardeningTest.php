<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/** S5 (niente cache), S6 (solo HTTPS), S7 (CSP della pagina di cancellazione), S15 (rotte inutili). */
class HttpHardeningTest extends TestCase
{
    use RefreshDatabase;

    // Symfony aggiunge da solo `private` accanto a `no-store`: il valore inviato e' `no-store, private`.
    private const CSP = "default-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'";

    public function test_api_responses_are_never_cached_errors_included(): void
    {
        $this->getJson('/v1/health')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson('/v1/account')->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson('/v1/non-esiste')->assertNotFound()->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_hsts_includes_subdomains(): void
    {
        $this->getJson('https://localhost/v1/health')
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
    }

    public function test_https_required_blocks_plain_http_on_the_api_without_redirect(): void
    {
        config(['sterlinaoro.require_https' => true]);

        $this->getJson('http://localhost/v1/health')
            ->assertForbidden()
            ->assertExactJson(['error' => 'https_richiesto'])
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->getJson('https://localhost/v1/health')->assertOk();
    }

    public function test_https_required_redirects_the_deletion_page_to_https(): void
    {
        config(['sterlinaoro.require_https' => true]);

        $this->get('http://api.example.test/cancella-account?x=1')
            ->assertStatus(301)
            ->assertRedirect('https://api.example.test/cancella-account?x=1');

        $this->get('https://localhost/cancella-account')->assertOk();
    }

    public function test_https_required_refuses_other_paths_with_403(): void
    {
        config(['sterlinaoro.require_https' => true]);

        $this->get('http://localhost/altro')->assertForbidden();
    }

    public function test_https_not_required_leaves_everything_as_before(): void
    {
        config(['sterlinaoro.require_https' => false]);

        $this->getJson('http://localhost/v1/health')->assertOk();
        $this->get('http://localhost/cancella-account')->assertOk();
    }

    public function test_https_is_required_by_default_only_in_production(): void
    {
        $this->assertFalse(config('sterlinaoro.require_https'));
    }

    public function test_deletion_page_has_the_exact_csp(): void
    {
        $this->get('/cancella-account')->assertOk()->assertHeader('Content-Security-Policy', self::CSP);
    }

    public function test_429_page_has_the_csp_and_no_inline_style(): void
    {
        Route::get('/cancella-account/prova-429', fn () => abort(429))->middleware('web');

        $this->get('/cancella-account/prova-429')
            ->assertStatus(429)
            ->assertHeader('Content-Security-Policy', self::CSP)
            ->assertSee('Troppi tentativi');
    }

    public function test_api_responses_have_no_csp_requirement_but_no_store(): void
    {
        $this->getJson('/v1/health')->assertHeaderMissing('Content-Security-Policy');
    }

    public function test_views_have_no_inline_style_or_script(): void
    {
        foreach (['cancella-account', 'errors/429'] as $vista) {
            $html = file_get_contents(resource_path("views/{$vista}.blade.php"));
            $this->assertStringNotContainsString('<style', $html, $vista);
            $this->assertStringNotContainsString('style=', $html, $vista);
            $this->assertStringNotContainsString('<script', $html, $vista);
            $this->assertStringContainsString('pagina.css', $html, $vista);
        }

        $this->assertFileExists(public_path('pagina.css'));
    }

    public function test_unused_routes_are_not_registered(): void
    {
        foreach (app('router')->getRoutes()->getRoutes() as $route) {
            $uri = $route->uri();
            $this->assertNotSame('up', $uri);
            $this->assertNotSame('sanctum/csrf-cookie', $uri);
            $this->assertStringStartsNotWith('storage/', $uri);
        }
    }
}
