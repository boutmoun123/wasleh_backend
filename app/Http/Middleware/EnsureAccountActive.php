<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccountActive
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        abort_unless($user && $user->is_active, 403, 'This account is disabled.');
        abort_unless($user->is_verified, 403, 'This account is unverified.');
        abort_if($user->role === 'employer' && $user->company()->whereNotNull('frozen_at')->exists(), 403, 'This company account is frozen.');

        return $next($request);
    }
}
