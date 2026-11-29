<?php

namespace Tests\Feature;

use App\Models\QuoteRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class AccountTest extends TestCase
{
    use RefreshDatabase;

    public function test_account_requires_token(): void
    {
        $this->getJson('/v1/account')->assertStatus(401);
        $this->deleteJson('/v1/account')->assertStatus(401);
        $this->postJson('/v1/auth/logout')->assertStatus(401);
    }

    public function test_account_returns_email_and_creation_date(): void
    {
        $user = User::factory()->create(['email' => 'mario@example.it']);
        $token = $user->createToken('app')->plainTextToken;

        $this->withToken($token)->getJson('/v1/account')
            ->assertOk()
            ->assertExactJson([
                'email' => 'mario@example.it',
                'creato_il' => $user->created_at->utc()->format('Y-m-d\TH:i:s\Z'),
            ]);
    }

    public function test_logout_revokes_only_current_token(): void
    {
        $user = User::factory()->create();
        $a = $user->createToken('app')->plainTextToken;
        $b = $user->createToken('app')->plainTextToken;

        $this->withToken($a)->postJson('/v1/auth/logout')->assertNoContent();
        $this->assertDatabaseCount('personal_access_tokens', 1);

        $this->app['auth']->forgetGuards();
        $this->withToken($a)->getJson('/v1/account')->assertStatus(401);

        $this->app['auth']->forgetGuards();
        $this->withToken($b)->getJson('/v1/account')->assertOk();
    }

    public function test_delete_removes_user_tokens_and_quote_requests(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $user->createToken('app');
        $token = $user->createToken('app')->plainTextToken;
        $other->createToken('app');
        $user->quoteRequests()->create(['status' => 'lead_non_creato', 'created_at' => now()]);
        $user->quoteRequests()->create(['status' => 'lead_non_creato', 'created_at' => now()]);
        $other->quoteRequests()->create(['status' => 'lead_non_creato', 'created_at' => now()]);
        foreach ([$user->email, $other->email] as $email) {
            DB::table('login_codes')->insert([
                'email' => $email, 'code_hash' => 'h', 'expires_at' => now()->addMinutes(5), 'attempts' => 0, 'created_at' => now(),
            ]);
        }

        $this->withToken($token)->deleteJson('/v1/account')->assertNoContent();

        $this->assertDatabaseMissing('users', ['id' => $user->id]);
        $this->assertSame(0, DB::table('personal_access_tokens')->where('tokenable_id', $user->id)->count());
        $this->assertSame(0, QuoteRequest::where('user_id', $user->id)->count());
        $this->assertSame(0, DB::table('login_codes')->where('email', $user->email)->count());
        // L'altro utente non viene toccato.
        $this->assertDatabaseHas('users', ['id' => $other->id]);
        $this->assertSame(1, DB::table('personal_access_tokens')->count());
        $this->assertSame(1, QuoteRequest::count());
        $this->assertSame(1, DB::table('login_codes')->where('email', $other->email)->count());
    }

    public function test_installation_credential_is_rejected_on_account_routes(): void
    {
        $this->withHeader('Authorization', 'Installation x:y')
            ->getJson('/v1/account')
            ->assertStatus(401);
    }
}
