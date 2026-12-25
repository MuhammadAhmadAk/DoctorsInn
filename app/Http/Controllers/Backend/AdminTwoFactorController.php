<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AdminSessionService;
use App\Services\AuditLogger;
use App\Services\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

class AdminTwoFactorController extends Controller
{
    public function __construct(
        protected TwoFactorService $twoFactor,
        protected AdminSessionService $session,
        protected AuditLogger $audit
    ) {
    }

    protected function pending(): ?array
    {
        $pending = session('admin_2fa_pending');

        if (! is_array($pending) || empty($pending['user_id']) || empty($pending['expires_at'])) {
            return null;
        }

        if ((int) $pending['expires_at'] < now()->timestamp) {
            session()->forget('admin_2fa_pending');

            return null;
        }

        return $pending;
    }

    protected function pendingUser(array $pending): ?User
    {
        $user = User::query()->find($pending['user_id'] ?? null);

        if (! $user || $user->role === 'sales_agent' || $user->is_active === false || $user->isDeletedAccount()) {
            return null;
        }

        if (! app(\App\Services\PermissionService::class)->isActiveStaff($user)) {
            return null;
        }

        return $user;
    }

    protected function rateKey(string $scope, string $identity, Request $request): string
    {
        return 'admin-2fa:' . $scope . ':' . $identity . '|' . (string) $request->ip();
    }

    public function showChallenge(Request $request)
    {
        if (session('admin_user') && ! empty(session('admin_user.two_factor_verified'))) {
            return redirect()->route('admin.dashboard');
        }

        $pending = $this->pending();
        if (! $pending) {
            return redirect()->route('admin.login')->with('warning', 'Please sign in to continue.');
        }

        if (($pending['purpose'] ?? 'challenge') === 'setup') {
            return redirect()->route('admin.2fa.setup');
        }

        $user = $this->pendingUser($pending);
        if (! $user || ! $this->twoFactor->hasConfirmed($user)) {
            session()->forget('admin_2fa_pending');

            return redirect()->route('admin.login')->with('warning', 'Please sign in to continue.');
        }

        return view('backend.auth.two-factor-challenge', ['email' => $user->email]);
    }

    public function verifyChallenge(Request $request)
    {
        $data = $request->validate([
            'code' => 'required|string|max:32',
        ]);

        $pending = $this->pending();
        if (! $pending || ($pending['purpose'] ?? 'challenge') !== 'challenge') {
            return redirect()->route('admin.login')->with('warning', 'Your verification session has expired. Please sign in again.');
        }

        $user = $this->pendingUser($pending);
        if (! $user || ! $this->twoFactor->hasConfirmed($user)) {
            session()->forget('admin_2fa_pending');

            return redirect()->route('admin.login')->with('warning', 'Please sign in again.');
        }

        $key = $this->rateKey('challenge', (string) $user->id, $request);
        if (RateLimiter::tooManyAttempts($key, 5)) {
            abort(429, 'Too many verification attempts. Please wait a minute and try again.');
        }

        $result = $this->twoFactor->verify($user, $data['code']);

        if (! $result['ok']) {
            RateLimiter::hit($key, 60);
            $this->audit->recordFor($user, 'admin.2fa.failed', $user, [], [], [
                'stage' => 'challenge',
                'reason' => 'invalid_code',
            ], $request);

            return back()->with('error', 'Invalid authentication code. Please try again.');
        }

        RateLimiter::clear($key);
        $this->session->establish($request, $user, true, true);

        if ($result['method'] === 'recovery') {
            $this->audit->recordFor($user, 'admin.2fa.recovery_used', $user, [], [
                'remaining_codes_count' => $this->twoFactor->remainingRecoveryCodes($user),
            ], [], $request);
        }

        $this->audit->recordFor($user, 'admin.2fa.verified', $user, [], [
            'method' => $result['method'],
        ], [], $request);
        $this->audit->recordFor($user, 'admin.login', $user, [], [
            'two_factor' => true,
            'method' => $result['method'],
        ], [], $request);

        return redirect()->intended(route('admin.dashboard'))
            ->with('success', 'Two-factor verification successful. Welcome to DoctorsInn Admin Studio!');
    }

