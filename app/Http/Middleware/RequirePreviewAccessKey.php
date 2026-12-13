<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequirePreviewAccessKey
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $accessKey = config('preview.access_key');

        if (! is_string($accessKey) || $accessKey === '') {
            return $next($request);
        }

        $providedKey = $request->header('X-Preview-Key');

        if (! is_string($providedKey) || ! hash_equals($accessKey, $providedKey)) {
            return new JsonResponse([
                'status' => 'error',
                'message' => 'Preview access key is missing or invalid.',
            ], Response::HTTP_FORBIDDEN);
        }

        return $next($request);
    }
}
