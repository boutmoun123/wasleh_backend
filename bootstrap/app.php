<?php

use App\Http\Middleware\EnsureAccountActive;
use App\Http\Middleware\EnsureBrowserSessionIsCurrent;
use App\Http\Middleware\EnsureFeatureEnabled;
use App\Http\Middleware\RequirePreviewAccessKey;
use App\Http\Middleware\ThrottleProfileUploads;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->statefulApi();
        $middleware->prependToGroup('api', RequirePreviewAccessKey::class);
        $middleware->alias(['feature' => EnsureFeatureEnabled::class, 'uploads.profile' => ThrottleProfileUploads::class]);
        $middleware->prependToPriorityList(AuthenticatesRequests::class, EnsureFeatureEnabled::class);
        $middleware->prependToPriorityList(ThrottleRequests::class, EnsureBrowserSessionIsCurrent::class);
        $middleware->prependToPriorityList(ThrottleRequests::class, EnsureAccountActive::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['current_password', 'password', 'password_confirmation', 'otp', 'reset_token']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
