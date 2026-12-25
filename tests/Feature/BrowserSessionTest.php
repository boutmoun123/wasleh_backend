<?php

namespace Tests\Feature;

use App\Mail\PasswordResetOtp;
use App\Mail\VerifyAccountOtp;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use Tests\TestCase;

class BrowserSessionTest extends TestCase
{
    use RefreshDatabase;

    private const API = 'https://api.wasla.test';

    private const ORIGIN = 'https://app.wasla.test';

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'wasla.allow_native_tokens' => false,
            'sanctum.stateful' => ['app.wasla.test', 'api.wasla.test'],
            'cors.allowed_origins' => [self::ORIGIN],
            'session.driver' => 'database',
            'session.secure' => true,
        ]);
        $this->app->bind(PreventRequestForgery::class, fn ($app) => new class($app, $app['encrypter']) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
    }

    public function test_browser_login_requires_csrf_issues_secure_cookies_and_never_issues_a_bearer_token(): void
    {
        $user = User::factory()->create(['is_verified' => true]);
        $credentials = ['email' => $user->email, 'password' => 'password'];
        $anonymous = $this->cookies($this->browser('GET', '/sanctum/csrf-cookie')->assertNoContent());
        $this->browser('POST', '/api/auth/login', $anonymous, $credentials, csrf: false)->assertStatus(419);

        $login = $this->browser('POST', '/api/auth/login', $anonymous, $credentials);
        $login->assertOk()->assertJsonMissingPath('token')->assertHeader('Access-Control-Allow-Origin', self::ORIGIN)
            ->assertHeader('Access-Control-Allow-Credentials', 'true');
        $session = $login->getCookie(config('session.cookie'), false);
        $this->assertNotNull($session);
        $this->assertTrue($session->isSecure());
        $this->assertTrue($session->isHttpOnly());
        $this->assertSame('lax', $session->getSameSite());
        $this->assertNotSame($anonymous[config('session.cookie')], $session->getValue());
        $this->assertDatabaseCount('personal_access_tokens', 0);

        $cookies = $this->cookies($login);
        $this->browser('GET', '/api/user', $cookies)->assertOk()->assertJsonPath('data.id', $user->id);
        $this->browser('GET', '/api/user', $cookies, origin: 'https://other.example')->assertUnauthorized()
            ->assertHeader('Access-Control-Allow-Origin', self::ORIGIN);
        $this->browser('POST', '/api/auth/logout', $cookies, csrf: false)->assertStatus(419);
        $this->browser('POST', '/api/auth/logout', $cookies)->assertOk();
        $this->browser('GET', '/api/user', $cookies)->assertUnauthorized();
        $this->browser('GET', '/api/user', $anonymous)->assertUnauthorized();
    }

    public function test_preflight_allows_only_configured_origins_and_exposes_backoff_headers(): void
    {
        config(['cors.allowed_origins' => [self::ORIGIN, 'https://other.wasla.test']]);
        $headers = ['HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST', 'HTTP_ACCESS_CONTROL_REQUEST_HEADERS' => 'content-type,x-xsrf-token'];
        $this->browser('OPTIONS', '/api/auth/login', headers: $headers)
            ->assertNoContent()->assertHeader('Access-Control-Allow-Origin', self::ORIGIN)
            ->assertHeader('Access-Control-Allow-Credentials', 'true');
        $this->browser('OPTIONS', '/api/auth/login', origin: 'https://foreign.example', headers: $headers)
            ->assertHeaderMissing('Access-Control-Allow-Origin');
        $this->browser('GET', '/api/health')->assertHeader('Access-Control-Expose-Headers', 'Retry-After, Content-Disposition');
    }

    public function test_browser_otp_verification_requires_the_signup_password_and_authenticates_with_a_cookie(): void
    {
        Mail::fake();
        $anonymous = $this->cookies($this->browser('GET', '/sanctum/csrf-cookie')->assertNoContent());
        $signup = ['name' => 'Browser Seeker', 'email' => 'signup@example.com', 'password' => 'Password1!', 'role' => 'seeker'];
        $this->browser('POST', '/api/auth/register', $anonymous, $signup)->assertCreated();
        $code = null;
        Mail::assertSent(VerifyAccountOtp::class, function (VerifyAccountOtp $mail) use ($signup, &$code): bool {
            $code = $mail->otp;

            return $mail->hasTo($signup['email']);
        });

        $data = ['email' => $signup['email'], 'otp' => $code];
        $this->browser('POST', '/api/auth/verify-otp', $anonymous, $data)->assertBadRequest();
        $verified = $this->browser('POST', '/api/auth/verify-otp', $anonymous, $data + ['password' => $signup['password']])
            ->assertOk()->assertJsonMissingPath('token')->assertJsonPath('user.is_verified', true);
        $this->browser('GET', '/api/user', $this->cookies($verified))->assertOk()->assertJsonPath('data.email', $signup['email']);
        $this->browser('GET', '/api/user', $anonymous)->assertUnauthorized();
    }

    public function test_logout_all_and_password_changes_revoke_other_browser_sessions(): void
    {
        $user = User::factory()->create(['is_verified' => true]);
        $one = $this->login($user);
        $two = $this->login($user);
        $this->browser('GET', '/api/user', $two)->assertOk();
        $this->browser('POST', '/api/auth/logout-all', $one)->assertOk();
        $this->browser('GET', '/api/user', $two)->assertUnauthorized();

        $one = $this->login($user);
        $two = $this->login($user);
        $change = [
            'current_password' => 'password',
            'password' => 'Replacement123!',
            'password_confirmation' => 'Replacement123!',
        ];
        $this->browser('PUT', '/api/auth/password', $one, $change, csrf: false)->assertStatus(419);
        $this->browser('GET', '/api/user', $one)->assertOk();

        $changed = $this->browser('PUT', '/api/auth/password', $one, $change)
            ->assertOk()->assertJsonPath('status', 'success');
        $this->browser('GET', '/api/user', $one)->assertUnauthorized();
        $this->browser('GET', '/api/user', $two)->assertUnauthorized();

        $anonymous = $this->cookies($changed);
        $this->browser('POST', '/api/auth/login', $anonymous, ['email' => $user->email, 'password' => 'password'])
            ->assertUnauthorized();
        $login = $this->browser('POST', '/api/auth/login', $anonymous, ['email' => $user->email, 'password' => $change['password']])
            ->assertOk();
        $this->browser('GET', '/api/user', $this->cookies($login))->assertOk()->assertJsonPath('data.id', $user->id);
    }

    public function test_password_recovery_from_the_emailed_code_revokes_existing_browser_sessions(): void
    {
        Mail::fake();
        $user = User::factory()->create(['is_verified' => true]);
        $existing = $this->login($user);
        $anonymous = $this->cookies($this->browser('GET', '/sanctum/csrf-cookie')->assertNoContent());
        $email = ['email' => $user->email];

        $this->browser('POST', '/api/auth/forgot-password', $anonymous, $email)->assertOk();
        $mail = Mail::sent(PasswordResetOtp::class)->sole();
        $this->assertTrue($mail->hasTo($user->email));

        $verification = $this->browser('POST', '/api/auth/verify-reset-otp', $anonymous, $email + ['otp' => $mail->otp])
            ->assertOk()->assertJsonPath('status', 'success');
        $this->assertTrue($verification->headers->hasCacheControlDirective('no-store'));

        $this->browser('POST', '/api/auth/reset-password', $anonymous, $email + [
            'reset_token' => $verification->json('reset_token'),
            'password' => 'Replacement123!',
            'password_confirmation' => 'Replacement123!',
        ])->assertOk()->assertJsonPath('status', 'success');

        $this->browser('GET', '/api/user', $existing)->assertUnauthorized();
        $this->browser('POST', '/api/auth/login', $anonymous, $email + ['password' => 'password'])->assertUnauthorized();
        $login = $this->browser('POST', '/api/auth/login', $anonymous, $email + ['password' => 'Replacement123!'])
            ->assertOk()->assertJsonMissingPath('token');
        $this->browser('GET', '/api/user', $this->cookies($login))->assertOk()->assertJsonPath('data.id', $user->id);
    }

    public function test_browser_sessions_expire_after_idle_and_absolute_limits(): void
    {
        config(['session.lifetime' => 60, 'wasla.session_max_minutes' => 90]);
        $user = User::factory()->create(['is_verified' => true]);
        $idle = $this->login($user);
        $active = $this->login($user);
        $this->travel(50)->minutes();
        $this->browser('GET', '/api/user', $active)->assertOk();
        $this->travel(11)->minutes();
        $this->browser('GET', '/api/user', $idle)->assertUnauthorized();
        $this->browser('GET', '/api/user', $active)->assertOk();
        $this->travel(30)->minutes();
        $this->browser('GET', '/api/user', $active)->assertUnauthorized();
    }

    public function test_legacy_and_browser_bearer_tokens_are_declined(): void
    {
        $user = User::factory()->create(['is_verified' => true]);
        $legacy = $user->createToken('wasla-api')->plainTextToken;
        $native = $user->createToken('wasla-native-v2')->plainTextToken;

        $this->withToken($native)->getJson('/api/user')->assertUnauthorized();
        config(['wasla.allow_native_tokens' => true]);
        $this->withToken($legacy)->getJson('/api/user')->assertUnauthorized();
        $this->withToken($native)->withHeaders(['Origin' => self::ORIGIN])->getJson('/api/user')->assertUnauthorized();
    }

    public function test_native_tokens_without_a_row_expiry_still_expire_after_twelve_hours(): void
    {
        config(['wasla.allow_native_tokens' => true]);
        $user = User::factory()->create(['is_verified' => true]);
        $token = $user->createToken('approved-native-client')->plainTextToken;
        $this->travel(12)->hours();

        $this->withToken($token)->getJson('/api/user')->assertUnauthorized();
        $this->withToken($user->createToken('approved-native-client')->plainTextToken)->getJson('/api/user')->assertOk();
    }

    /** @param array<string,mixed> $payload */
    #[DataProviderExternal(FrontendProfileTest::class, 'sections')]
    public function test_browser_profile_crud_requires_csrf_for_every_write_and_preserves_data_on_rejection(string $section, array $payload): void
    {
        $cookies = $this->login(User::factory()->create(['role' => 'seeker', 'is_verified' => true]));
        $url = '/api/seeker/profile/'.$section;
        $this->browser('POST', $url, $cookies, $payload, csrf: false)->assertStatus(419);
        $this->browser('GET', $url, $cookies)->assertOk()->assertJsonCount(0, 'data');

        $created = $this->browser('POST', $url, $cookies, $payload)->assertCreated()->json('data');
        $item = $url.'/'.$created['id'];
        $this->browser('GET', $item, $cookies)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['status' => 'success', 'data' => $created]);

        $field = array_key_first($payload);
        $payload[$field] = 'تعديل Updated';
        $this->browser('PUT', $item, $cookies, $payload, csrf: false)->assertStatus(419);
        $this->browser('PUT', $item, $cookies, [$field => null] + $payload)->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->browser('GET', $item, $cookies)->assertExactJson(['status' => 'success', 'data' => $created]);

        $this->browser('PUT', $item, $cookies, $payload)->assertOk()->assertJsonPath('data.id', $created['id']);
        $this->browser('DELETE', $item, $cookies, csrf: false)->assertStatus(419);
        $this->browser('GET', $url, $cookies)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath("data.0.$field", 'تعديل Updated');
        $this->browser('DELETE', $item, $cookies)->assertOk();
        $this->browser('GET', $item, $cookies)->assertNotFound();
        $this->browser('GET', $url, $cookies)->assertOk()->assertJsonCount(0, 'data');
    }

    /** @return array<string,array{string,array<string,mixed>}> */
    public static function profileSingletons(): array
    {
        return [
            'basic-info' => ['basic-info', ['cvName' => 'Resume', 'titleAr' => 'مهندس', 'titleEn' => 'Engineer', 'jobType' => 'remote']],
            'summary' => ['summary', ['summaryAr' => 'تطوير', 'summaryEn' => 'Development']],
            'preferences' => ['preferences', ['preferences' => ['city' => 'Riyadh', 'alerts' => true, 'job_type' => 'hybrid']]],
            'privacy' => ['privacy', ['is_public' => true, 'show_contact' => true]],
        ];
    }

    /** @param array<string,mixed> $payload */
    #[DataProvider('profileSingletons')]
    public function test_browser_profile_singletons_reject_missing_csrf_invalid_data_and_other_roles(string $section, array $payload): void
    {
        $url = '/api/seeker/profile/'.$section;
        $this->browser('GET', $url)->assertUnauthorized();
        $seeker = $this->login(User::factory()->create(['role' => 'seeker', 'is_verified' => true]));
        $initial = $this->browser('GET', $url, $seeker)->assertOk()->json();
        $this->browser('PUT', $url, $seeker, $payload, csrf: false)->assertStatus(419);
        $this->browser('PUT', $url, $seeker)->assertUnprocessable();
        $this->browser('GET', $url, $seeker)->assertExactJson($initial);

        $this->browser('PUT', $url, $seeker, $payload)->assertOk()->assertJsonPath('status', 'success');
        $this->browser('GET', $url, $seeker)->assertOk()->assertJson(['data' => $payload]);
        $other = $this->login(User::factory()->create(['role' => 'seeker', 'is_verified' => true]));
        $this->browser('GET', $url, $other)->assertOk()->assertExactJson($initial);
        $employer = $this->login(User::factory()->create(['role' => 'employer', 'is_verified' => true]));
        $this->browser('GET', $url, $employer)->assertForbidden();
        $this->browser('PUT', $url, $employer, $payload)->assertForbidden();
    }

    /** @return array<string, string> */
    private function login(User $user): array
    {
        $cookies = $this->cookies($this->browser('GET', '/sanctum/csrf-cookie')->assertNoContent());

        return $this->cookies($this->browser('POST', '/api/auth/login', $cookies, [
            'email' => $user->email, 'password' => 'password',
        ])->assertOk());
    }

    /** @param array<string, string> $cookies
     * @param  array<string, mixed>  $body
     * @param  array<string, string>  $headers
     */
    private function browser(string $method, string $path, array $cookies = [], array $body = [], bool $csrf = true, string $origin = self::ORIGIN, array $headers = []): TestResponse
    {
        Auth::forgetGuards();
        Auth::shouldUse('web');
        $this->app['session']->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $headers += ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'HTTP_ORIGIN' => $origin, 'HTTPS' => 'on'];
        if ($csrf && isset($cookies['XSRF-TOKEN'])) {
            $headers['HTTP_X_XSRF_TOKEN'] = $cookies['XSRF-TOKEN'];
        }

        return $this->call($method, self::API.$path, [], $cookies, [], $headers, json_encode($body, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, string> */
    private function cookies(TestResponse $response): array
    {
        $cookies = [];
        foreach ($response->headers->getCookies() as $cookie) {
            $cookies[$cookie->getName()] = $cookie->getValue();
        }

        return $cookies;
    }
}
