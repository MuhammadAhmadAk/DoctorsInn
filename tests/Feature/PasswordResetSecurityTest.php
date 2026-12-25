<?php

namespace Tests\Feature;

use App\Mail\PasswordResetCodeMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\TestCase;

class PasswordResetSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function makeStudent(string $email = 'reset.student@example.com', array $overrides = []): User
    {
        return User::factory()->create(array_merge([
            'role' => 'student',
            'is_active' => true,
            'email' => $email,
            'password' => Hash::make('OldPassword123!'),
        ], $overrides));
    }

    public function test_known_and_unknown_accounts_receive_indistinguishable_generic_responses_without_code_leak(): void
    {
        Mail::fake();
        config(['app.password_reset_show_dev_code' => false]);

        $known = $this->makeStudent('known-reset@example.com');
        $genericMessage = 'If an account exists for this email, a 6-digit verification code has been sent. Please check your inbox.';

        $knownResponse = $this->post(route('forgot-password.submit'), ['email' => $known->email]);
        $knownResponse->assertRedirect(route('verify-code'))
            ->assertSessionHas('success', $genericMessage)
            ->assertSessionMissing('dev_code');

        $knownState = session()->all();

        $this->flushSession();

        $unknownResponse = $this->post(route('forgot-password.submit'), ['email' => 'missing-reset@example.com']);
        $unknownResponse->assertRedirect(route('verify-code'))
            ->assertSessionHas('success', $genericMessage)
            ->assertSessionMissing('dev_code');

        $unknownState = session()->all();

        $this->assertSame($knownState['success'] ?? null, $unknownState['success'] ?? null);
        $this->assertSame($knownState['_previous']['url'] ?? null, $unknownState['_previous']['url'] ?? null);
        $this->assertSame($knownState['password_reset_google'] ?? null, $unknownState['password_reset_google'] ?? null);

        $this->assertDatabaseHas('password_reset_tokens', ['email' => $known->email]);
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => 'missing-reset@example.com']);
        Mail::assertSent(PasswordResetCodeMail::class, 1);
        Mail::assertNotSent(PasswordResetCodeMail::class, fn (PasswordResetCodeMail $mail) => $mail->hasTo('missing-reset@example.com'));
    }

    public function test_dev_code_is_only_exposed_outside_production_when_explicitly_enabled(): void
    {
        Mail::fake();

        $known = $this->makeStudent('dev-code@example.com');
        config(['app.password_reset_show_dev_code' => true]);

        $this->post(route('forgot-password.submit'), ['email' => $known->email])
            ->assertRedirect(route('verify-code'))
            ->assertSessionHas('dev_code');

        $this->flushSession();
        $originalEnv = $this->app['env'];

        try {
            $this->app['env'] = 'production';
            $this->withoutMiddleware(\App\Http\Middleware\VerifyCsrfToken::class);

            $this->post(route('forgot-password.submit'), ['email' => $known->email])
                ->assertRedirect(route('verify-code'))
                ->assertSessionMissing('dev_code');
        } finally {
            $this->app['env'] = $originalEnv;
        }

        config(['app.password_reset_show_dev_code' => false]);
        $this->flushSession();

        $this->post(route('forgot-password.submit'), ['email' => $known->email])
            ->assertRedirect(route('verify-code'))
            ->assertSessionMissing('dev_code');
    }

    public function test_mail_transport_exception_preserves_generic_response_and_does_not_log_code_or_secrets(): void
    {
        config(['app.password_reset_show_dev_code' => false]);
        Log::spy();

        Mail::shouldReceive('to')
            ->once()
            ->andThrow(new RuntimeException('SMTP auth failed with hidden-transport-secret'));

        $student = $this->makeStudent('mail-failure-reset@example.com');

        $this->post(route('forgot-password.submit'), ['email' => $student->email])
            ->assertRedirect(route('verify-code'))
            ->assertSessionHas('success', 'If an account exists for this email, a 6-digit verification code has been sent. Please check your inbox.')
            ->assertSessionMissing('dev_code');

        $this->assertDatabaseHas('password_reset_tokens', ['email' => $student->email]);

        Log::shouldHaveReceived('warning')->withArgs(function ($message, $context = []) {
            $encoded = json_encode($context);

            return $message === 'Password reset email could not be delivered.'
                && ($context['error'] ?? null) === RuntimeException::class
                && ! str_contains((string) $encoded, 'hidden-transport-secret');
        })->once();
    }

    public function test_reset_flow_keeps_expiry_single_use_and_verification_requirements(): void
    {
        Mail::fake();
        config(['app.password_reset_show_dev_code' => true]);

        $student = $this->makeStudent('verify-reset@example.com');

        $this->post(route('forgot-password.submit'), ['email' => $student->email])
            ->assertRedirect(route('verify-code'));
        $code = session('dev_code');
        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $code);

        $this->post(route('verify-code.submit'), ['code' => '000000'])
            ->assertSessionMissing('password_reset_verified')
            ->assertSessionHas('error');

        $this->post(route('verify-code.submit'), ['code' => $code])
            ->assertRedirect(route('reset-password'))
            ->assertSessionHas('password_reset_verified', true);

        $this->post(route('reset-password.submit'), [
            'password' => 'NewPassword123!',
            'password_confirmation' => 'NewPassword123!',
        ])->assertRedirect(route('login'))
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $student->email]);
        $this->assertTrue(Hash::check('NewPassword123!', $student->fresh()->password));

        // A consumed token cannot be replayed for another reset.
        DB::table('password_reset_tokens')->insert([
            'email' => $student->email,
            'token' => Hash::make('111222'),
            'created_at' => now()->subMinutes(20),
        ]);

        $this->withSession([
            'password_reset_email' => $student->email,
            'password_reset_verified' => true,
        ])->post(route('reset-password.submit'), [
            'password' => 'AnotherPassword123!',
            'password_confirmation' => 'AnotherPassword123!',
        ])->assertRedirect(route('forgot-password'))
            ->assertSessionHas('error');

        $this->assertTrue(Hash::check('NewPassword123!', $student->fresh()->password));
        $this->assertDatabaseMissing('password_reset_tokens', ['email' => $student->email]);
    }
}
