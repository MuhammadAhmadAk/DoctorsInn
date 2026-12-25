<?php

namespace Tests\Feature;

use App\Models\AdminTwoFactorCredential;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\TwoFactorService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Tests\Concerns\RbacTestHelpers;
use Tests\TestCase;

class AdminTwoFactorTest extends TestCase
{
    use RefreshDatabase;
    use RbacTestHelpers;

    protected function makeAdmin(string $email = 'twofactor.admin@example.com', string $password = 'AdminPass!123'): User
    {
        return User::factory()->create([
            'name' => 'Two Factor Admin',
            'email' => $email,
            'role' => 'super_admin',
            'is_active' => true,
            'permissions' => [],
            'permission_denies' => [],
            'password' => Hash::make($password),
        ]);
    }

    protected function makeStudent(string $email = 'twofactor.student@example.com', string $password = 'StudentPass!123'): User
    {
        return User::factory()->create([
            'name' => 'Two Factor Student',
            'email' => $email,
            'role' => 'student',
            'is_active' => true,
            'password' => Hash::make($password),
        ]);
    }

    protected function enrollCredential(User $user, ?string &$secret = null, ?array &$codes = null): AdminTwoFactorCredential
    {
        $twoFactor = app(TwoFactorService::class);
        $secret = $twoFactor->generateSecret();
        $codes = $twoFactor->generateRecoveryCodes();
        $twoFactor->enroll($user, $secret, $twoFactor->currentStep() - 2, $codes);

        return $twoFactor->credential($user)->fresh();
    }

    protected function resetRouteThrottle(): void
    {
        RateLimiter::clear(sha1('|127.0.0.1'));
    }

    protected function loginWithPassword(User $user, string $password = 'AdminPass!123')
    {
        return $this->post(route('admin.login.submit'), [
            'email' => $user->email,
            'password' => $password,
        ]);
    }

    protected function assertAuditFieldsExclude(array $values): void
    {
        $text = AuditLog::all()->map(function (AuditLog $log) {
            return json_encode([$log->before, $log->after, $log->metadata, $log->action, $log->target_type]);
        })->implode("\n");

        foreach ($values as $value) {
            $this->assertStringNotContainsString((string) $value, $text);
        }
    }

    public function test_admin_can_enroll_in_totp_with_encrypted_secret_hashed_recovery_codes_and_audit(): void
    {
        config(['admin_2fa.enforcement' => 'optional']);
        $admin = $this->makeAdmin();

        $this->loginWithPassword($admin)->assertRedirect(route('admin.dashboard'));
        $this->assertFalse((bool) session('admin_user.two_factor_verified'));

        $this->get(route('admin.security'))
            ->assertOk()
            ->assertSee('Not enabled')
            ->assertSee('Start 2FA Setup');

        $this->post(route('admin.security.2fa.setup'))
            ->assertRedirect(route('admin.security'));
        $secret = session('admin_2fa_enroll_secret');
        $this->assertIsString($secret);
        $this->assertNotEmpty($secret);

        $setupPage = $this->get(route('admin.security'));
        $setupPage->assertOk()
            ->assertSee($secret)
            ->assertSee('otpauth://totp/')
            ->assertSee('Confirm &amp; Enable', false);
        $setupPage->assertViewHas('otpauthUrl', function ($url) use ($secret) {
            return str_starts_with($url, 'otpauth://totp/') && str_contains($url, 'secret=' . $secret);
        });

        $this->from(route('admin.security'))
            ->post(route('admin.security.2fa.confirm'), ['code' => 'abc123'])
            ->assertRedirect(route('admin.security'))
            ->assertSessionHas('error');
        $this->assertDatabaseMissing('admin_two_factor_credentials', ['user_id' => $admin->id]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.2fa.failed',
            'actor_admin_id' => $admin->id,
            'target_id' => $admin->id,
        ]);

        $twoFactor = app(TwoFactorService::class);
        $currentCode = $twoFactor->currentCode($secret);

