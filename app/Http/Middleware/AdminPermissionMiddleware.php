<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class AdminPermissionMiddleware
{
    /**
     * Allow Super Admin through, and staff only for granted permissions.
     * Multiple alternatives may be passed using a pipe: "courses.create|courses.edit".
     */
    public function handle(Request $request, Closure $next, string $permission)
    {
        $admin = session('admin_user');

        if (! $admin) {
            return redirect()->route('admin.login');
        }

        if (($admin['role_key'] ?? '') === 'super_admin' || ! empty($admin['is_super_admin'])) {
            return $next($request);
        }

        $permissions = (array) ($admin['permissions'] ?? []);
        $required = array_filter(explode('|', $permission), fn ($item) => $item !== '');

        $allowed = false;
        foreach ($required as $item) {
            if (in_array($item, $permissions, true)) {
                $allowed = true;
                break;
            }
        }

        if ($allowed) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            abort(403, 'Your staff account is not authorized for this action.');
        }

        return redirect()->route('admin.dashboard')
            ->with('error', 'Your staff account does not have access to that section.');
    }
}
