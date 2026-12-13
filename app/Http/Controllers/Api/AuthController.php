<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureBrowserSessionIsCurrent;
use App\Http\Requests\Auth\ChangePasswordRequest;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use App\Http\Requests\Auth\VerifyPasswordResetOtpRequest;
use App\Jobs\DeliverAuthChallenge;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

class AuthController extends Controller
{
    public function register(RegisterRequest $request): JsonResponse
    {
        $data = $request->validated();
        $this->dispatchChallenge(Str::lower($data['email']), 'verification', [
            'name' => $data['name'], 'role' => $data['role'], 'password' => Hash::make($data['password']),
        ]);

        return response()->json([
            'status' => 'success',
            'message' => 'إذا كان التسجيل متاحًا لهذا البريد، ستصلك تعليمات التفعيل.',
        ], 201)->header('Cache-Control', 'no-store');
    }

    public function verifyOtp(Request $request): JsonResponse
    {
        $this->requireAuthTransport($request);
        $data = $request->validate(['email' => ['required', 'email', 'max:255'], 'otp' => ['required', 'digits:6'],
            'password' => ['nullable', 'string', 'max:1024']]);

        return DB::transaction(function () use ($data, $request): JsonResponse {
            $user = User::forAuthEmail(Str::lower($data['email']))->lockForUpdate()->first();
            if (! $user || ! $user->is_active || $user->is_verified || ! $user->otp_code || ! $user->otp_expires_at
                || $user->otp_expires_at->isPast() || $user->otp_attempts >= 5
                || ($user->registration_password_confirm && ! Hash::check($data['password'] ?? '', $user->password))) {
                return response()->json(['status' => 'error', 'message' => 'رمز التفعيل غير صحيح أو منتهي الصلاحية.'], 400);
            }
            if (! Hash::check($data['otp'], $user->otp_code)) {
                $user->increment('otp_attempts');

                return response()->json(['status' => 'error', 'message' => 'رمز التفعيل غير صحيح أو منتهي الصلاحية.'], 400);
            }
            $user->forceFill([
                'is_verified' => true, 'email_verified_at' => now(), 'otp_code' => null,
                'otp_expires_at' => null, 'otp_delivery_value' => null, 'otp_attempts' => 0, 'last_login_at' => now(),
                'registration_password_confirm' => false,
            ])->save();

            return $this->authenticated($request, $user, ['message' => 'تم تفعيل الحساب بنجاح.']);
        }, 3);
    }

