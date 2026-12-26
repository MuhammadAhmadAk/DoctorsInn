<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;

class AdminSessionService
{
    public function __construct(protected PermissionService $rbac)
    {
    }

    public function establish(Request $request, User $user): void
    {
        $role = $this->rbac->role((string) $user->role);

        $request->session()->regenerate();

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
            ],
        ]);

        $user->forceFill(['last_login_at' => now()])->save();
    }

    public function clear(Request $request): void
    {
        $request->session()->forget('admin_user');
    }
}
