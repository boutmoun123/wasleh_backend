<?php

namespace App\Providers;

use App\Http\Middleware\EnsureBrowserSessionIsCurrent;
use App\Models\User;
use App\Services\AdminAccess;
use App\Services\LegacyMigrationGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen(CommandStarting::class, LegacyMigrationGuard::class);
        foreach (AdminAccess::PERMISSIONS as $permission) {
            Gate::define($permission, fn (User $user): bool => in_array($permission, $user->adminPermissions(), true));
        }

        Sanctum::authenticateAccessTokensUsing(function (PersonalAccessToken $token, bool $valid): bool {
            $request = request();

            return $valid && config('wasla.allow_native_tokens') && $token->name !== 'wasla-api'
                && ! EnsureBrowserSessionIsCurrent::isBrowserRequest($request);
        });

        RateLimiter::for('login', fn (Request $request): array => $this->authLimits($request, 10, 60));
        RateLimiter::for('otp-verify', fn (Request $request): array => $this->authLimits($request, 8, 30));
        RateLimiter::for('otp-delivery', fn (Request $request): array => $this->authLimits($request, 3, 15));
        RateLimiter::for('password-reset', fn (Request $request): array => $this->authLimits($request, 8, 30));
        RateLimiter::for('password-change', fn (Request $request): array => [
            Limit::perMinute(5)->by('account:'.$request->user()->id),
            Limit::perMinute(30)->by('ip:'.$request->ip()),
        ]);
        RateLimiter::for('uploads', fn (Request $request): array => [
            Limit::perMinute(10)->by('account:'.$request->user()->id),
            Limit::perMinute(30)->by('ip:'.$request->ip()),
        ]);
    }

    /** @return array<int, Limit> */
    private function authLimits(Request $request, int $perAccountAndIp, int $perIp): array
    {
        $email = $request->input('email');
        $email = is_string($email) ? Str::lower($email) : '';

        return [
            Limit::perMinute($perIp)->by('ip:'.$request->ip()),
            Limit::perMinute($perAccountAndIp)->by('email-ip:'.hash('sha256', $email.'|'.$request->ip())),
        ];
    }
}
