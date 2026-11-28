<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class RejectPortfolioFieldsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::middleware(['api', 'reject.portfolio'])->prefix('v1')->group(function () {
            Route::post('/_test/echo', fn () => response()->json(['ok' => true]));
        });
        Route::middleware(['api', 'reject.portfolio'])->prefix('v1')->group(function () {
            Route::post('/_test/quote', fn () => response()->json(['ok' => true]))->name('quote-requests.store');
        });
        app('router')->getRoutes()->refreshNameLookups();
    }

    public function test_rejects_portfolio_keys_anywhere_in_body(): void
    {
        $this->postJson('/v1/_test/echo', ['a' => ['fino_g' => 1]])
            ->assertStatus(422)
            ->assertExactJson(['error' => 'campo_non_ammesso']);
    }

    public function test_rejects_every_forbidden_key_at_any_depth(): void
    {
        foreach (['voci', 'items', 'portafoglio', 'quantita', 'fino_g', 'grammi', 'valore', 'peso', 'titolo'] as $key) {
            $this->postJson('/v1/_test/echo', ['x' => [['y' => [$key => 1]]]])
                ->assertStatus(422)
                ->assertExactJson(['error' => 'campo_non_ammesso']);
        }
    }

    public function test_allows_clean_body(): void
    {
        $this->postJson('/v1/_test/echo', ['email' => 'a@b.it', 'soglie' => [['direzione' => 'sopra']]])
            ->assertOk();
    }

    public function test_quote_route_is_exempt(): void
    {
        $this->postJson('/v1/_test/quote', ['voci' => [['grammi' => 5, 'valore' => 1]]])
            ->assertOk();
    }
}
