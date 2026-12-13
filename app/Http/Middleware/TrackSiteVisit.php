<?php

namespace App\Http\Middleware;

use App\Services\SiteVisits;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class TrackSiteVisit
{
    public function __construct(private SiteVisits $visits) {}

    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($request->isMethod('GET') && $response->isSuccessful()) {
            $this->visits->record($request);
        }

        return $response;
    }
}
