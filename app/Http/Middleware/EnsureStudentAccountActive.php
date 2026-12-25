<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class EnsureStudentAccountActive
{
    public function handle(Request $request, Closure $next)
    {
        $user = Auth::user();

        $sessionEpochMismatch = $user
            && $user->role === 'student'
            && (int) $user->session_epoch > 0
            && (int) session('student_session_epoch', 0) !== (int) $user->session_epoch;

        if (! $user || $user->role !== 'student' || ($user->isAccountActive() && ! $sessionEpochMismatch)) {
            return $next($request);
        }

        $adminSession = session('admin_user');

        Auth::logout();
        User::query()->whereKey($user->id)->update(['remember_token' => null]);
        session()->forget('user');
        session()->invalidate();
        session()->regenerateToken();

        if ($adminSession !== null) {
            session(['admin_user' => $adminSession]);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Your student account is no longer active.',
            ], 401);
        }

        return redirect()->route('login')
            ->with('error', 'Your student account is no longer active. Please contact the academic desk if you need help.');
    }
}
