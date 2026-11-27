<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class EnsureActiveUser
{
    public function handle(Request $request, Closure $next)
    {
        $user = $request->is('api/*') ? Auth::guard('sanctum')->user() : $request->user();
        $user?->refresh();
        if ($user && ($user->suspended_at || ($request->hasSession() && (int) $request->session()->get('auth_session_version', 0) !== (int) $user->session_version))) {
            if ($request->hasSession()) {
                Auth::guard('web')->logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }
            abort(403, 'Account access has been revoked.');
        }

        return $next($request);
    }
}