    public function showPendingSetup(Request $request)
    {
        $pending = $this->pending();
        if (! $pending || ($pending['purpose'] ?? '') !== 'setup') {
            return redirect()->route('admin.login')->with('warning', 'Please sign in to continue.');
        }

        $user = $this->pendingUser($pending);
        if (! $user) {
            session()->forget('admin_2fa_pending');

            return redirect()->route('admin.login')->with('warning', 'Please sign in again.');
        }

        if ($this->twoFactor->hasConfirmed($user)) {
            session()->forget('admin_2fa_pending');

            return redirect()->route('admin.login')->with('warning', 'Please sign in again.');
        }

        $secret = session('admin_2fa_setup_secret');
        $startedAt = (int) session('admin_2fa_setup_started_at', 0);
        $maxAge = (int) config('admin_2fa.pending_ttl_minutes', 10) * 60;

        if (! is_string($secret) || $secret === '' || $startedAt <= 0 || (now()->timestamp - $startedAt) > $maxAge) {
            $secret = $this->twoFactor->generateSecret();
            session([
                'admin_2fa_setup_secret' => $secret,
                'admin_2fa_setup_started_at' => now()->timestamp,
            ]);
        }

        return view('backend.auth.two-factor-setup', [
            'email' => $user->email,
            'secret' => $secret,
            'otpauthUrl' => $this->twoFactor->otpauthUrl($user, $secret),
            'enforcement' => $this->twoFactor->enforcement(),
        ]);
    }

    public function completePendingSetup(Request $request)
    {
        $data = $request->validate([
            'code' => 'required|string|max:16',
        ]);

        $pending = $this->pending();
        if (! $pending || ($pending['purpose'] ?? '') !== 'setup') {
            return redirect()->route('admin.login')->with('warning', 'Your setup session has expired. Please sign in again.');
        }

        $user = $this->pendingUser($pending);
        if (! $user) {
            session()->forget('admin_2fa_pending');

            return redirect()->route('admin.login')->with('warning', 'Please sign in again.');
        }

        $key = $this->rateKey('setup', (string) $user->id, $request);
        if (RateLimiter::tooManyAttempts($key, 5)) {
            abort(429, 'Too many verification attempts. Please wait a minute and try again.');
        }

        $secret = session('admin_2fa_setup_secret');
        $startedAt = (int) session('admin_2fa_setup_started_at', 0);
        $maxAge = (int) config('admin_2fa.pending_ttl_minutes', 10) * 60;

        if (! is_string($secret) || $secret === '' || $startedAt <= 0 || (now()->timestamp - $startedAt) > $maxAge) {
            return redirect()->route('admin.2fa.setup')->with('error', 'Setup session expired. Please scan the new setup key.');
        }

        $step = $this->twoFactor->verifyTotpForSecret($secret, $data['code'], null);
        if ($step === null) {
            RateLimiter::hit($key, 60);
            $this->audit->recordFor($user, 'admin.2fa.failed', $user, [], [], [
                'stage' => 'enrollment',
                'reason' => 'invalid_code',
            ], $request);

            return back()->with('error', 'Invalid authentication code. Please try again.');
        }

        RateLimiter::clear($key);
        $plainCodes = $this->twoFactor->generateRecoveryCodes();
        $this->twoFactor->enroll($user, $secret, $step, $plainCodes);

        session()->forget(['admin_2fa_setup_secret', 'admin_2fa_setup_started_at']);
        $this->session->establish($request, $user, true, true);

        $this->audit->recordFor($user, 'admin.2fa.enrolled', $user, [], [
            'issued_codes_count' => count($plainCodes),
        ], [], $request);
        $this->audit->recordFor($user, 'admin.login', $user, [], [
            'two_factor' => true,
            'method' => 'enrollment',
        ], [], $request);

        return redirect()->route('admin.security')
            ->with('success', 'Two-factor authentication is now enabled.')
            ->with('new_recovery_codes', $plainCodes);
    }

    public function settings(Request $request)
    {
        $actor = app(\App\Services\PermissionService::class)->actingAdmin();
        abort_unless($actor, 403);

        $credential = $this->twoFactor->credential($actor);
        $setupSecret = session('admin_2fa_enroll_secret');
        $startedAt = (int) session('admin_2fa_enroll_started_at', 0);
        $maxAge = (int) config('admin_2fa.pending_ttl_minutes', 10) * 60;

        if ($setupSecret && ($startedAt <= 0 || (now()->timestamp - $startedAt) > $maxAge)) {
            session()->forget(['admin_2fa_enroll_secret', 'admin_2fa_enroll_started_at']);
            $setupSecret = null;
        }

        $newRecoveryCodes = session('new_recovery_codes', []);

        return view('backend.security.index', [
            'actor' => $actor,
            'credential' => $credential,
            'twoFactorEnabled' => $credential && $credential->isConfirmed(),
            'remainingRecoveryCodes' => $this->twoFactor->remainingRecoveryCodes($actor),
            'enforcement' => $this->twoFactor->enforcement(),
            'setupSecret' => $setupSecret,
            'otpauthUrl' => $setupSecret ? $this->twoFactor->otpauthUrl($actor, $setupSecret) : null,
            'newRecoveryCodes' => is_array($newRecoveryCodes) ? $newRecoveryCodes : [],
        ]);
    }

