<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;

class AdminSessionService
{
    public function __construct(protected PermissionService $rbac)
    {
    }

    public function establish(Request $request, User $user, bool $twoFactorVerified, bool $twoFactorEnrolled): void
    {
        $role = $this->rbac->role((string) $user->role);

        $request->session()->regenerate();
        $request->session()->forget('admin_2fa_pending');

        session([
            'admin_user' => [
                'name' => $user->name ?: 'Staff Member',
                'email' => $user->email,
                'role' => $this->rbac->displayRole($user->role),
                'role_key' => $user->role,
                'permissions' => $this->rbac->effectivePermissions($user, $role),
                'is_super_admin' => $this->rbac->isSuperAdmin($user),
                'data_scope' => $this->rbac->dataScope($user, $role),
                'avatar' => 'frontend/img/team/team_2_1.jpg',
                'logged_in_at' => now()->format('M d, Y h:i A'),
                'two_factor_verified' => $twoFactorVerified,
                'two_factor_enrolled' => $twoFactorEnrolled,
            ],
            'admin_2fa_verified' => $twoFactorVerified ? (int) $user->id : 0,
        ]);

        $user->forceFill(['last_login_at' => now()])->save();
    }

    public function pendingPayload(User $user, string $purpose = 'challenge'): array
    {
        return [
            'user_id' => (int) $user->id,
            'email' => $user->email,
            'purpose' => $purpose,
            'expires_at' => now()->addMinutes((int) config('admin_2fa.pending_ttl_minutes', 10))->timestamp,
        ];
    }

    public function clear(Request $request): void
    {
        $request->session()->forget([
            'admin_user', 'admin_2fa_verified', 'admin_2fa_pending',
            'admin_2fa_setup_secret', 'admin_2fa_setup_started_at',
            'admin_2fa_enroll_secret', 'admin_2fa_enroll_started_at',
        ]);
    }
}
