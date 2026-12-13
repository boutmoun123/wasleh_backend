<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\TransientToken;
use Symfony\Component\HttpFoundation\Response;

class EnsureBrowserSessionIsCurrent
{
    public static function isBrowserRequest(Request $request): bool
    {
        return $request->headers->has('Origin') || $request->headers->has('Referer')
            || $request->headers->has('Sec-Fetch-Site') || $request->headers->has('Sec-Fetch-Mode');
    }

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($request->hasSession() && $user?->currentAccessToken() instanceof TransientToken) {
            $session = $request->session();
            $issued = $session->get('wasla.session_issued');
            if ($session->get('wasla.session_version') !== $user->session_version
                || ! is_int($issued)
                || $issued + config('wasla.session_max_minutes') * 60 <= now()->timestamp) {
                Auth::guard('web')->logoutCurrentDevice();
                $session->invalidate();
                $session->regenerateToken();
                abort(401, 'Unauthenticated.');
            }
        }

        $response = $next($request);
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