    public function resendOtp(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $this->dispatchChallenge(Str::lower($data['email']), 'verification');

        return response()->json(['status' => 'success', 'message' => 'إذا كان الحساب بحاجة للتفعيل، فقد تم إرسال رمز.']);
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'email', 'max:255'], 'password' => ['required', 'string', 'max:1024']]);
        $email = Str::lower($data['email']);

        $candidate = (new Timebox)->call(function (Timebox $timebox) use ($data, $email): ?User {
            $candidate = User::forAuthEmail($email)->first();
            if ($candidate && Hash::check($data['password'], $candidate->password)) {
                $timebox->returnEarly();

                return $candidate;
            }

            return null;
        }, 200_000);
        if (! $candidate) {
            return response()->json(['status' => 'error', 'message' => 'بيانات الدخول غير صحيحة.'], 401);
        }

        return DB::transaction(function () use ($request, $candidate): JsonResponse {
            $user = User::whereKey($candidate->id)->lockForUpdate()->first();
            if (! $user || ! hash_equals($user->password, $candidate->password) || $user->email !== $candidate->email) {
                return response()->json(['status' => 'error', 'message' => 'بيانات الدخول غير صحيحة.'], 401);
            }
            if (! $user->is_active || ($user->role === 'employer' && $user->company()->whereNotNull('frozen_at')->exists())) {
                return response()->json(['status' => 'error', 'message' => 'This account is disabled or frozen.'], 403);
            }
            if (! $user->is_verified) {
                return response()->json(['status' => 'unverified', 'message' => 'الحساب غير مفعل، يرجى إدخال OTP.'], 403);
            }

            $this->requireAuthTransport($request);
            $user->forceFill(['last_login_at' => now()])->save();

            return $this->authenticated($request, $user);
        });
    }

    public function forgotPassword(ForgotPasswordRequest $request): JsonResponse
    {
        $this->dispatchChallenge(Str::lower($request->string('email')->toString()), 'reset');

        return response()->json([
            'status' => 'success',
            'message' => 'إذا كان البريد مسجلاً، فسيتم إرسال رمز لإعادة تعيين كلمة المرور.',
        ]);
    }

    public function verifyPasswordResetOtp(VerifyPasswordResetOtpRequest $request): JsonResponse
    {
        $data = $request->validated();
        $email = Str::lower($data['email']);
        $resetToken = DB::transaction(function () use ($email, $data): ?string {
            $user = User::forAuthEmail($email)->lockForUpdate()->first();
            if (! $user?->is_active) {
                return null;
            }
            $tokens = DB::table(config('auth.passwords.users.table'))->where('email', $user->email);
            $reset = $tokens->lockForUpdate()->first();
            if (! $reset || ! str_starts_with($reset->token, 'otp:')
                || $reset->attempts >= 10
                || $reset->created_at < now()->subMinutes(config('wasla.password_reset_otp_minutes'))->toDateTimeString()) {
                return null;
            }
            if (! Hash::check($data['otp'], substr($reset->token, 4))) {
                $tokens->increment('attempts');

                return null;
            }

            $token = Str::random(64);
            $tokens->update([
                'token' => 'reset:'.Hash::make($token), 'created_at' => now(),
                'attempts' => 0, 'otp_delivery_value' => null,
            ]);

            return $token;
        }, 3);
        if ($resetToken === null) {
            return response()->json(['status' => 'error', 'message' => 'The password reset code is invalid or expired.'], 422);
        }

        return response()->json([
            'status' => 'success', 'message' => 'The password reset code has been verified.',
            'reset_token' => $resetToken,
            'expires_in' => config('wasla.password_reset_session_minutes') * 60,
        ])->header('Cache-Control', 'no-store');
    }

    public function resetPassword(ResetPasswordRequest $request): JsonResponse
    {
        $data = $request->validated();
        $email = Str::lower($data['email']);
        $passwordReset = DB::transaction(function () use ($email, $data): bool {
            $user = User::forAuthEmail($email)->lockForUpdate()->first();
            if (! $user?->is_active) {
                return false;
            }
            $tokens = DB::table(config('auth.passwords.users.table'))->where('email', $user->email);
            $reset = $tokens->lockForUpdate()->first();
            if (! $reset || ! str_starts_with($reset->token, 'reset:')
                || $reset->created_at < now()->subMinutes(config('wasla.password_reset_session_minutes'))->toDateTimeString()
                || ! Hash::check($data['reset_token'], substr($reset->token, 6))) {
                return false;
            }

            $tokens->delete();
            $user->forceFill(['password' => $data['password'], 'remember_token' => Str::random(60)])->save();
            $user->revokeCredentials();

            return true;
        }, 3);
        if (! $passwordReset) {
            return response()->json(['status' => 'error', 'message' => 'The password reset code is invalid or expired.'], 422);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'تم تغيير كلمة المرور بنجاح. سجل الدخول مرة أخرى.',
        ]);
    }

    public function changePassword(ChangePasswordRequest $request): JsonResponse
    {
        return DB::transaction(function () use ($request): JsonResponse {
            $user = User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail();
            abort_unless($user->is_active, 403, 'This account is disabled.');

            if (! Hash::check($request->string('current_password')->toString(), $user->password)) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'كلمة المرور الحالية غير صحيحة.',
                ], 422);
            }

            $user->forceFill([
                'password' => $request->string('password')->toString(),
                'remember_token' => Str::random(60),
            ])->save();
            DB::table(config('auth.passwords.users.table'))->where('email', $user->email)->delete();
            $user->revokeCredentials();
            DB::afterCommit(fn () => $this->endBrowserSession($request));

            return response()->json([
                'status' => 'success',
                'message' => 'تم تغيير كلمة المرور. سجل الدخول مرة أخرى.',
            ]);
        }, 3);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => $this->safeUser($request->user())]);
    }

    public function logout(Request $request): JsonResponse
    {
        $token = $request->user()->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }
        $this->endBrowserSession($request);

        return response()->json(['status' => 'success', 'message' => 'تم تسجيل الخروج.']);
    }

    public function logoutAll(Request $request): JsonResponse
    {
        DB::transaction(function () use ($request): void {
            User::whereKey($request->user()->id)->lockForUpdate()->firstOrFail()->revokeCredentials();
        });
        $this->endBrowserSession($request);

        return response()->json([
            'status' => 'success',
            'message' => 'تم تسجيل الخروج من جميع الأجهزة.',
        ]);
    }

    private function requireAuthTransport(Request $request): void
    {
        if ($request->hasSession()) {
            abort_if(app()->isProduction() && ! in_array(config('session.driver'), ['database', 'redis', 'file', 'memcached', 'dynamodb'], true),
                503, 'Server-side session storage is required.');

            return;
        }

        abort_unless(config('wasla.allow_native_tokens') && ! EnsureBrowserSessionIsCurrent::isBrowserRequest($request),
            403, 'Use an approved browser origin and initialize the CSRF cookie.');
    }

    /** @param array<string, string> $extra */
    private function authenticated(Request $request, User $user, array $extra = []): JsonResponse
    {
        $data = ['status' => 'success', ...$extra, 'user' => $this->safeUser($user)];
        if ($request->hasSession()) {
            DB::afterCommit(function () use ($request, $user): void {
                Auth::guard('web')->login($user);
                $request->session()->regenerateToken();
                $request->session()->put([
                    'wasla.session_version' => $user->session_version,
                    'wasla.session_issued' => now()->timestamp,
                ]);
            });
        } else {
            $data['token'] = $user->createToken('wasla-native-v2', ['*'], now()->addHours(12))->plainTextToken;
        }

        return response()->json($data)->header('Cache-Control', 'no-store');
    }

    private function endBrowserSession(Request $request): void
    {
        if ($request->hasSession()) {
            Auth::guard('web')->logoutCurrentDevice();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }
    }

    /** @param array{name: string, role: string, password: string}|null $registration */
    private function dispatchChallenge(string $email, string $purpose, ?array $registration = null): void
    {
        $driver = config('queue.connections.'.config('queue.default').'.driver');
        try {
            if (app()->isProduction() && ! in_array($driver, ['database', 'redis', 'sqs', 'beanstalkd'], true)) {
                throw new \RuntimeException('An asynchronous queue is required.');
            }
            DeliverAuthChallenge::dispatch($email, $purpose, $registration);
        } catch (Throwable $exception) {
            Log::error('WASLA auth challenge enqueue failed', ['exception' => $exception::class]);
            if (app()->isProduction() || $driver !== 'sync') {
                throw new HttpResponseException(response()->json([
                    'status' => 'error',
                    'message' => 'Authentication email is temporarily unavailable.',
                ], 503, ['Retry-After' => '60', 'Cache-Control' => 'no-store']));
            }
        }
    }

    private function safeUser(User $user): array
    {
        $data = $user->only(['id', 'name', 'email', 'role', 'is_verified']);
        if ($user->role === 'admin') {
            $data['admin_role'] = $user->admin_role ?? 'super_admin';
            $data['permissions'] = $user->adminPermissions();
        }

        return $data;
    }
}
