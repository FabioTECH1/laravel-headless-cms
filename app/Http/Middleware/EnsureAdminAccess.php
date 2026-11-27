<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class EnsureAdminAccess
{
    public function handle(Request $request, Closure $next)
    {
        if (! $request->routeIs('admin.logout')) {
            abort_unless($request->user()?->canAccessAdmin(), 403, 'Admin panel access is unavailable.');
            if ($request->routeIs('admin.roles.*', 'admin.webhooks.*')) {
                abort_unless($request->user()->isPrivilegedAdmin(), 403);
            }
        }

        return $next($request);
    }
}
