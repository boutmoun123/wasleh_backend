<?php

namespace Tests\Feature;

use App\Mail\PasswordResetOtp;
use App\Mail\VerifyAccountOtp;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuthApiTest extends TestCase
{
    use RefreshDatabase;

    private function verifiedUser(array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        $user->forceFill([
            'is_verified' => true,
            'role' => $attributes['role'] ?? 'seeker',
        ])->save();

        return $user;
    }

    public function test_login_rejects_invalid_credentials_and_unverified_accounts(): void
    {
        $verified = $this->verifiedUser(['email' => 'verified@example.com']);
        $unverified = User::factory()->create([
            'email' => 'unverified@example.com',
            'password' => 'Password123',
        ]);
        $unverified->forceFill(['is_verified' => false])->save();

        $this->postJson('/api/auth/login', [
            'email' => $verified->email,
            'password' => 'wrong-password',
        ])->assertUnauthorized();

        $this->postJson('/api/auth/login', [
            'email' => $unverified->email,
            'password' => 'Password123',
        ])->assertForbidden()->assertJsonPath('status', 'unverified');
    }

    public function test_verified_user_can_login_and_access_protected_endpoint(): void
    {
        $user = $this->verifiedUser([
            'email' => 'login@example.com',
            'password' => 'Password123',
        ]);

        $response = $this->postJson('/api/auth/login', [
            'email' => $user->email,
            'password' => 'Password123',
        ])->assertOk()->assertJsonStructure(['token', 'user' => ['id', 'email', 'role']]);

        $this->withToken($response->json('token'))
            ->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('data.id', $user->id);
    }

    public function test_guest_cannot_access_protected_endpoints(): void
    {
        $this->getJson('/api/user')->assertUnauthorized();
        $this->getJson('/api/seeker/profile')->assertUnauthorized();
        $this->getJson('/api/employer/jobs')->assertUnauthorized();
        $this->getJson('/api/admin/companies')->assertUnauthorized();
    }

    public function test_forgot_password_response_does_not_reveal_account_existence(): void
    {
        Mail::fake();
        $user = $this->verifiedUser(['email' => 'reset@example.com']);

        $existingResponse = $this->postJson('/api/auth/forgot-password', ['email' => $user->email]);
        $missingResponse = $this->postJson('/api/auth/forgot-password', ['email' => 'missing@example.com']);

        $existingResponse->assertOk()->assertJsonPath('status', 'success');
        $missingResponse->assertOk()->assertExactJson($existingResponse->json());
        Mail::assertSent(PasswordResetOtp::class, fn (PasswordResetOtp $mail): bool => $mail->hasTo($user->email));
    }

    public function test_verified_reset_otp_issues_one_time_token_that_changes_password_and_revokes_tokens(): void
    {
        $user = $this->verifiedUser([
            'email' => 'token-reset@example.com',
            'password' => 'OldPassword123',
        ]);
        $user->createToken('existing-device');
        DB::table(config('auth.passwords.users.table'))->insert([
            'email' => $user->email,
            'token' => 'otp:'.Hash::make('123456'),
            'created_at' => now(),
        ]);

        $verification = $this->postJson('/api/auth/verify-reset-otp', [
            'email' => $user->email,
            'otp' => '123456',
        ])->assertOk()->assertJsonStructure(['reset_token', 'expires_in']);

        $this->postJson('/api/auth/verify-reset-otp', [
            'email' => $user->email,
            'otp' => '123456',
        ])->assertUnprocessable();

        $this->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'reset_token' => $verification->json('reset_token'),
            'password' => 'NewPassword123',
            'password_confirmation' => 'NewPassword123',
        ])->assertOk();

        $this->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'reset_token' => $verification->json('reset_token'),
            'password' => 'AnotherPassword123',
            'password_confirmation' => 'AnotherPassword123',
        ])->assertUnprocessable();

        $this->assertTrue(Hash::check('NewPassword123', $user->fresh()->password));
        $this->assertSame(0, $user->tokens()->count());
        $this->assertDatabaseMissing(config('auth.passwords.users.table'), ['email' => $user->email]);
    }

    public function test_invalid_or_expired_reset_otp_does_not_issue_reset_token(): void
    {
        $user = $this->verifiedUser([
            'email' => 'invalid-reset@example.com',
            'password' => 'OldPassword123',
        ]);
        DB::table(config('auth.passwords.users.table'))->insert([
            'email' => $user->email,
            'token' => 'otp:'.Hash::make('123456'),
            'created_at' => now()->subMinutes(16),
        ]);

        $this->postJson('/api/auth/verify-reset-otp', [
            'email' => $user->email,
            'otp' => '654321',
        ])->assertUnprocessable();

        $this->postJson('/api/auth/verify-reset-otp', [
            'email' => $user->email,
            'otp' => '123456',
        ])->assertUnprocessable();

        $this->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'reset_token' => str_repeat('a', 64),
            'password' => 'NewPassword123',
            'password_confirmation' => 'NewPassword123',
        ])->assertUnprocessable();

        $this->assertTrue(Hash::check('OldPassword123', $user->fresh()->password));
    }

    public function test_change_password_requires_current_password_and_revokes_all_tokens(): void
    {
        $user = $this->verifiedUser(['password' => 'OldPassword123']);
        $token = $user->createToken('current-device')->plainTextToken;
        $user->createToken('other-device');

        $this->withToken($token)->putJson('/api/auth/password', [
            'current_password' => 'wrong-password',
            'password' => 'NewPassword123',
            'password_confirmation' => 'NewPassword123',
        ])->assertUnprocessable();
        $this->assertSame(2, $user->tokens()->count());

        $this->withToken($token)->putJson('/api/auth/password', [
            'current_password' => 'OldPassword123',
            'password' => 'NewPassword123',
            'password_confirmation' => 'NewPassword123',
        ])->assertOk();

        $this->assertTrue(Hash::check('NewPassword123', $user->fresh()->password));
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_logout_revokes_only_current_token_and_logout_all_revokes_every_token(): void
    {
        $user = $this->verifiedUser();
        $firstToken = $user->createToken('first-device')->plainTextToken;
        $secondToken = $user->createToken('second-device')->plainTextToken;

        $this->withToken($firstToken)->postJson('/api/auth/logout')->assertOk();
        $this->assertSame(1, $user->tokens()->count());

        $this->withToken($secondToken)->postJson('/api/auth/logout-all')->assertOk();
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_resend_otp_reuses_the_unexpired_code_after_the_delivery_cooldown(): void
    {
        Mail::fake();
        $this->freezeSecond();
        $email = 'resend@example.com';
        $this->postJson('/api/auth/register', [
            'name' => 'Candidate',
            'email' => $email,
            'password' => 'Password123',
            'role' => 'seeker',
        ])->assertCreated();
        $user = User::where('email', $email)->firstOrFail();
        $originalCode = Mail::sent(VerifyAccountOtp::class)->sole()->otp;

        $this->postJson('/api/auth/resend-otp', ['email' => strtoupper($email)])->assertOk();
        Mail::assertSent(VerifyAccountOtp::class, 1);

        $this->travel(61)->seconds();
        $this->postJson('/api/auth/resend-otp', ['email' => strtoupper($email)])
            ->assertOk()->assertJsonPath('status', 'success');

        Mail::assertSent(VerifyAccountOtp::class, 2);
        $resent = Mail::sent(VerifyAccountOtp::class)->last();
        $this->assertTrue($resent->hasTo($email));
        $this->assertSame($originalCode, $resent->otp);
        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'otp_code' => $user->otp_code,
            'otp_expires_at' => $user->otp_expires_at,
            'is_verified' => false,
        ]);
    }

    /** @return array<string, array{int, int}> */
    public static function unusableActivationCodes(): array
    {
        return [
            'expired' => [-1, 0],
            'attempt limit reached' => [10, 5],
        ];
    }

    #[DataProvider('unusableActivationCodes')]
    public function test_unusable_activation_code_returns_400_without_activating_the_account(int $minutesUntilExpiration, int $attempts): void
    {
        $this->freezeSecond();
        $user = User::factory()->unverified()->create([
            'is_verified' => false,
            'otp_code' => Hash::make('123456'),
            'otp_expires_at' => now()->addMinutes($minutesUntilExpiration),
            'otp_attempts' => $attempts,
        ]);

        $this->postJson('/api/auth/verify-otp', ['email' => $user->email, 'otp' => '123456'])
            ->assertBadRequest()->assertJsonMissingPath('token');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'is_verified' => false,
            'email_verified_at' => null,
            'otp_code' => $user->otp_code,
            'otp_attempts' => $attempts,
        ]);
        $this->assertDatabaseCount('personal_access_tokens', 0);
    }

    #[DataProvider('unusableActivationCodes')]
    public function test_resend_otp_replaces_an_unusable_code_and_resets_the_attempt_counter(int $minutesUntilExpiration, int $attempts): void
    {
        Mail::fake();
        $this->freezeSecond();
        $user = User::factory()->unverified()->create([
            'is_verified' => false,
            'otp_code' => Hash::make('000000'),
            'otp_delivery_value' => '000000',
            'otp_expires_at' => now()->addMinutes($minutesUntilExpiration),
            'otp_attempts' => $attempts,
        ]);

        $this->postJson('/api/auth/resend-otp', ['email' => $user->email])
            ->assertOk()->assertJsonPath('status', 'success');

        $mail = Mail::sent(VerifyAccountOtp::class)->sole();
        $this->assertTrue($mail->hasTo($user->email));
        $this->assertNotSame('000000', $mail->otp);
        $updated = $user->fresh();
        $this->assertTrue(Hash::check($mail->otp, $updated->otp_code));
        $this->assertSame(0, $updated->otp_attempts);
        $this->assertTrue($updated->otp_expires_at->isFuture());
        $this->assertFalse($updated->is_verified);
    }

    public function test_resend_otp_returns_the_same_response_for_verified_disabled_and_missing_accounts(): void
    {
        Mail::fake();
        $verified = $this->verifiedUser();
        $disabled = User::factory()->unverified()->create(['is_verified' => false, 'is_active' => false]);
        $missingEmail = 'missing@example.com';

        $response = $this->postJson('/api/auth/resend-otp', ['email' => $verified->email])
            ->assertOk()->assertJsonPath('status', 'success');
        $this->postJson('/api/auth/resend-otp', ['email' => $disabled->email])
            ->assertOk()->assertExactJson($response->json());
        $this->postJson('/api/auth/resend-otp', ['email' => $missingEmail])
            ->assertOk()->assertExactJson($response->json());

        Mail::assertNothingSent();
        $this->assertNull($verified->fresh()->otp_code);
        $this->assertNull($disabled->fresh()->otp_code);
        $this->assertDatabaseMissing('users', ['email' => $missingEmail]);
    }

    public function test_wrong_reset_otp_counts_toward_the_limit_and_the_locked_code_returns_422(): void
    {
        $this->freezeSecond();
        $user = $this->verifiedUser();
        $table = config('auth.passwords.users.table');
        $storedCode = 'otp:'.Hash::make('123456');
        DB::table($table)->insert([
            'email' => $user->email,
            'token' => $storedCode,
            'attempts' => 9,
            'created_at' => now(),
        ]);

        $this->postJson('/api/auth/verify-reset-otp', ['email' => $user->email, 'otp' => '654321'])
            ->assertUnprocessable()->assertJsonMissingPath('reset_token');
        $this->assertDatabaseHas($table, ['email' => $user->email, 'attempts' => 10]);

        $this->postJson('/api/auth/verify-reset-otp', ['email' => $user->email, 'otp' => '123456'])
            ->assertUnprocessable()->assertJsonMissingPath('reset_token');
        $this->assertDatabaseHas($table, ['email' => $user->email, 'token' => $storedCode, 'attempts' => 10]);
    }

    public function test_expired_password_reset_token_returns_422_without_changing_the_password(): void
    {
        $this->freezeSecond();
        config(['wasla.password_reset_session_minutes' => 10]);
        $user = $this->verifiedUser(['password' => 'OriginalPassword123']);
        $table = config('auth.passwords.users.table');
        DB::table($table)->insert([
            'email' => $user->email,
            'token' => 'otp:'.Hash::make('123456'),
            'created_at' => now(),
        ]);
        $verification = $this->postJson('/api/auth/verify-reset-otp', ['email' => $user->email, 'otp' => '123456'])
            ->assertOk()->assertJsonPath('expires_in', 600);
        $device = $user->createToken('existing-device');

        $this->travel(11)->minutes();
        $this->postJson('/api/auth/reset-password', [
            'email' => $user->email,
            'reset_token' => $verification->json('reset_token'),
            'password' => 'ReplacementPassword123',
            'password_confirmation' => 'ReplacementPassword123',
        ])->assertUnprocessable();

        $this->assertSame($user->password, $user->fresh()->password);
        $this->assertModelExists($device->accessToken);
    }

    /** @return array<string, array{string, list<string>}> */
    public static function requiredPublicAuthFields(): array
    {
        return [
            'register' => ['/api/auth/register', ['name', 'email', 'password', 'role']],
            'login' => ['/api/auth/login', ['email', 'password']],
            'verify activation code' => ['/api/auth/verify-otp', ['email', 'otp']],
            'resend activation code' => ['/api/auth/resend-otp', ['email']],
            'forgot password' => ['/api/auth/forgot-password', ['email']],
            'verify reset code' => ['/api/auth/verify-reset-otp', ['email', 'otp']],
            'reset password' => ['/api/auth/reset-password', ['email', 'reset_token', 'password']],
        ];
    }

    /** @param list<string> $fields */
    #[DataProvider('requiredPublicAuthFields')]
    public function test_public_auth_requests_return_422_without_required_fields(string $path, array $fields): void
    {
        $this->postJson($path)->assertUnprocessable()->assertJsonValidationErrors($fields);
    }

    public function test_protected_auth_actions_return_401_to_guests(): void
    {
        $this->postJson('/api/auth/logout')->assertUnauthorized();
        $this->postJson('/api/auth/logout-all')->assertUnauthorized();
        $this->putJson('/api/auth/password')->assertUnauthorized();
    }

    public function test_change_password_returns_422_without_a_matching_confirmation(): void
    {
        $user = $this->verifiedUser(['password' => 'OriginalPassword123']);
        $device = $user->createToken('existing-device');

        $this->withToken($device->plainTextToken)->putJson('/api/auth/password', [
            'current_password' => 'OriginalPassword123',
            'password' => 'ReplacementPassword123',
            'password_confirmation' => 'DifferentPassword123',
        ])->assertUnprocessable()->assertJsonValidationErrors('password');

        $this->assertSame($user->password, $user->fresh()->password);
        $this->assertModelExists($device->accessToken);
    }

    public function test_current_user_response_contains_only_identity_fields_and_disables_caching(): void
    {
        $user = $this->verifiedUser();
        $token = $user->createToken('current-device')->plainTextToken;

        $response = $this->withToken($token)->getJson('/api/user')
            ->assertOk()->assertExactJson([
                'status' => 'success',
                'data' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'role' => 'seeker',
                    'is_verified' => true,
                ],
            ]);

        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }
}
