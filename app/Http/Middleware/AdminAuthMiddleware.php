<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\PermissionService;
use Closure;
use Illuminate\Http\Request;

class AdminAuthMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return mixed
     */
    public function handle(Request $request, Closure $next)
    {
        if (! session()->has('admin_user')) {
            return redirect()->route('admin.login')->with('warning', 'Please sign in to access the DoctorsInn Admin Portal.');
        }

        $rbac = app(PermissionService::class);
        $rbac->flushCache();

        // Re-check the account and recompute effective permissions on every
        // admin request. Role edits, override changes, deactivation, deletion
        // and role deactivation therefore take effect immediately, without a
        // database query per individual permission check.
        $email = session('admin_user.email');
        $user = $email ? User::where('email', $email)->first() : null;

        if ($user && $user->role === 'sales_agent') {
            session()->forget('admin_user');

            return redirect()->route('agent.dashboard')
                ->with('warning', 'Sales agent accounts cannot access the Admin Portal.');
        }

        if (! $user || $user->is_active === false || $user->isDeletedAccount() || ! $rbac->isActiveStaff($user)) {
            session()->forget('admin_user');

            return redirect()->route('admin.login')->with('warning', 'Your staff account is no longer active.');
        }

        $role = $rbac->role($user->role);
        $current = (array) session('admin_user', []);
        $twoFactor = app(\App\Services\TwoFactorService::class);

        if (! $twoFactor->isDisabled()) {
            $hasCredential = $twoFactor->hasConfirmed($user);

            if ($hasCredential || $twoFactor->isRequired()) {
                $verified = ($current['two_factor_verified'] ?? false) === true
                    && (int) session('admin_2fa_verified', 0) === (int) $user->id;

                if (! $verified) {
                    session()->forget(['admin_user', 'admin_2fa_verified']);
                    app(\App\Services\AdminSessionService::class)->clear($request);

                    return redirect()->route('admin.login')
                        ->with('warning', 'Two-factor authentication verification is required. Please sign in again.');
                }
            }
        }

        session(['admin_user' => array_merge($current, [
            'name' => $user->name ?: ($current['name'] ?? 'Staff Member'),
            'email' => $user->email,
            'role' => $rbac->displayRole($user->role),
            'role_key' => $user->role,
            'permissions' => $rbac->effectivePermissions($user, $role),
            'is_super_admin' => $rbac->isSuperAdmin($user),
            'data_scope' => $rbac->dataScope($user, $role),
        ])]);

        return $next($request);
    }
}
