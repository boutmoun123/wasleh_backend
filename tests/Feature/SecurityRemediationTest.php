<?php

namespace Tests\Feature;

use App\Mail\VerifyAccountOtp;
use App\Models\Company;
use App\Models\JobSeekerProfile;
use App\Models\User;
use App\Services\CvParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SecurityRemediationTest extends TestCase
{
    use RefreshDatabase;

    public function test_registration_responses_match_and_duplicate_requests_preserve_the_otp(): void
    {
        Mail::fake();
        $data = ['name' => 'Candidate', 'email' => 'new-user@example.com', 'password' => 'Password123!', 'role' => 'seeker'];
        $verified = User::factory()->create(['email' => 'Verified-User@example.com', 'is_verified' => true]);
        $fresh = $this->postJson('/api/auth/register', $data)->assertCreated();
        $created = User::where('email', $data['email'])->firstOrFail();
        $this->postJson('/api/auth/register', [...$data, 'password' => 'Different123!'])
            ->assertCreated()->assertExactJson($fresh->json());
        $this->postJson('/api/auth/register', [...$data, 'email' => strtolower($verified->email)])
            ->assertCreated()->assertExactJson($fresh->json());
        $otp = null;
        Mail::assertSent(VerifyAccountOtp::class, function (VerifyAccountOtp $mail) use (&$otp, $created): bool {
            $otp = $mail->otp;

            return $mail->hasTo($created->email);
        });
        Mail::assertSent(VerifyAccountOtp::class, 1);
        $this->assertSame($created->otp_code, $created->fresh()->otp_code);

        $this->postJson('/api/auth/verify-otp', ['email' => $created->email, 'otp' => $otp, 'password' => 'Different123!'])
            ->assertBadRequest();
        $this->assertSame(0, $created->fresh()->otp_attempts);
        $this->postJson('/api/auth/verify-otp', ['email' => $created->email, 'otp' => $otp, 'password' => $data['password']])
            ->assertOk()->assertJsonPath('user.id', $created->id);
    }

    public function test_registration_enqueues_encrypted_data_and_the_worker_delivers_verification(): void
    {
        config(['queue.default' => 'database', 'queue.connections.database.after_commit' => false]);
        Mail::fake();
        $data = ['name' => 'Queued Candidate', 'email' => 'queued@example.com', 'password' => 'Password123!', 'role' => 'seeker'];

        $this->postJson('/api/auth/register', $data)->assertCreated();
        $this->assertDatabaseMissing('users', ['email' => $data['email']]);
        $job = DB::table('jobs')->sole();
        $this->assertStringNotContainsString($data['email'], $job->payload);
        $this->assertStringNotContainsString($data['password'], $job->payload);
        $this->assertStringNotContainsString($data['name'], $job->payload);

        $this->artisan('queue:work', ['connection' => 'database', '--once' => true, '--no-interaction' => true])->assertSuccessful();
        $this->assertDatabaseHas('users', ['email' => $data['email'], 'is_verified' => false]);
        Mail::assertSent(VerifyAccountOtp::class, fn (VerifyAccountOtp $mail): bool => $mail->hasTo($data['email']));
    }

    public function test_registration_queue_failure_is_retryable_without_revealing_whether_an_account_exists(): void
    {
        config(['queue.default' => 'unavailable-queue']);
        $existing = User::factory()->create(['is_verified' => true]);
        $signup = ['name' => 'New User', 'email' => 'new@example.com', 'password' => 'Password1!', 'role' => 'seeker'];

        $missing = $this->postJson('/api/auth/register', $signup)->assertServiceUnavailable()->assertHeader('Retry-After', '60');
        $missing->assertExactJson(['status' => 'error', 'message' => 'Authentication email is temporarily unavailable.']);
        $this->postJson('/api/auth/register', [...$signup, 'email' => $existing->email])
            ->assertServiceUnavailable()->assertExactJson($missing->json())->assertHeader('Retry-After', '60');
        $this->assertDatabaseMissing('users', ['email' => $signup['email']]);
    }

    public function test_full_release_enables_every_phase_two_feature(): void
    {
        $enabled = [
            'extended_profile', 'cv_parsing', 'ats_analysis', 'pdf_cv', 'recommendations', 'candidate_discovery',
            'saved_jobs', 'seeker_dashboard', 'discovery', 'subscriptions', 'admin_employees', 'admin_dashboard',
            'exports', 'job_alerts',
        ];

        $this->assertSame(array_fill_keys($enabled, true), config('features'));
    }

    public function test_login_throttles_source_without_locking_the_account_across_ips(): void
    {
        $user = User::factory()->create(['is_verified' => true]);
        $credentials = ['email' => $user->email, 'password' => 'incorrect-password'];

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.1'])->postJson('/api/auth/login', $credentials)->assertUnauthorized();
        }
        $this->postJson('/api/auth/login', $credentials)->assertTooManyRequests()->assertHeader('Retry-After');
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.2'])->postJson('/api/auth/login', [
            'email' => $user->email, 'password' => 'password',
        ])->assertOk()->assertJsonPath('user.id', $user->id);
    }

    public function test_unknown_preference_keys_and_invalid_values_are_rejected(): void
    {
        $seeker = User::factory()->create(['role' => 'seeker', 'is_verified' => true]);
        $this->actingAs($seeker, 'sanctum');
        $url = '/api/seeker/profile/section/preferences';
        $this->putJson($url, ['preferences' => ['city' => 'Riyadh', 'alerts' => true]])->assertOk();
        $this->putJson($url, ['preferences' => ['city' => 'Jeddah', 'is_admin' => true]])->assertUnprocessable()
            ->assertJsonValidationErrors('preferences');
        $this->putJson($url, ['preferences' => ['city' => [], 'min_salary' => -1, 'job_type' => 'unknown']])
            ->assertUnprocessable()->assertJsonValidationErrors(['preferences.city', 'preferences.min_salary', 'preferences.job_type']);
        $this->assertSame(['city' => 'Riyadh', 'alerts' => true], $seeker->seekerProfile()->firstOrFail()->preferences);
    }

    public function test_company_website_requires_http_and_legacy_urls_are_filtered_on_read(): void
    {
        $employer = User::factory()->create(['role' => 'employer', 'is_verified' => true]);
        $company = Company::create(['user_id' => $employer->id, 'name' => 'Test Company',
            'verification_status' => 'verified', 'verified_at' => now(), 'website' => 'ftp://example.com']);
        $this->getJson('/api/companies/'.$company->id)->assertOk()->assertJsonPath('data.company.website', null);

        $this->actingAs($employer, 'sanctum')->putJson('/api/employer/company', ['name' => 'Test Company', 'website' => 'ftp://example.com'])
            ->assertUnprocessable()->assertJsonValidationErrors('website');
        $this->putJson('/api/employer/company', ['name' => 'Test Company', 'website' => 'https://example.com'])
            ->assertOk()->assertJsonPath('data.website', 'https://example.com');
        $this->assertSame('https://example.com', $company->fresh()->website);
    }

    public function test_profile_storage_quota_combines_file_types_and_replacement_frees_space(): void
    {
        $disk = Storage::fake('local');
        config(['wasla.seeker_upload_bytes' => 2048]);
        $seeker = User::factory()->create(['role' => 'seeker', 'is_verified' => true]);
        $this->actingAs($seeker, 'sanctum');
        $upload = fn (int $kb): UploadedFile => UploadedFile::fake()->create('cv.pdf', $kb, 'application/pdf');
        $this->postJson('/api/seeker/profile/upload-cv', ['cv_file' => $upload(2)])->assertCreated();
        $profile = $seeker->seekerProfile()->firstOrFail();
        $previous = $profile->cv_path;
        $certificate = ['title' => 'Training', 'issuer' => 'School', 'date' => '2024-01-01', 'certificateFile' => $upload(1)];
        $this->postJson('/api/seeker/profile/certificates', $certificate)->assertUnprocessable();
        $this->assertEmpty($profile->fresh()->certificates);
        $disk->assertExists($previous);

        $this->postJson('/api/seeker/profile/upload-cv', ['cv_file' => $upload(1)])->assertCreated();
        $disk->assertMissing($previous);
        $disk->assertExists($profile->fresh()->cv_path);
        $this->postJson('/api/seeker/profile/certificates', [
            ...$certificate, 'certificateFile' => $upload(1),
        ])->assertCreated();
    }

    public function test_company_document_limit_retention_and_cross_tenant_download(): void
    {
        $disk = Storage::fake('local');
        config(['wasla.company_upload_count' => 2, 'wasla.company_document_retention_days' => 1]);
        $employer = User::factory()->create(['role' => 'employer', 'is_verified' => true]);
        $otherEmployer = User::factory()->create(['role' => 'employer', 'is_verified' => true]);
        $company = Company::create(['user_id' => $employer->id, 'name' => 'Company A']);
        Company::create(['user_id' => $otherEmployer->id, 'name' => 'Company B']);
        $upload = fn (): array => ['document' => UploadedFile::fake()->create('document.pdf', 1, 'application/pdf')];
        $url = '/api/employer/company/documents';
        $this->actingAs($employer, 'sanctum')->postJson($url, $upload())->assertCreated();
        $first = $company->documents()->firstOrFail();
        $this->actingAs($otherEmployer, 'sanctum')->getJson($url.'/'.$first->id)->assertNotFound();
        $this->actingAs($employer, 'sanctum')->postJson($url, $upload())->assertCreated();
        $this->postJson($url, $upload())->assertUnprocessable();
        $this->assertDatabaseCount('company_documents', 2);
        $first->refresh();
        $this->assertSame('superseded', $first->review_status);
        $this->getJson('/api/employer/company')->assertOk()->assertJsonMissingPath('data.documents.0.path');

        $this->travel(2)->days();
        $this->artisan('wasla:purge-retired-uploads', ['--apply' => true])->assertSuccessful();
        $disk->assertExists($first->path);
        config(['wasla.purge_retired_uploads' => true]);
        $this->artisan('wasla:purge-retired-uploads')->assertSuccessful();
        $disk->assertExists($first->path);
        $this->artisan('wasla:purge-retired-uploads', ['--apply' => true])->assertSuccessful();
        $disk->assertMissing($first->path);
        $disk->assertExists($company->documents()->latest('id')->firstOrFail()->path);
        $this->assertNotNull($first->fresh()->file_retired_at);
        $this->getJson($url.'/'.$first->id)->assertNotFound();
        $this->postJson($url, $upload())->assertCreated();
    }

    public function test_upload_limits_apply_across_endpoints_by_account_and_across_accounts_by_ip(): void
    {
        $seeker = User::factory()->create(['role' => 'seeker', 'is_verified' => true]);
        $this->actingAs($seeker, 'sanctum')->withServerVariables(['REMOTE_ADDR' => '192.0.2.3']);
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->postJson('/api/seeker/profile/parse-cv')->assertUnprocessable();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.4'])
            ->post('/api/seeker/profile/certificates/entry', ['_method' => 'PUT', 'certificateFile' => UploadedFile::fake()->create('new.pdf', 1, 'application/pdf')])
            ->assertTooManyRequests();

        for ($account = 0; $account < 3; $account++) {
            $user = User::factory()->create(['role' => 'employer', 'is_verified' => true]);
            $this->actingAs($user, 'sanctum')->withServerVariables(['REMOTE_ADDR' => '192.0.2.5']);
            for ($attempt = 0; $attempt < 10; $attempt++) {
                $this->postJson('/api/employer/company/documents')->assertUnprocessable();
            }
        }

        $this->actingAs(User::factory()->create(['role' => 'seeker', 'is_verified' => true]), 'sanctum')
            ->postJson('/api/seeker/profile/avatar')->assertTooManyRequests()->assertHeader('Retry-After');
    }

    public function test_a_profile_write_failure_rolls_back_replacement_and_removes_the_staged_file(): void
    {
        $disk = Storage::fake('local');
        $seeker = User::factory()->create(['role' => 'seeker', 'is_verified' => true]);
        $old = 'wasla/cv/'.$seeker->id.'/old.pdf';
        $disk->put($old, 'original');
        $profile = JobSeekerProfile::create(['user_id' => $seeker->id, 'cv_disk' => 'local', 'cv_path' => $old]);
        JobSeekerProfile::updating(fn () => throw new \RuntimeException('Simulated database write failure.'));

        $this->actingAs($seeker, 'sanctum')->postJson('/api/seeker/profile/upload-cv', [
            'cv_file' => UploadedFile::fake()->create('new.pdf', 1, 'application/pdf'),
        ])->assertInternalServerError();
        $this->assertSame([$old], $disk->allFiles());
        $this->assertSame($old, $profile->fresh()->cv_path);
        $this->assertSame(0, DB::table('private_upload_retirements')->count());
    }

    public function test_cv_parser_internal_failures_return_a_generic_error(): void
    {
        $seeker = User::factory()->create(['role' => 'seeker', 'is_verified' => true]);
        $this->mock(CvParser::class)->shouldReceive('parse')->once()
            ->andThrow(new \RuntimeException('Internal storage fixture'));

        $this->actingAs($seeker, 'sanctum')->postJson('/api/seeker/profile/parse-cv', [
            'cv_file' => UploadedFile::fake()->create('new.pdf', 1, 'application/pdf'),
        ])->assertUnprocessable()
            ->assertExactJson(['status' => 'error', 'message' => 'Unable to parse the uploaded CV.']);
    }
}
