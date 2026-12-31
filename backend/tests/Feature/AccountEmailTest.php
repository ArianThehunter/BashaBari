<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ResetPassword;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class AccountEmailTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_emailed_link_resets_the_password_once(): void
    {
        config(['app.frontend_url' => 'https://app.example/']);
        $user = User::factory()->create(['email' => 'owner+rent@example.com']);

        $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk();

        $html = Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage()->getHtmlBody();
        preg_match('~href="(https://app\.example/reset-password\?[^"]+)"~', $html, $match);
        parse_str(parse_url(html_entity_decode($match[1]), PHP_URL_QUERY), $link);
        $this->assertSame($user->email, $link['email']);

        $reset = $link + ['password' => 'NewPassw0rd', 'password_confirmation' => 'NewPassw0rd'];
        $this->postJson('/api/reset-password', $reset)->assertOk();
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'NewPassw0rd'])->assertOk();
        $this->postJson('/api/reset-password', $reset)->assertUnprocessable();
    }

    public function test_a_browser_that_was_signed_in_can_sign_in_right_after_a_reset(): void
    {
        $this->withHeader('Origin', config('app.frontend_url'));
        $user = User::factory()->create(['password' => 'OldPassw0rd']);
        $signIn = fn (string $password) => $this->postJson('/api/login', ['email' => $user->email, 'password' => $password]);
        $signIn('OldPassw0rd')->assertOk();
        $this->app['auth']->forgetGuards();

        $this->postJson('/api/reset-password', [
            'token' => Password::createToken($user),
            'email' => $user->email,
            'password' => 'NewPassw0rd',
            'password_confirmation' => 'NewPassw0rd',
        ])->assertOk();
        $this->app['auth']->forgetGuards();

        $signIn('NewPassw0rd')->assertOk();
    }

    public function test_the_answer_does_not_reveal_who_has_an_account(): void
    {
        Notification::fake();
        $user = User::factory()->create();

        $known = $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk();
        $repeated = $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk();
        $unknown = $this->postJson('/api/forgot-password', ['email' => 'nobody@example.com'])->assertOk();

        $this->assertSame($known->json(), $repeated->json());
        $this->assertSame($known->json(), $unknown->json());
        Notification::assertSentTimes(ResetPassword::class, 1);
    }

    public function test_a_mail_failure_does_not_block_sign_up_or_reset(): void
    {
        config([
            'queue.default' => 'database',
            'mail.default' => 'smtp',
            'mail.mailers.smtp.host' => '127.0.0.1',
            'mail.mailers.smtp.port' => 1,
        ]);

        $this->postJson('/api/register', [
            'name' => 'Test Landlord',
            'email' => 'landlord@example.com',
            'phone' => '01711000000',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ])->assertCreated();
        $this->postJson('/api/forgot-password', ['email' => 'landlord@example.com'])->assertOk();

        $this->assertDatabaseCount('jobs', 2);

        // A failed attempt goes back on the queue instead of being lost.
        $this->artisan('queue:work', ['--once' => true]);
        $this->artisan('queue:work', ['--once' => true]);
        $this->assertSame([1, 1], DB::table('jobs')->pluck('attempts')->all());
        $this->assertDatabaseCount('failed_jobs', 0);
    }

    public function test_the_queued_reset_token_is_not_readable(): void
    {
        config(['queue.default' => 'database']);
        $user = User::factory()->create();

        $user->sendPasswordResetNotification('secret-token');

        $this->assertStringNotContainsString('secret-token', DB::table('jobs')->sole()->payload);
    }

    public function test_the_production_mailer_is_installed(): void
    {
        config(['services.ses.region' => 'ap-southeast-1']);

        $this->assertSame('ses', (string) Mail::mailer('ses')->getSymfonyTransport());
    }
}
