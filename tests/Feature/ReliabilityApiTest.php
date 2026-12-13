<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\CompanyDocument;
use App\Models\JobPost;
use App\Models\JobSeekerProfile;
use App\Models\User;
use App\Notifications\WaslaAlert;
use App\Providers\AppServiceProvider;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

class ReliabilityApiTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'seeker'): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role, 'is_verified' => true])->save();

        return $user;
    }

    private function company(User $owner): Company
    {
        return Company::create(['user_id' => $owner->id, 'name' => 'Example company', 'website' => 'https://example.com',
            'verification_status' => 'verified', 'verified_at' => now()]);
    }

    private function job(Company $company): JobPost
    {
        return JobPost::create(['company_id' => $company->id, 'title' => 'Developer', 'description' => 'Build products',
            'skills_required' => ['PHP'], 'status' => 'active', 'published_at' => now()]);
    }

    private function document(Company $company): CompanyDocument
    {
        return $company->documents()->create(['original_name' => 'evidence.pdf', 'disk' => 'local', 'path' => 'private/evidence.pdf',
            'mime' => 'application/pdf', 'size' => 1000, 'review_status' => 'pending']);
    }

    public function test_failed_cv_storage_preserves_the_previous_cv_and_returns_service_unavailable(): void
    {
        $disk = Storage::fake('local');
        $disk->put('old.pdf', 'original CV');
        $user = $this->user();
        JobSeekerProfile::create(['user_id' => $user->id, 'cv_disk' => 'local', 'cv_path' => 'old.pdf', 'cv_size' => 11]);
        $failedDisk = Mockery::mock(FilesystemAdapter::class);
        $failedDisk->shouldReceive('putFileAs')->once()->andReturn(false);
        $failedDisk->shouldReceive('delete')->once()->withArgs(fn (string $path): bool => str_starts_with($path, 'wasla/cv/'.$user->id.'/'))->andReturnTrue();
        Storage::shouldReceive('disk')->with('local')->andReturn($failedDisk);

        $this->actingAs($user, 'sanctum')->postJson('/api/seeker/profile/upload-cv', [
            'cv_file' => UploadedFile::fake()->create('replacement.pdf', 1, 'application/pdf'),
        ])->assertServiceUnavailable();

        $disk->assertExists('old.pdf');
        $this->assertDatabaseHas('job_seeker_profiles', ['user_id' => $user->id, 'cv_path' => 'old.pdf']);
    }

    public function test_successful_cv_replacement_removes_only_the_previous_file(): void
    {
        $disk = Storage::fake('local');
        $user = $this->user();
        $old = 'wasla/cv/'.$user->id.'/old.pdf';
        $disk->put($old, 'original CV');
        $profile = JobSeekerProfile::create(['user_id' => $user->id, 'cv_disk' => 'local', 'cv_path' => $old]);

        $this->actingAs($user, 'sanctum')->postJson('/api/seeker/profile/upload-cv', [
            'cv_file' => UploadedFile::fake()->create('replacement.pdf', 1, 'application/pdf'),
        ])->assertCreated();

        $disk->assertMissing($old);
        $disk->assertExists($profile->fresh()->cv_path);
    }

    public function test_failed_company_document_storage_does_not_create_evidence_or_revoke_verification(): void
    {
        $owner = $this->user('employer');
        $company = $this->company($owner);
        Storage::fake('local');
        $failedDisk = Mockery::mock(FilesystemAdapter::class);
        $failedDisk->shouldReceive('putFileAs')->once()->andReturn(false);
        $failedDisk->shouldReceive('delete')->once()->withArgs(fn (string $path): bool => str_starts_with($path, 'wasla/companies/'.$company->id.'/'))->andReturnTrue();
        Storage::shouldReceive('disk')->with('local')->andReturn($failedDisk);

        $this->actingAs($owner, 'sanctum')->postJson('/api/employer/company/documents', [
            'document' => UploadedFile::fake()->create('evidence.pdf', 1, 'application/pdf'),
        ])->assertServiceUnavailable();

        $this->assertDatabaseCount('company_documents', 0);
        $this->assertTrue($company->fresh()->isVerified());
    }

    public function test_omitting_website_preserves_verification_but_identity_changes_supersede_old_evidence(): void
    {
        $owner = $this->user('employer');
        $company = $this->company($owner);
        $document = $this->document($company);
        $document->update(['review_status' => 'accepted']);
        $job = $this->job($company);

        $this->actingAs($owner, 'sanctum')->putJson('/api/employer/company', ['name' => $company->name, 'description' => 'Updated description'])
            ->assertOk()->assertJsonPath('data.verification_status', 'verified')->assertJsonPath('data.website', 'https://example.com');
        $this->assertDatabaseHas('company_documents', ['id' => $document->id, 'review_status' => 'accepted']);
        $this->getJson('/api/jobs/'.$job->id)->assertOk();

        $this->putJson('/api/employer/company', ['name' => 'New identity'])->assertOk()->assertJsonPath('data.verification_status', 'pending');

        $this->getJson('/api/jobs/'.$job->id)->assertNotFound();
        $this->assertDatabaseHas('company_documents', ['id' => $document->id, 'review_status' => 'superseded']);
        $this->actingAs($this->user('admin'), 'sanctum')->patchJson('/api/admin/companies/'.$company->id.'/verify', ['status' => 'verified'])->assertUnprocessable();
    }

    public function test_replaced_verification_evidence_cannot_be_reviewed_from_a_stale_queue_item(): void
    {
        Storage::fake('local');
        Notification::fake();
        $owner = $this->user('employer');
        $company = $this->company($owner);
        $company->update(['verification_status' => 'pending', 'verified_at' => null]);
        $old = $this->document($company);
        $newId = $this->actingAs($owner, 'sanctum')->postJson('/api/employer/company/documents', [
            'document' => UploadedFile::fake()->create('new-evidence.pdf', 1, 'application/pdf'),
        ])->assertCreated()->json('data.id');

        $this->actingAs($this->user('admin'), 'sanctum')->putJson('/api/admin/verifications/'.$old->id.'/approve')->assertConflict();
        $this->assertDatabaseHas('company_documents', ['id' => $old->id, 'review_status' => 'superseded']);
        $this->assertDatabaseHas('companies', ['id' => $company->id, 'verification_status' => 'pending']);
        Notification::assertNothingSent();
        $this->putJson('/api/admin/verifications/'.$newId.'/approve')->assertOk();
        $this->assertDatabaseHas('company_documents', ['id' => $newId, 'review_status' => 'accepted']);
    }

    public function test_rejected_replacement_evidence_cannot_be_bypassed_with_previously_accepted_documents(): void
    {
        Storage::fake('local');
        Notification::fake();
        $owner = $this->user('employer');
        $company = $this->company($owner);
        $previous = $this->document($company);
        $previous->update(['review_status' => 'accepted']);
        $newId = $this->actingAs($owner, 'sanctum')->postJson('/api/employer/company/documents', [
            'document' => UploadedFile::fake()->create('new-evidence.pdf', 1, 'application/pdf'),
            'registration_number' => 'NEW-REGISTRATION',
        ])->assertCreated()->json('data.id');

        $this->assertDatabaseHas('company_documents', ['id' => $previous->id, 'review_status' => 'superseded']);
        $this->actingAs($this->user('admin'), 'sanctum')->putJson('/api/admin/verifications/'.$newId.'/reject', ['reason' => 'Does not match.'])->assertOk();
        $this->patchJson('/api/admin/companies/'.$company->id.'/verify', ['status' => 'verified'])->assertUnprocessable();
        $this->assertDatabaseHas('companies', ['id' => $company->id, 'verification_status' => 'rejected', 'verified_at' => null]);
        Storage::disk('local')->assertExists($company->documents()->findOrFail($newId)->path);
        Notification::assertSentToTimes($owner, WaslaAlert::class, 1);
    }

    public function test_closed_and_moderated_jobs_cannot_be_paused_or_republished(): void
    {
        $owner = $this->user('employer');
        $company = $this->company($owner);
        $job = $this->job($company);
        $this->actingAs($owner, 'sanctum')->postJson('/api/employer/jobs/'.$job->id.'/close')->assertOk();
        $this->postJson('/api/employer/jobs/'.$job->id.'/pause')->assertConflict();
        $this->postJson('/api/employer/jobs/'.$job->id.'/publish')->assertConflict();
        $this->deleteJson('/api/employer/jobs/'.$job->id)->assertConflict();
        $this->assertDatabaseHas('job_posts', ['id' => $job->id, 'status' => 'closed']);

        $blocked = $this->job($company);
        $blocked->update(['status' => 'blocked', 'moderated_at' => now()]);
        $this->postJson('/api/employer/jobs/'.$blocked->id.'/pause')->assertForbidden();
        $this->assertDatabaseHas('job_posts', ['id' => $blocked->id, 'status' => 'blocked']);
    }

    public function test_pending_counter_matches_pending_documents_and_excludes_companies_without_evidence(): void
    {
        $withoutEvidence = $this->company($this->user('employer'));
        $withoutEvidence->update(['verification_status' => 'pending', 'verified_at' => null]);
        $withEvidence = $this->company($this->user('employer'));
        $withEvidence->update(['verification_status' => 'pending', 'verified_at' => null]);
        $this->document($withEvidence);
        $this->document($withEvidence);

        $this->actingAs($this->user('admin'), 'sanctum')->getJson('/api/admin/companies')->assertOk()->assertJsonPath('statistics.pending_verifications', 2);
        $this->getJson('/api/admin/verifications/pending')->assertOk()->assertJsonPath('data.total', 2);
    }

    public function test_saved_jobs_count_matches_the_visible_list_after_company_verification_is_revoked(): void
    {
        $company = $this->company($this->user('employer'));
        $job = $this->job($company);
        $seeker = $this->user();
        JobSeekerProfile::create(['user_id' => $seeker->id, 'basic_info' => ['job_title_ar' => 'Developer']]);
        $this->actingAs($seeker, 'sanctum')->postJson('/api/seeker/saved-jobs/'.$job->id)->assertOk();
        $this->getJson('/api/seeker/dashboard')->assertOk()->assertJsonPath('data.saved_jobs_count', 1);

        $company->update(['verification_status' => 'rejected', 'verified_at' => null]);

        $this->getJson('/api/seeker/dashboard')->assertOk()->assertJsonPath('data.saved_jobs_count', 0);
        $this->getJson('/api/seeker/saved-jobs')->assertOk()->assertJsonPath('data.total', 0);
        $this->getJson('/api/jobs/'.$job->id)->assertNotFound();
        $this->postJson('/api/seeker/jobs/'.$job->id.'/apply')->assertConflict();
        $this->getJson('/api/seeker/recommendations')->assertOk()->assertJsonCount(0, 'data');
    }

    /** @return array<string, array{string}> */
    public static function invalidJobFilters(): array
    {
        return [
            'category type' => ['category_id=invalid'], 'negative category' => ['category_id=-1'],
            'salary type' => ['salary_min=invalid'], 'negative salary' => ['salary_min=-1'],
            'query array' => ['q[]=invalid'], 'city array' => ['city[]=invalid'],
            'unknown job type' => ['job_type=unknown'], 'unknown employment type' => ['employment_type=unknown'],
        ];
    }

    #[DataProvider('invalidJobFilters')]
    public function test_invalid_job_search_filters_return_validation_errors(string $query): void
    {
        $this->getJson('/api/jobs?'.$query)->assertUnprocessable();
    }

    public function test_invalid_candidate_and_authentication_input_returns_validation_errors(): void
    {
        $owner = $this->user('employer');
        $this->company($owner);
        $this->actingAs($owner, 'sanctum')->getJson('/api/employer/candidates?skill[]=PHP')->assertUnprocessable()->assertJsonValidationErrors('skill');
        $this->postJson('/api/auth/login', ['email' => ['invalid'], 'password' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('email');
    }

    public function test_public_text_search_is_case_insensitive(): void
    {
        $this->job($this->company($this->user('employer')));

        $this->getJson('/api/jobs?q=developer')->assertOk()->assertJsonCount(1, 'data.data');
    }

    public function test_activation_otp_is_consumed_once_and_failed_attempts_are_persisted(): void
    {
        $this->freezeTime();
        $user = $this->user();
        $user->forceFill(['is_verified' => false, 'otp_code' => Hash::make('123456'), 'otp_expires_at' => now()->addMinutes(15)])->save();
        $this->postJson('/api/auth/verify-otp', ['email' => $user->email, 'otp' => '000000'])->assertBadRequest();
        $this->assertDatabaseHas('users', ['id' => $user->id, 'otp_attempts' => 1, 'is_verified' => false]);
        $this->postJson('/api/auth/verify-otp', ['email' => $user->email, 'otp' => '123456'])->assertOk();
        $this->postJson('/api/auth/verify-otp', ['email' => $user->email, 'otp' => '123456'])->assertBadRequest();
        $this->assertSame(1, $user->tokens()->count());
    }

    public function test_login_rate_limits_survive_recreating_the_limiter_and_cache_manager_store(): void
    {
        config(['cache.limiter' => 'database']);
        $this->app->forgetInstance(RateLimiter::class);
        \Illuminate\Support\Facades\RateLimiter::clearResolvedInstance(RateLimiter::class);
        $this->app->getProvider(AppServiceProvider::class)->boot();
        $user = $this->user();
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'wrong'])->assertUnauthorized();
            $this->app->make('cache')->forgetDriver('database');
            $this->app->forgetInstance(RateLimiter::class);
            \Illuminate\Support\Facades\RateLimiter::clearResolvedInstance(RateLimiter::class);
            $this->app->getProvider(AppServiceProvider::class)->boot();
        }

        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'wrong'])->assertTooManyRequests();
        $this->assertSame(0, $user->tokens()->count());
    }

    /** @return array<string, array{string}> */
    public static function unsafeMigrationCommands(): array
    {
        return ['rollback' => ['migrate:rollback'], 'reset' => ['migrate:reset'], 'refresh' => ['migrate:refresh']];
    }

    #[DataProvider('unsafeMigrationCommands')]
    public function test_legacy_rollback_is_refused_before_any_existing_records_are_deleted(string $command): void
    {
        $company = $this->company($this->user('employer'));
        $kernel = $this->app->make(Kernel::class);
        $kernel->rerouteSymfonyCommandEvents();
        $kernel->setArtisan(null);
        try {
            Artisan::call($command, ['--no-interaction' => true]);
            $this->fail('Reset must not roll back the legacy core tables.');
        } catch (LogicException $exception) {
            $this->assertStringContainsString('No rollback has started', $exception->getMessage());
        }

        $this->assertDatabaseHas('companies', ['id' => $company->id, 'name' => 'Example company']);
        $this->assertDatabaseHas('migrations', ['migration' => '2026_11_02_000001_wasla_core_tables']);
    }

    public function test_oversized_docx_xml_is_rejected_before_loading_its_contents(): void
    {
        if (! class_exists(ZipArchive::class)) {
            $this->markTestSkipped('Enable ext-zip to test DOCX parsing.');
        }
        $file = $this->docx(str_repeat('A', 15 * 1024 * 1024 + 1));

        $this->actingAs($this->user(), 'sanctum')->postJson('/api/seeker/profile/parse-cv', ['cv_file' => $file])
            ->assertUnprocessable()->assertJsonPath('message', 'Invalid or oversized DOCX content.');
    }

    public function test_valid_docx_content_is_parsed(): void
    {
        if (! class_exists(ZipArchive::class)) {
            $this->markTestSkipped('Enable ext-zip to test DOCX parsing.');
        }
        $file = $this->docx('<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>candidate@example.com Skills PHP Laravel</w:t></w:r></w:p></w:body></w:document>');

        $this->actingAs($this->user(), 'sanctum')->postJson('/api/seeker/profile/parse-cv', ['cv_file' => $file])
            ->assertOk()->assertJsonPath('parsed_data.email', 'candidate@example.com');
    }

    private function docx(string $xml): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'wasla-docx-');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', $xml);
        $zip->close();
        $this->beforeApplicationDestroyed(function () use ($path): void {
            if (is_file($path)) {
                unlink($path);
            }
        });

        return new UploadedFile($path, 'resume.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', null, true);
    }
}