        $confirm = $this->post(route('admin.security.2fa.confirm'), ['code' => $currentCode]);
        $confirm->assertRedirect(route('admin.security'));
        $confirm->assertSessionHas('success');
        $codes = session('new_recovery_codes');
        $this->assertIsArray($codes);
        $this->assertCount(8, $codes);

        $this->assertTrue(session('admin_user.two_factor_verified'));
        $this->assertTrue((bool) session('admin_user.two_factor_enrolled'));
        $this->assertSame((int) $admin->id, (int) session('admin_2fa_verified'));

        $credential = AdminTwoFactorCredential::where('user_id', $admin->id)->firstOrFail();
        $raw = DB::table('admin_two_factor_credentials')->where('user_id', $admin->id)->first();
        $this->assertNotSame($secret, $raw->secret);
        $this->assertStringNotContainsString($secret, (string) $raw->secret);
        $this->assertStringNotContainsString($codes[0], (string) $raw->recovery_codes);
        $this->assertSame($secret, $credential->secret);
        $this->assertCount(8, $credential->recovery_codes);
        $this->assertTrue(Hash::check($twoFactor->normalizeRecoveryCode($codes[0]), $credential->recovery_codes[0]));
        $this->assertArrayNotHasKey('secret', $credential->toArray());
        $this->assertArrayNotHasKey('recovery_codes', $credential->toArray());

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.2fa.enrolled',
            'actor_admin_id' => $admin->id,
            'target_type' => 'User',
            'target_id' => $admin->id,
        ]);
        $enrolledLog = AuditLog::where('action', 'admin.2fa.enrolled')->firstOrFail();
        $this->assertSame(['issued_codes_count' => 8], $enrolledLog->after);
        $loginLog = AuditLog::where('action', 'admin.login')->where('actor_admin_id', $admin->id)->latest('id')->firstOrFail();
        $this->assertSame(['two_factor' => false], $loginLog->after);
        $this->assertAuditFieldsExclude(array_merge([$secret, $currentCode, 'AdminPass!123'], $codes));

        $firstSecurityView = $this->get(route('admin.security'));
        $firstSecurityView->assertOk()
            ->assertSee('Enabled')
            ->assertSee('Save Your Recovery Codes')
            ->assertSee($codes[0])
            ->assertSee('Remaining recovery codes')
            ->assertSee('8');
        $firstSecurityView->assertViewHas('newRecoveryCodes', $codes);

        $this->get(route('admin.security'))
            ->assertOk()
            ->assertDontSee($codes[0])
            ->assertDontSee('Save Your Recovery Codes');
    }

    public function test_enrolled_admin_requires_valid_totp_and_blocks_replay_with_session_regeneration(): void
    {
        config(['admin_2fa.enforcement' => 'optional']);
        $admin = $this->makeAdmin();
        $this->enrollCredential($admin, $secret, $codes);

        $this->get(route('admin.login'))->assertOk();
        $beforeLogin = $this->app['session']->getId();

        $login = $this->loginWithPassword($admin);
        $login->assertRedirect(route('admin.2fa.challenge'));
        $afterLogin = $this->app['session']->getId();
        $this->assertNotSame($beforeLogin, $afterLogin);
        $this->assertFalse(session()->has('admin_user'));
        $this->assertSame('challenge', session('admin_2fa_pending.purpose'));
        $this->assertSame((int) $admin->id, (int) session('admin_2fa_pending.user_id'));

        $this->get(route('admin.dashboard'))
            ->assertRedirect(route('admin.login'))
            ->assertSessionHas('warning');
        $this->get(route('admin.orders'))->assertRedirect(route('admin.login'));
        $this->get(route('admin.security'))->assertRedirect(route('admin.login'));
        $this->assertFalse(session()->has('admin_user'));

        $this->get(route('admin.2fa.challenge'))
            ->assertOk()
            ->assertSee($admin->email)
            ->assertSee('Two-Factor Verification');

        $this->from(route('admin.2fa.challenge'))
            ->post(route('admin.2fa.challenge.verify'), ['code' => 'abc123'])
            ->assertRedirect(route('admin.2fa.challenge'))
            ->assertSessionHas('error');
        $this->assertFalse(session()->has('admin_user'));
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.2fa.failed',
            'actor_admin_id' => $admin->id,
            'target_id' => $admin->id,
        ]);
        $failed = AuditLog::where('action', 'admin.2fa.failed')->firstOrFail();
        $this->assertSame(['stage' => 'challenge', 'reason' => 'invalid_code'], $failed->metadata);

        $twoFactor = app(TwoFactorService::class);
        $code = $twoFactor->currentCode($secret);

        $beforeChallenge = $this->app['session']->getId();
        $verify = $this->post(route('admin.2fa.challenge.verify'), ['code' => $code]);
        $verify->assertRedirect(route('admin.dashboard'));
        $afterChallenge = $this->app['session']->getId();
        $this->assertNotSame($beforeChallenge, $afterChallenge);

        $this->assertTrue(session('admin_user.two_factor_verified'));
        $this->assertTrue((bool) session('admin_user.two_factor_enrolled'));
        $this->assertSame((int) $admin->id, (int) session('admin_2fa_verified'));
        $this->assertFalse(session()->has('admin_2fa_pending'));

        $this->get(route('admin.dashboard'))->assertOk();
        $this->get(route('admin.security'))
            ->assertOk()
            ->assertSee('Enabled')
            ->assertSee('Remaining recovery codes');

        $verified = AuditLog::where('action', 'admin.2fa.verified')->firstOrFail();
        $this->assertSame(['method' => 'totp'], $verified->after);
        $loginLog = AuditLog::where('action', 'admin.login')->where('actor_admin_id', $admin->id)->latest('id')->firstOrFail();
        $this->assertSame(['two_factor' => true, 'method' => 'totp'], $loginLog->after);
        $this->assertAuditFieldsExclude(array_merge([$secret, $code, 'AdminPass!123'], $codes));

        $this->post(route('admin.logout'))->assertRedirect(route('admin.login'));
        $this->assertFalse(session()->has('admin_user'));

        $this->loginWithPassword($admin)->assertRedirect(route('admin.2fa.challenge'));
        $this->from(route('admin.2fa.challenge'))
            ->post(route('admin.2fa.challenge.verify'), ['code' => $code])
            ->assertRedirect(route('admin.2fa.challenge'))
            ->assertSessionHas('error');
        $this->assertFalse(session()->has('admin_user'));
        $this->assertSame(2, AuditLog::where('action', 'admin.2fa.failed')->count());
    }

    public function test_pending_challenge_blocks_protected_routes_and_tampered_session_flags_cannot_bypass(): void
    {
        config(['admin_2fa.enforcement' => 'optional']);
        $admin = $this->makeAdmin();
        $this->enrollCredential($admin, $secret, $codes);

        $baseUser = [
            'email' => $admin->email,
            'role' => 'Super Admin',
            'role_key' => 'super_admin',
            'permissions' => [],
        ];

        $this->withSession(['admin_user' => array_merge($baseUser, ['two_factor_verified' => false])])
            ->get(route('admin.dashboard'))
            ->assertRedirect(route('admin.login'))
            ->assertSessionHas('warning');
        $this->assertFalse(session()->has('admin_user'));

        $this->withSession([
            'admin_user' => array_merge($baseUser, ['two_factor_verified' => true]),
            'admin_2fa_verified' => (int) $admin->id + 1,
        ])->get(route('admin.dashboard'))
            ->assertRedirect(route('admin.login'));
        $this->assertFalse(session()->has('admin_user'));

        $this->withSession([
            'admin_user' => array_merge($baseUser, ['two_factor_verified' => true]),
        ])->get(route('admin.dashboard'))
            ->assertRedirect(route('admin.login'));
        $this->assertFalse(session()->has('admin_user'));

        $this->withSession([
            'admin_user' => array_merge($baseUser, ['two_factor_verified' => false]),
            'admin_2fa_verified' => (int) $admin->id,
        ])->get(route('admin.dashboard'))
            ->assertRedirect(route('admin.login'));
        $this->assertFalse(session()->has('admin_user'));

        $this->adminSession($admin)
            ->get(route('admin.dashboard'))
            ->assertRedirect(route('admin.login'));
        $this->assertFalse(session()->has('admin_user'));

        $this->withSession([
            'admin_user' => array_merge($baseUser, ['two_factor_verified' => true]),
            'admin_2fa_verified' => (int) $admin->id,
        ])->get(route('admin.dashboard'))
            ->assertOk();
        $this->assertTrue((bool) session('admin_user.two_factor_verified'));
        $this->assertSame((int) $admin->id, (int) session('admin_2fa_verified'));

        config(['admin_2fa.enforcement' => 'disabled']);
        $this->flushSession();
        $this->adminSession($admin)
            ->get(route('admin.dashboard'))
            ->assertOk();

        config(['admin_2fa.enforcement' => 'required']);
        $unenrolled = $this->makeAdmin('required.unenrolled@example.com');
        $this->flushSession();
        $this->adminSession($unenrolled)
            ->get(route('admin.dashboard'))
            ->assertRedirect(route('admin.login'))
            ->assertSessionHas('warning');
    }

    public function test_recovery_codes_are_normalized_single_use_and_challenge_is_rate_limited(): void
    {
        config(['admin_2fa.enforcement' => 'optional']);
        $admin = $this->makeAdmin();
        $this->enrollCredential($admin, $secret, $codes);

        $this->loginWithPassword($admin)->assertRedirect(route('admin.2fa.challenge'));

        $normalizedInput = strtolower(substr($codes[0], 0, 4)) . ' ' . strtolower(substr($codes[0], 5));
        $this->post(route('admin.2fa.challenge.verify'), ['code' => $normalizedInput])
            ->assertRedirect(route('admin.dashboard'));
        $this->assertTrue(session('admin_user.two_factor_verified'));

        $credential = AdminTwoFactorCredential::where('user_id', $admin->id)->firstOrFail();
        $this->assertCount(7, $credential->recovery_codes);
        $recoveryLog = AuditLog::where('action', 'admin.2fa.recovery_used')->firstOrFail();
        $this->assertSame(['remaining_codes_count' => 7], $recoveryLog->after);
        $verifiedLog = AuditLog::where('action', 'admin.2fa.verified')->latest('id')->firstOrFail();
        $this->assertSame(['method' => 'recovery'], $verifiedLog->after);
        $this->assertAuditFieldsExclude(array_merge([$codes[0], $codes[1], $secret, 'AdminPass!123']));

        $this->post(route('admin.logout'))->assertRedirect(route('admin.login'));
        $this->loginWithPassword($admin)->assertRedirect(route('admin.2fa.challenge'));

        $this->from(route('admin.2fa.challenge'))
            ->post(route('admin.2fa.challenge.verify'), ['code' => $codes[0]])
            ->assertRedirect(route('admin.2fa.challenge'))
            ->assertSessionHas('error');
        $this->assertFalse(session()->has('admin_user'));

        $this->post(route('admin.2fa.challenge.verify'), ['code' => $codes[1]])
            ->assertRedirect(route('admin.dashboard'));
        $this->assertTrue(session('admin_user.two_factor_verified'));
        $credential->refresh();
        $this->assertCount(6, $credential->recovery_codes);
        $this->assertSame(2, AuditLog::where('action', 'admin.2fa.recovery_used')->count());

        $this->post(route('admin.logout'))->assertRedirect(route('admin.login'));
        $this->resetRouteThrottle();
        $this->loginWithPassword($admin)->assertRedirect(route('admin.2fa.challenge'));

        for ($i = 1; $i <= 5; $i++) {
            $this->from(route('admin.2fa.challenge'))
                ->post(route('admin.2fa.challenge.verify'), ['code' => 'invalid-' . $i])
                ->assertRedirect(route('admin.2fa.challenge'))
                ->assertSessionHas('error');
        }
        $this->assertFalse(session()->has('admin_user'));

        $twoFactor = app(TwoFactorService::class);
        $validCode = $twoFactor->currentCode($secret);
        $this->post(route('admin.2fa.challenge.verify'), ['code' => $validCode])
            ->assertStatus(429);
        $this->assertFalse(session()->has('admin_user'));
    }

    public function test_required_mode_forces_staged_setup_before_admin_access_and_prevents_disablement(): void
    {
        config(['admin_2fa.enforcement' => 'required']);
        $admin = $this->makeAdmin();
        $this->assertDatabaseMissing('admin_two_factor_credentials', ['user_id' => $admin->id]);

        $this->loginWithPassword($admin)->assertRedirect(route('admin.2fa.setup'));
        $this->assertFalse(session()->has('admin_user'));
        $this->assertSame('setup', session('admin_2fa_pending.purpose'));

        $this->get(route('admin.dashboard'))->assertRedirect(route('admin.login'));
        $this->get(route('admin.security'))->assertRedirect(route('admin.login'));
        $this->assertFalse(session()->has('admin_user'));

        $this->get(route('admin.2fa.challenge'))->assertRedirect(route('admin.2fa.setup'));

        $setupPage = $this->get(route('admin.2fa.setup'));
        $setupPage->assertOk()
            ->assertSee($admin->email)
            ->assertSee('Set Up Two-Factor Authentication')
            ->assertSee('otpauth://totp/')
            ->assertSee('Confirm &amp; Enable 2FA', false);
        $secret = session('admin_2fa_setup_secret');
        $this->assertIsString($secret);
        $this->assertNotEmpty($secret);
        $setupPage->assertSee($secret);

        $this->from(route('admin.2fa.setup'))
            ->post(route('admin.2fa.setup.complete'), ['code' => 'abc123'])
            ->assertRedirect(route('admin.2fa.setup'))
            ->assertSessionHas('error');
        $this->assertDatabaseMissing('admin_two_factor_credentials', ['user_id' => $admin->id]);
        $this->assertFalse(session()->has('admin_user'));
        $this->assertSame(1, AuditLog::where('action', 'admin.2fa.failed')->count());

        $twoFactor = app(TwoFactorService::class);
        $currentCode = $twoFactor->currentCode($secret);
        $complete = $this->post(route('admin.2fa.setup.complete'), ['code' => $currentCode]);
        $complete->assertRedirect(route('admin.security'));
        $complete->assertSessionHas('success');
        $codes = session('new_recovery_codes');
        $this->assertCount(8, $codes);

        $credential = AdminTwoFactorCredential::where('user_id', $admin->id)->firstOrFail();
        $this->assertTrue($credential->isConfirmed());
        $this->assertTrue(session('admin_user.two_factor_verified'));
        $this->assertSame((int) $admin->id, (int) session('admin_2fa_verified'));
        $this->assertFalse(session()->has('admin_2fa_pending'));
        $this->assertFalse(session()->has('admin_2fa_setup_secret'));

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'admin.2fa.enrolled',
            'actor_admin_id' => $admin->id,
            'target_id' => $admin->id,
        ]);
        $loginLog = AuditLog::where('action', 'admin.login')->where('actor_admin_id', $admin->id)->latest('id')->firstOrFail();
        $this->assertSame(['two_factor' => true, 'method' => 'enrollment'], $loginLog->after);
        $this->assertAuditFieldsExclude(array_merge([$secret, $currentCode, 'AdminPass!123'], $codes));

        $this->get(route('admin.dashboard'))->assertOk();
        $this->get(route('admin.security'))
            ->assertOk()
            ->assertSee('Enabled')
            ->assertSee('mandatory for all admin accounts and cannot be disabled')
            ->assertDontSee('Disable Two-Factor Authentication')
            ->assertDontSee(route('admin.security.2fa.disable'));

        $credential->forceFill(['last_used_step' => $twoFactor->currentStep() - 2])->save();
        $disableCode = $twoFactor->currentCode($secret);
        $this->post(route('admin.security.2fa.disable'), [
            'password' => 'AdminPass!123',
            'code' => $disableCode,
        ])->assertRedirect(route('admin.security'))->assertSessionHas('error');

        $this->assertDatabaseHas('admin_two_factor_credentials', ['user_id' => $admin->id]);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'admin.2fa.disabled', 'actor_admin_id' => $admin->id]);
    }

    public function test_admin_can_disable_2fa_with_password_and_code_in_optional_mode(): void
    {
        config(['admin_2fa.enforcement' => 'optional']);
        $admin = $this->makeAdmin();
        $this->enrollCredential($admin, $secret, $codes);
        $twoFactor = app(TwoFactorService::class);

        $this->loginWithPassword($admin)->assertRedirect(route('admin.2fa.challenge'));
        $this->post(route('admin.2fa.challenge.verify'), ['code' => $twoFactor->currentCode($secret)])
            ->assertRedirect(route('admin.dashboard'));
        $this->assertTrue(session('admin_user.two_factor_verified'));

        $this->get(route('admin.security'))
            ->assertOk()
            ->assertSee('Enabled')
            ->assertSee('Disable Two-Factor Authentication');

        $this->from(route('admin.security'))
            ->post(route('admin.security.2fa.disable'), [
                'password' => 'WrongPassword!999',
                'code' => $codes[0],
            ])
            ->assertRedirect(route('admin.security'))
            ->assertSessionHas('error');
        $this->assertDatabaseHas('admin_two_factor_credentials', ['user_id' => $admin->id]);
        $failed = AuditLog::where('action', 'admin.2fa.failed')->latest('id')->firstOrFail();
        $this->assertSame(['stage' => 'disable', 'reason' => 'invalid_password'], $failed->metadata);

        $this->post(route('admin.security.2fa.disable'), [
            'password' => 'AdminPass!123',
            'code' => 'abc123',
        ])->assertRedirect(route('admin.security'))->assertSessionHas('error');
        $this->assertDatabaseHas('admin_two_factor_credentials', ['user_id' => $admin->id]);
        $failed = AuditLog::where('action', 'admin.2fa.failed')->latest('id')->firstOrFail();
        $this->assertSame(['stage' => 'disable', 'reason' => 'invalid_code'], $failed->metadata);

        $this->post(route('admin.security.2fa.disable'), [
            'password' => 'AdminPass!123',
            'code' => $codes[0],
        ])->assertRedirect(route('admin.security'))->assertSessionHas('success');

        $this->assertDatabaseMissing('admin_two_factor_credentials', ['user_id' => $admin->id]);
        $this->assertTrue(session('admin_user.two_factor_verified'));
        $this->assertFalse((bool) session('admin_user.two_factor_enrolled'));
        $disabled = AuditLog::where('action', 'admin.2fa.disabled')->firstOrFail();
        $this->assertSame($admin->id, $disabled->actor_admin_id);
        $this->assertSame(['method' => 'recovery'], $disabled->after);
        $this->assertAuditFieldsExclude(array_merge([$codes[0], $secret, 'AdminPass!123']));

        $this->get(route('admin.security'))
            ->assertOk()
            ->assertSee('Not enabled')
            ->assertSee('Start 2FA Setup');

        $this->post(route('admin.logout'))->assertRedirect(route('admin.login'));
        $this->resetRouteThrottle();
        $this->loginWithPassword($admin)->assertRedirect(route('admin.dashboard'));
        $this->assertFalse((bool) session('admin_user.two_factor_verified'));
        $loginLog = AuditLog::where('action', 'admin.login')->where('actor_admin_id', $admin->id)->latest('id')->firstOrFail();
        $this->assertSame(['two_factor' => false], $loginLog->after);
    }

    public function test_cli_reset_recovers_locked_out_admin_and_audits_without_secret(): void
    {
        config(['admin_2fa.enforcement' => 'required']);
        $admin = $this->makeAdmin();
        $this->enrollCredential($admin, $secret, $codes);
        $this->assertDatabaseHas('admin_two_factor_credentials', ['user_id' => $admin->id]);

        $this->artisan('admin:2fa:reset', ['email' => $admin->email])
            ->expectsOutput('Two-factor authentication reset for ' . $admin->email . '. They can sign in and enroll again.')
            ->assertExitCode(0);

        $this->assertDatabaseMissing('admin_two_factor_credentials', ['user_id' => $admin->id]);
        $log = AuditLog::where('action', 'admin.2fa.reset_cli')->latest('id')->firstOrFail();
        $this->assertNull($log->actor_admin_id);
        $this->assertSame('User', $log->target_type);
        $this->assertSame($admin->id, $log->target_id);
        $this->assertSame(['had_credential' => true], $log->after);
        $this->assertSame(['email' => $admin->email], $log->metadata);
        $this->assertAuditFieldsExclude(array_merge([$secret, $codes[0], 'AdminPass!123']));

        $this->artisan('admin:2fa:reset', ['email' => $admin->email])
            ->expectsOutput('No two-factor credential existed for ' . $admin->email . '.')
            ->assertExitCode(0);
        $this->assertSame(2, AuditLog::where('action', 'admin.2fa.reset_cli')->count());

        $student = $this->makeStudent();
        $count = AuditLog::where('action', 'admin.2fa.reset_cli')->count();
        $this->artisan('admin:2fa:reset', ['email' => $student->email])
            ->expectsOutput('No active staff account found for that email address.')
            ->assertExitCode(1);
        $this->artisan('admin:2fa:reset', ['email' => 'missing.staff@example.com'])
            ->expectsOutput('No active staff account found for that email address.')
            ->assertExitCode(1);
        $this->assertSame($count, AuditLog::where('action', 'admin.2fa.reset_cli')->count());

        $this->loginWithPassword($admin)->assertRedirect(route('admin.2fa.setup'));
        $this->assertFalse(session()->has('admin_user'));
        $this->assertSame('setup', session('admin_2fa_pending.purpose'));
    }

    public function test_student_and_admin_sessions_and_auth_remain_isolated(): void
    {
        config(['admin_2fa.enforcement' => 'optional']);
        $admin = $this->makeAdmin();
        $this->enrollCredential($admin, $secret, $codes);
        $student = $this->makeStudent();
        $twoFactor = app(TwoFactorService::class);

        $this->post(route('login.submit'), [
            'email' => $student->email,
            'password' => 'StudentPass!123',
        ])->assertRedirect(route('home'));
        $this->assertAuthenticatedAs($student);
        $this->get(route('student.announcements'))->assertOk();

        $this->get(route('admin.dashboard'))
            ->assertRedirect(route('admin.login'))
            ->assertSessionHas('warning');
        $this->assertFalse(session()->has('admin_user'));
        $this->assertAuthenticatedAs($student);
        $this->get(route('student.announcements'))->assertOk();

        $this->post(route('logout'))->assertRedirect(route('home'));
        Auth::logout();
        $this->assertGuest();

        $this->loginWithPassword($admin)->assertRedirect(route('admin.2fa.challenge'));
        $this->post(route('admin.2fa.challenge.verify'), ['code' => $twoFactor->currentCode($secret)])
            ->assertRedirect(route('admin.dashboard'));
        $this->assertTrue(session('admin_user.two_factor_verified'));
        $this->get(route('admin.dashboard'))->assertOk();

        $this->assertGuest();
        $this->get(route('student.announcements'))->assertRedirect(route('login'));
        $this->get(route('admin.dashboard'))->assertOk();
        $this->assertTrue(session('admin_user.two_factor_verified'));
    }
}
