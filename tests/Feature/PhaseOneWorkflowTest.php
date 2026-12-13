<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\JobPost;
use App\Models\JobSeekerProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PhaseOneWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features' => array_fill_keys(array_keys(config('features')), false)]);
    }

    public function test_core_hiring_workflow_delivers_notifications_through_database_worker(): void
    {
        Storage::fake('local');
        config(['queue.default' => 'database', 'queue.connections.database.after_commit' => false]);
        $owner = User::factory()->create(['role' => 'employer', 'is_verified' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'is_verified' => true]);
        $seeker = User::factory()->create(['role' => 'seeker', 'is_verified' => true]);
        $this->actingAs($owner, 'sanctum')->putJson('/api/employer/company', ['name' => 'Phase One Company'])->assertOk();
        $owner->unsetRelation('company');
        $company = Company::where('user_id', $owner->id)->firstOrFail();
        $image = UploadedFile::fake()->createWithContent('registration.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a3ioAAAAASUVORK5CYII='));
        $documentId = $this->postJson('/api/employer/company/documents', ['document' => $image])->assertCreated()->json('data.id');
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/verifications/pending')->assertOk();
        $this->putJson('/api/admin/verifications/'.$documentId.'/approve')->assertOk();
        $this->postJson('/api/admin/companies/'.$company->id.'/quota', ['amount' => 2])->assertOk();
        $this->getJson('/api/admin/billing/history')->assertOk()->assertJsonCount(1, 'data.data');
        $owner->unsetRelation('company');
        $jobId = $this->actingAs($owner, 'sanctum')->postJson('/api/employer/jobs', [
            'title' => 'PHP Developer', 'description' => 'Build software', 'skills_required' => ['PHP'],
        ])->assertCreated()->json('data.id');
        $this->postJson('/api/employer/jobs/'.$jobId.'/publish')->assertOk();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseHas('quotas', ['company_id' => $company->id, 'available_posts' => 1]);
        $this->actingAs($seeker, 'sanctum')->putJson('/api/seeker/profile/section/basic-info', [
            'first_name' => 'Applicant', 'job_title_ar' => 'Developer',
        ])->assertOk();
        $this->putJson('/api/seeker/profile/section/skills', ['skills' => ['PHP']])->assertOk();
        $applicationId = $this->postJson('/api/seeker/jobs/'.$jobId.'/apply')->assertCreated()
            ->assertJsonPath('data.match_score', 100)->json('data.id');
        $this->postJson('/api/seeker/jobs/'.$jobId.'/apply')->assertConflict();
        $this->assertDatabaseCount('jobs', 1);
        $this->runWorker();
        $this->assertSame(1, $owner->notifications()->where('data', 'like', '%new_application%')->count());
        $this->actingAs($owner, 'sanctum')->getJson('/api/employer/jobs/'.$jobId.'/applicants')->assertOk()->assertJsonCount(1, 'data.data');
        $this->getJson('/api/employer/applications/'.$applicationId.'/contact')->assertForbidden();
        JobSeekerProfile::where('user_id', $seeker->id)->update(['show_contact' => true]);
        $this->getJson('/api/employer/applications/'.$applicationId.'/contact')->assertOk()->assertJsonPath('data.email', $seeker->email);
        foreach (['reviewing', 'accepted'] as $status) {
            $this->patchJson('/api/employer/applications/'.$applicationId.'/status', ['status' => $status])->assertOk();
            $this->runWorker();
        }
        $this->assertSame(2, $seeker->notifications()->count());
        $this->postJson('/api/employer/jobs/'.$jobId.'/close')->assertOk();
        $this->actingAs($seeker, 'sanctum')->getJson('/api/seeker/applications')->assertOk()->assertJsonPath('data.data.0.status', 'accepted');
        $this->getJson('/api/notifications')->assertOk();
        $this->assertDatabaseCount('job_notification_receipts', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
        $this->assertDatabaseCount('applications', 1);
        $this->assertDatabaseCount('application_status_histories', 2);
    }

    public function test_existing_subscription_allowance_is_preserved_while_subscription_endpoints_are_closed(): void
    {
        $owner = User::factory()->create(['role' => 'employer', 'is_verified' => true]);
        $company = Company::create(['user_id' => $owner->id, 'name' => 'Existing company', 'verification_status' => 'verified', 'verified_at' => now()]);
        $plan = DB::table('plans')->insertGetId(['name' => 'Existing', 'currency' => 'USD', 'duration_days' => 30, 'post_quota' => 2]);
        $subscription = DB::table('subscriptions')->insertGetId(['company_id' => $company->id, 'plan_id' => $plan,
            'status' => 'active', 'plan_snapshot' => json_encode(['name' => 'Existing']), 'remaining_posts' => 2, 'starts_at' => now()->subDay(), 'expires_at' => now()->addDays(29)]);
        $this->actingAs($owner, 'sanctum')->getJson('/api/employer/subscriptions')->assertNotFound();
        $jobId = $this->postJson('/api/employer/jobs', ['title' => 'Developer', 'description' => 'Build software', 'skills_required' => ['PHP']])
            ->assertCreated()->json('data.id');
        $this->postJson('/api/employer/jobs/'.$jobId.'/publish')->assertOk();
        $this->assertDatabaseHas('subscriptions', ['id' => $subscription, 'remaining_posts' => 1, 'status' => 'active']);
        $this->assertDatabaseCount('plans', 1);
    }

    public function test_cv_remains_private_and_moderation_preserves_applications_in_phase_one(): void
    {
        Storage::fake('local');
        $owner = User::factory()->create(['role' => 'employer', 'is_verified' => true]);
        $admin = User::factory()->create(['role' => 'admin', 'is_verified' => true]);
        $seeker = User::factory()->create(['role' => 'seeker', 'is_verified' => true]);
        $other = User::factory()->create(['role' => 'seeker', 'is_verified' => true]);
        $company = Company::create(['user_id' => $owner->id, 'name' => 'Company', 'verification_status' => 'verified', 'verified_at' => now()]);
        $job = JobPost::create(['company_id' => $company->id, 'title' => 'Developer', 'description' => 'Build', 'skills_required' => ['PHP'], 'status' => 'active', 'published_at' => now()]);
        JobSeekerProfile::create(['user_id' => $seeker->id, 'basic_info' => ['job_title_ar' => 'Developer'], 'skills' => ['PHP']]);
        $this->actingAs($seeker, 'sanctum')->postJson('/api/seeker/profile/upload-cv', [
            'cv_file' => UploadedFile::fake()->createWithContent('cv.pdf', "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF"),
        ])->assertCreated();
        $this->get('/api/seeker/profile/download-cv')->assertOk();
        $this->actingAs($other, 'sanctum')->getJson('/api/seeker/profile/download-cv')->assertNotFound();
        $applicationId = $this->actingAs($seeker, 'sanctum')->postJson('/api/seeker/jobs/'.$job->id.'/apply')->assertCreated()->json('data.id');
        $reportId = $this->postJson('/api/reports', ['job_post_id' => $job->id, 'reason' => 'Misleading vacancy'])->assertCreated()->json('data.id');
        $this->actingAs($admin, 'sanctum')->patchJson('/api/admin/reports/'.$reportId, ['status' => 'resolved', 'hide_job' => true])->assertOk();
        $this->getJson('/api/jobs/'.$job->id)->assertNotFound();
        $this->actingAs($owner, 'sanctum')->postJson('/api/employer/jobs/'.$job->id.'/publish')->assertForbidden();
        $this->actingAs($admin, 'sanctum')->putJson('/api/admin/companies/'.$company->id.'/freeze', ['reason' => 'Review'])->assertOk();
        $this->actingAs($owner, 'sanctum')->getJson('/api/user')->assertForbidden();
        $this->actingAs($admin, 'sanctum')->putJson('/api/admin/companies/'.$company->id.'/unfreeze')->assertOk();
        $this->assertDatabaseHas('applications', ['id' => $applicationId, 'job_post_id' => $job->id, 'seeker_user_id' => $seeker->id]);
        $this->assertDatabaseHas('abuse_reports', ['id' => $reportId, 'status' => 'resolved']);
        $this->assertDatabaseHas('job_posts', ['id' => $job->id, 'status' => 'blocked']);
        $this->assertDatabaseCount('companies', 1);
        $this->assertDatabaseCount('users', 4);
    }

    private function runWorker(): void
    {
        $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--tries' => 1, '--no-interaction' => true])
            ->assertSuccessful();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 0);
    }
}
