<?php

namespace Tests\Feature;

use App\Auth\LoginCodeService;
use App\Jobs\SendAccountDeletionCode;
use App\Mail\AccountDeletionCodeMail;
use App\Mail\LoginCodeMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** S11 (R41): tetto orario complessivo delle email con codice. */
class CodeMailCapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Dentro l'ora: i test non devono attraversare un confine d'ora.
        $this->travelTo(now()->startOfHour()->addMinutes(10));
    }

    private function chiedi(string $email)
    {
        return $this->postJson('/v1/auth/code', ['email' => $email]);
    }

    public function test_default_is_100(): void
    {
        $this->assertSame(100, config('sterlinaoro.code_mail_hourly_cap'));
    }

    public function test_over_the_cap_same_response_no_email_and_one_warning(): void
    {
        config(['sterlinaoro.code_mail_hourly_cap' => 2]);
        Mail::fake();
        $avvisi = [];
        Log::spy();
        Log::shouldReceive('warning')->andReturnUsing(function ($message, $context = []) use (&$avvisi) {
            $avvisi[] = [$message, $context];
        });

        $risposte = [];
        foreach (['a@example.it', 'b@example.it', 'c@example.it', 'd@example.it'] as $email) {
            $r = $this->chiedi($email)->assertStatus(202);
            $risposte[] = str_replace($r->json('richiesta'), 'R', $r->getContent());
        }

        $this->assertCount(1, array_unique($risposte));
        Mail::assertSentCount(2);
        $this->assertSame([['Tetto orario dei codici raggiunto', ['tetto' => 2]]], $avvisi);
    }

    public function test_login_deletion_and_review_codes_share_the_cap(): void
    {
        config(['sterlinaoro.code_mail_hourly_cap' => 3, 'sterlinaoro.review_email' => 'revisore@example.it',
            'sterlinaoro.review_code_hash' => password_hash('482915', PASSWORD_BCRYPT)]);
        Mail::fake();
        User::create(['email' => 'utente@example.it', 'terms_accepted_at' => now()]);

        // R45: l'email dei revisori parte come le altre e consuma il tetto.
        $this->chiedi('revisore@example.it')->assertStatus(202);
        $this->chiedi('a@example.it')->assertStatus(202);
        (new SendAccountDeletionCode('utente@example.it', str_repeat('a', 32)))->handle(app(LoginCodeService::class));
        $this->chiedi('b@example.it')->assertStatus(202);

        Mail::assertSent(LoginCodeMail::class, 2);
        Mail::assertSent(LoginCodeMail::class, fn ($m) => $m->hasTo('revisore@example.it'));
        Mail::assertSent(AccountDeletionCodeMail::class, 1);
        Mail::assertSentCount(3);
    }

    public function test_deletion_codes_for_unknown_emails_do_not_use_the_cap(): void
    {
        config(['sterlinaoro.code_mail_hourly_cap' => 1]);
        Mail::fake();

        (new SendAccountDeletionCode('nessuno@example.it', str_repeat('a', 32)))->handle(app(LoginCodeService::class));
        $this->chiedi('a@example.it')->assertStatus(202);

        Mail::assertSentCount(1);
    }

    public function test_the_next_hour_starts_again_with_a_new_warning(): void
    {
        config(['sterlinaoro.code_mail_hourly_cap' => 1]);
        Mail::fake();
        $avvisi = 0;
        Log::spy();
        Log::shouldReceive('warning')->andReturnUsing(function ($message) use (&$avvisi) {
            $avvisi += $message === 'Tetto orario dei codici raggiunto' ? 1 : 0;
        });

        $this->chiedi('a@example.it');
        $this->chiedi('b@example.it');
        $this->chiedi('c@example.it');
        Mail::assertSentCount(1);
        $this->assertSame(1, $avvisi);

        $this->travel(1)->hours();
        $this->chiedi('d@example.it');
        $this->chiedi('e@example.it');

        Mail::assertSentCount(2);
        $this->assertSame(2, $avvisi);
    }
}