    public function startEnroll(Request $request)
    {
        $actor = app(\App\Services\PermissionService::class)->actingAdmin();
        abort_unless($actor, 403);

        if ($this->twoFactor->hasConfirmed($actor)) {
            return redirect()->route('admin.security')->with('warning', 'Two-factor authentication is already enabled.');
        }

        $secret = $this->twoFactor->generateSecret();
        session([
            'admin_2fa_enroll_secret' => $secret,
            'admin_2fa_enroll_started_at' => now()->timestamp,
        ]);

        return redirect()->route('admin.security');
    }

    public function confirmEnroll(Request $request)
    {
        $actor = app(\App\Services\PermissionService::class)->actingAdmin();
        abort_unless($actor, 403);

        $data = $request->validate([
            'code' => 'required|string|max:16',
        ]);

        if ($this->twoFactor->hasConfirmed($actor)) {
            return redirect()->route('admin.security')->with('warning', 'Two-factor authentication is already enabled.');
        }

        $key = $this->rateKey('enroll', (string) $actor->id, $request);
        if (RateLimiter::tooManyAttempts($key, 5)) {
            abort(429, 'Too many verification attempts. Please wait a minute and try again.');
        }

        $secret = session('admin_2fa_enroll_secret');
        $startedAt = (int) session('admin_2fa_enroll_started_at', 0);
        $maxAge = (int) config('admin_2fa.pending_ttl_minutes', 10) * 60;

        if (! is_string($secret) || $secret === '' || $startedAt <= 0 || (now()->timestamp - $startedAt) > $maxAge) {
            session()->forget(['admin_2fa_enroll_secret', 'admin_2fa_enroll_started_at']);

            return redirect()->route('admin.security')->with('error', 'Setup key expired. Start setup again.');
        }

        $step = $this->twoFactor->verifyTotpForSecret($secret, $data['code'], null);
        if ($step === null) {
            RateLimiter::hit($key, 60);
            $this->audit->recordFor($actor, 'admin.2fa.failed', $actor, [], [], [
                'stage' => 'enrollment',
                'reason' => 'invalid_code',
            ], $request);

            return back()->with('error', 'Invalid authentication code. Please try again.');
        }

        RateLimiter::clear($key);
        $plainCodes = $this->twoFactor->generateRecoveryCodes();
        $this->twoFactor->enroll($actor, $secret, $step, $plainCodes);

        session()->forget(['admin_2fa_enroll_secret', 'admin_2fa_enroll_started_at']);
        $request->session()->regenerate();
        session([
            'admin_user.two_factor_verified' => true,
            'admin_user.two_factor_enrolled' => true,
            'admin_2fa_verified' => (int) $actor->id,
        ]);

        $this->audit->recordFor($actor, 'admin.2fa.enrolled', $actor, [], [
            'issued_codes_count' => count($plainCodes),
        ], [], $request);

        return redirect()->route('admin.security')
            ->with('success', 'Two-factor authentication is now enabled.')
            ->with('new_recovery_codes', $plainCodes);
    }

    public function disable(Request $request)
    {
        $actor = app(\App\Services\PermissionService::class)->actingAdmin();
        abort_unless($actor, 403);

        if ($this->twoFactor->isRequired()) {
            return redirect()->route('admin.security')
                ->with('error', 'Two-factor authentication is required by policy and cannot be disabled.');
        }

        $data = $request->validate([
            'password' => 'required|string',
            'code' => 'required|string|max:32',
        ]);

        $key = $this->rateKey('disable', (string) $actor->id, $request);
        if (RateLimiter::tooManyAttempts($key, 5)) {
            abort(429, 'Too many verification attempts. Please wait a minute and try again.');
        }

        if (! Hash::check($data['password'], (string) $actor->password)) {
            RateLimiter::hit($key, 60);
            $this->audit->recordFor($actor, 'admin.2fa.failed', $actor, [], [], [
                'stage' => 'disable',
                'reason' => 'invalid_password',
            ], $request);

            return back()->with('error', 'Invalid password or authentication code.');
        }

        $result = $this->twoFactor->verify($actor, $data['code']);
        if (! $result['ok']) {
            RateLimiter::hit($key, 60);
            $this->audit->recordFor($actor, 'admin.2fa.failed', $actor, [], [], [
                'stage' => 'disable',
                'reason' => 'invalid_code',
            ], $request);

            return back()->with('error', 'Invalid password or authentication code.');
        }

        RateLimiter::clear($key);
        $this->twoFactor->disable($actor);

        $request->session()->regenerate();
        session([
            'admin_user.two_factor_verified' => true,
            'admin_user.two_factor_enrolled' => false,
            'admin_2fa_verified' => (int) $actor->id,
        ]);

        $this->audit->recordFor($actor, 'admin.2fa.disabled', $actor, [], [
            'method' => $result['method'],
        ], [], $request);

        return redirect()->route('admin.security')->with('success', 'Two-factor authentication has been disabled.');
    }
}
