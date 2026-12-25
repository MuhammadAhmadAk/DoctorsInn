<?php

namespace App\Http\Middleware;

use App\Models\SalesAgent;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class AgentAuthMiddleware
{
    public function handle(Request $request, Closure $next)
    {
        if (! Auth::check()) {
            return redirect()->route('login', ['redirect' => route('agent.dashboard')])
                ->with('warning', 'Please sign in to access your sales agent dashboard.');
        }

        $user = Auth::user();

        if ($user->role !== 'sales_agent') {
            abort(403, 'This area is restricted to sales agents.');
        }

        $agent = SalesAgent::query()->where('user_id', $user->id)->first();

        if ($user->is_active === false || ! $agent || ! $agent->is_active) {
            Auth::logout();
            session()->forget('user');
            session()->invalidate();
            session()->regenerateToken();

            return redirect()->route('login')
                ->with('error', 'Your sales agent account is inactive. Contact the admin desk.');
        }

        return $next($request);
    }
}
