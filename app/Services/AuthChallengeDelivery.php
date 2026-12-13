<?php

namespace App\Services;

use App\Mail\PasswordResetOtp;
use App\Mail\VerifyAccountOtp;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Throwable;

class AuthChallengeDelivery
{
    /** @param array{name: string, role: string, password: string}|null $registration */
    public function deliver(string $email, string $purpose, ?array $registration): void
    {
        $deliveryKey = 'wasla:auth-mail:'.$purpose.':'.hash('sha256', $email);
        $deliveryReserved = false;
        try {
            if ($registration !== null && ! $this->register($email, $registration)) {
                return;
            }
            if (! Cache::add($deliveryKey, true, 60)) {
                return;
            }
            $deliveryReserved = true;
            $challenge = DB::transaction(function () use ($email, $purpose): ?array {
                $user = User::forAuthEmail($email)->lockForUpdate()->first();
                if (! $user?->is_active) {
                    return null;
                }

                if ($purpose === 'reset') {
                    return $this->passwordReset($user);
                }
                if ($user->is_verified) {
                    return null;
                }
                if ($user->otp_delivery_value && $user->otp_expires_at?->isFuture() && $user->otp_attempts < 5) {
                    return [$user->email, new VerifyAccountOtp($user->otp_delivery_value)];
                }

                $otp = (string) random_int(100000, 999999);
                $user->forceFill([
                    'otp_code' => Hash::make($otp),
                    'otp_delivery_value' => $otp,
                    'otp_expires_at' => now()->addMinutes(config('wasla.otp_minutes')),
                    'otp_attempts' => 0,
                ])->save();

                return [$user->email, new VerifyAccountOtp($otp)];
            }, 3);

            if ($challenge !== null) {
                if (app()->isProduction() && in_array(config('mail.default'), ['log', 'array'], true)) {
                    throw new RuntimeException('An outbound mail transport is required.');
                }
                Mail::to($challenge[0])->send($challenge[1]);
            }
        } catch (Throwable) {
            if ($deliveryReserved) {
                Cache::forget($deliveryKey);
            }
            throw new RuntimeException('Auth challenge delivery failed.');
        }
    }

    /** @param array{name: string, role: string, password: string} $registration */
    private function register(string $email, array $registration): bool
    {
        $existing = User::forAuthEmail($email)->first();
        if ($existing) {
            return ! $existing->is_verified && hash_equals($existing->password, $registration['password']);
        }

        $user = new User(['name' => $registration['name'], 'email' => $email, 'password' => $registration['password']]);
        $user->forceFill(['role' => $registration['role'], 'is_verified' => false, 'registration_password_confirm' => true]);
        try {
            $user->save();

            return true;
        } catch (UniqueConstraintViolationException $exception) {
            $existing = User::forAuthEmail($email)->first();
            if (! $existing) {
                throw $exception;
            }

            return ! $existing->is_verified && hash_equals($existing->password, $registration['password']);
        }
    }

    /** @return array{string, PasswordResetOtp}|null */
    private function passwordReset(User $user): ?array
    {
        $tokens = DB::table(config('auth.passwords.users.table'));
        $existing = $tokens->where('email', $user->email)->lockForUpdate()->first();
        if ($existing && str_starts_with($existing->token, 'reset:')
            && $existing->created_at >= now()->subMinutes(config('wasla.password_reset_session_minutes'))->toDateTimeString()) {
            return null;
        }
        if ($existing?->otp_delivery_value && $existing->attempts < 10
            && $existing->created_at >= now()->subMinutes(config('wasla.password_reset_otp_minutes'))->toDateTimeString()) {
            return [$user->email, new PasswordResetOtp(Crypt::decryptString($existing->otp_delivery_value))];
        }

        $otp = (string) random_int(100000, 999999);
        DB::table(config('auth.passwords.users.table'))->updateOrInsert(['email' => $user->email], [
            'token' => 'otp:'.Hash::make($otp), 'created_at' => now(), 'attempts' => 0,
            'otp_delivery_value' => Crypt::encryptString($otp),
        ]);

        return [$user->email, new PasswordResetOtp($otp)];
    }
}
