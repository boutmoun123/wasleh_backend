<?php

namespace Tests\Feature;

use App\Models\AbuseReport;
use App\Models\Application;
use App\Models\Company;
use App\Models\CompanyDocument;
use App\Models\JobPost;
use App\Models\JobSeekerProfile;
use App\Models\Quota;
use App\Models\User;
use App\Notifications\WaslaAlert;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminManagementTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'admin', ?string $adminRole = null): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role, 'admin_role' => $adminRole, 'is_verified' => true])->save();

        return $user;
    }

    private function company(?User $owner = null): Company
    {
        return Company::create(['user_id' => ($owner ?? $this->user('employer'))->id, 'name' => 'Example company',
            'verification_status' => 'verified', 'verified_at' => now()]);
    }

    private function job(Company $company): JobPost
    {
        return JobPost::create(['company_id' => $company->id, 'title' => 'Developer', 'description' => 'Build products',
            'skills_required' => ['PHP'], 'status' => 'active', 'published_at' => now()]);
    }

    private function document(Company $company): CompanyDocument
    {
        return $company->documents()->create(['original_name' => 'registration.pdf', 'disk' => 'local', 'path' => 'private/registration.pdf',
            'mime' => 'application/pdf', 'size' => 1234, 'review_status' => 'pending']);
    }

    public function test_super_admin_can_manage_employees_without_exposing_credentials(): void
    {
        $this->freezeTime();
        $admin = $this->user();
        $payload = ['name' => 'Support colleague', 'email' => 'support@example.com', 'password' => 'SecurePass123',
            'admin_role' => 'support', 'is_verified' => false, 'role' => 'seeker'];

        $id = $this->actingAs($admin, 'sanctum')->postJson('/api/admin/employees', $payload)->assertCreated()
            ->assertJsonPath('data.admin_role', 'support')->assertJsonPath('data.role', 'admin')->assertJsonMissingPath('data.password')->json('data.id');

        $employee = User::findOrFail($id);
        $this->assertTrue(Hash::check('SecurePass123', $employee->password));
        $this->assertTrue($employee->is_verified);
        $this->postJson('/api/admin/employees', $payload)->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->postJson('/api/admin/employees', array_merge($payload, ['email' => 'invalid@example.com', 'admin_role' => 'owner']))
            ->assertUnprocessable()->assertJsonValidationErrors('admin_role');
        $this->getJson('/api/admin/employees?search=support@example.com')->assertOk()->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $id)->assertJsonMissingPath('data.data.0.otp_code');
        $this->postJson('/api/auth/login', ['email' => $employee->email, 'password' => 'SecurePass123'])->assertOk()
            ->assertJsonPath('user.admin_role', 'support');
        $this->assertSame(now()->toDateTimeString(), $employee->fresh()->last_login_at->toDateTimeString());
        $this->assertSame(1, $employee->tokens()->count());
        $this->patchJson('/api/admin/employees/'.$id, ['role' => 'reviewer'])->assertOk()->assertJsonPath('data.admin_role', 'reviewer');
        $this->assertSame(0, $employee->tokens()->count());
        $this->assertDatabaseHas('users', ['id' => $id, 'admin_role' => 'reviewer']);
        $this->deleteJson('/api/admin/employees/'.$id)->assertOk()->assertJsonPath('data.is_active', false);
        $this->assertDatabaseHas('users', ['id' => $id, 'is_active' => false]);
        $this->getJson('/api/admin/employees?search=support@example.com')->assertOk()->assertJsonCount(0, 'data.data');
        $this->postJson('/api/auth/login', ['email' => $employee->email, 'password' => 'SecurePass123'])->assertForbidden();
        $this->actingAs($employee->fresh(), 'sanctum')->getJson('/api/user')->assertForbidden();
        $this->assertDatabaseCount('admin_activities', 3);
    }

    public function test_administrators_cannot_disable_or_demote_themselves_or_edit_a_seeker_as_employee(): void
    {
        $admin = $this->user();
        $seeker = $this->user('seeker');
        $this->actingAs($admin, 'sanctum')->deleteJson('/api/admin/employees/'.$admin->id)->assertConflict();
        $this->patchJson('/api/admin/employees/'.$admin->id, ['admin_role' => 'reviewer'])->assertConflict();
        $this->patchJson('/api/admin/employees/'.$seeker->id, ['name' => 'Changed'])->assertNotFound();
        $this->assertDatabaseHas('users', ['id' => $admin->id, 'is_active' => true, 'admin_role' => null]);
        $this->assertDatabaseCount('admin_activities', 0);
    }

    public function test_company_search_returns_email_plan_total_balance_and_safe_document_metadata(): void
    {
        $this->freezeTime();
        $company = $this->company();
        $company->user->update(['email' => 'billing@example.com']);
        Quota::create(['company_id' => $company->id, 'available_posts' => 2]);
        $this->document($company);
        $plan = DB::table('plans')->insertGetId(['name' => 'Professional', 'currency' => 'USD', 'duration_days' => 30, 'post_quota' => 5]);
        DB::table('subscriptions')->insert(['company_id' => $company->id, 'plan_id' => $plan, 'status' => 'active',
            'remaining_posts' => 3, 'plan_snapshot' => json_encode(['name' => 'Professional']), 'starts_at' => now()->subDay(), 'expires_at' => now()->addDays(29)]);
        $pending = $this->company();
        $pending->update(['verification_status' => 'pending', 'verified_at' => null]);

        $this->actingAs($this->user(), 'sanctum')->getJson('/api/admin/companies?search=billing@example.com&status=verified')->assertOk()
            ->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.email', 'billing@example.com')
            ->assertJsonPath('data.data.0.available_posts', 5)->assertJsonPath('data.data.0.plan.name', 'Professional')
            ->assertJsonPath('data.data.0.documents.0.size', 1234)->assertJsonMissingPath('data.data.0.documents.0.path')
            ->assertJsonMissingPath('data.data.0.user.password')->assertJsonPath('statistics.total_companies', 2)
            ->assertJsonPath('statistics.pending_verifications', 0)->assertJsonPath('statistics.active_subscriptions', 1);
        $this->getJson('/api/admin/companies?status=pending')->assertOk()->assertJsonPath('data.data.0.id', $pending->id);
        $this->getJson('/api/admin/companies?status=unknown')->assertUnprocessable()->assertJsonValidationErrors('status');
    }

    public function test_legacy_and_pdf_quota_endpoints_record_actor_balance_and_history_atomically(): void
    {
        $this->freezeTime();
        $company = $this->company();
        $admin = $this->user('admin', 'support');
        Quota::create(['company_id' => $company->id, 'available_posts' => 2]);
        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/companies/'.$company->id.'/quota', ['amount' => 3])->assertOk()->assertJsonPath('data.available_posts', 5);
        $this->putJson('/api/admin/companies/'.$company->id.'/balance', ['add_jobs' => 10, 'note' => 'External payment'])->assertOk()->assertJsonPath('data.available_posts', 15);
        $this->getJson('/api/admin/billing/history?company_id='.$company->id)->assertOk()->assertJsonCount(2, 'data.data')
            ->assertJsonPath('data.data.0.amount', 10)->assertJsonPath('data.data.0.actor_name', $admin->name)->assertJsonPath('data.data.0.balance_after', 15);
        $this->getJson('/api/admin/billing/history?company_id=999999')->assertOk()->assertJsonCount(0, 'data.data');
        $this->postJson('/api/admin/companies/'.$company->id.'/quota', ['amount' => 0])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->putJson('/api/admin/companies/'.$company->id.'/balance', [])->assertUnprocessable()->assertJsonValidationErrors('add_jobs');
        $this->postJson('/api/admin/companies/'.$company->id.'/quota', ['amount' => 2, 'add_jobs' => 4])->assertUnprocessable();
        $this->actingAs($this->user('admin', 'reviewer'), 'sanctum')->postJson('/api/admin/companies/'.$company->id.'/quota', ['amount' => 5])->assertForbidden();
        $this->assertDatabaseHas('quotas', ['company_id' => $company->id, 'available_posts' => 15]);
        $this->assertDatabaseCount('quota_adjustments', 2);
        $this->assertDatabaseCount('admin_activities', 2);
    }

    public function test_verification_queue_supports_upload_registration_approval_and_owner_notification(): void
    {
        Storage::fake('local');
        Notification::fake();
        $owner = $this->user('employer');
        $this->actingAs($owner, 'sanctum')->putJson('/api/employer/company', ['name' => 'Pending company', 'registration_number' => 'REG123'])->assertOk();
        $owner->unsetRelation('company');
        $image = UploadedFile::fake()->createWithContent('registration.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a3ioAAAAASUVORK5CYII='));
        $id = $this->postJson('/api/employer/company/documents', ['document' => $image])->assertCreated()->json('data.id');
        $reviewer = $this->user('admin', 'reviewer');
        $this->actingAs($reviewer, 'sanctum')->getJson('/api/admin/verifications/pending')->assertOk()->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.id', $id)->assertJsonPath('data.data.0.company.registration_number', 'REG123')
            ->assertJsonPath('data.data.0.mime', 'image/png')->assertJsonMissingPath('data.data.0.path');
        $this->putJson('/api/admin/verifications/'.$id.'/approve')->assertOk()->assertJsonPath('data.verification_status', 'verified');
        $this->assertDatabaseHas('company_documents', ['id' => $id, 'review_status' => 'accepted']);
        $this->getJson('/api/admin/verifications/pending')->assertOk()->assertJsonCount(0, 'data.data');
        $this->putJson('/api/admin/verifications/'.$id.'/approve')->assertConflict();
        Notification::assertSentToOnce($owner, WaslaAlert::class);
        $this->assertDatabaseHas('admin_activities', ['actor_id' => $reviewer->id, 'action' => 'company.verified']);
    }

    public function test_rejection_requires_a_reason_and_legacy_verification_cannot_approve_without_evidence(): void
    {
        Notification::fake();
        $company = $this->company();
        $company->update(['verification_status' => 'pending', 'verified_at' => null]);
        $admin = $this->user();
        $this->actingAs($admin, 'sanctum')->patchJson('/api/admin/companies/'.$company->id.'/verify', ['status' => 'verified'])->assertUnprocessable();
        $document = $this->document($company);
        $this->putJson('/api/admin/verifications/'.$document->id.'/reject')->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->assertDatabaseHas('company_documents', ['id' => $document->id, 'review_status' => 'pending']);
        Notification::assertNothingSent();
        $this->putJson('/api/admin/verifications/'.$document->id.'/reject', ['reason' => 'Unreadable registration'])->assertOk()
            ->assertJsonPath('data.verification_note', 'Unreadable registration');
        $this->assertDatabaseHas('company_documents', ['id' => $document->id, 'review_status' => 'rejected', 'review_note' => 'Unreadable registration']);
        Notification::assertSentTo($company->user, WaslaAlert::class, fn (WaslaAlert $notification): bool => str_contains($notification->toArray($company->user)['message'], 'Unreadable registration'));
        $this->patchJson('/api/admin/companies/'.$company->id.'/verify', ['status' => 'verified'])->assertUnprocessable();
        $new = $this->document($company);
        $this->patchJson('/api/admin/companies/'.$company->id.'/verify', ['status' => 'verified'])->assertOk();
        $this->assertDatabaseHas('company_documents', ['id' => $new->id, 'review_status' => 'accepted']);
        $this->assertDatabaseHas('company_documents', ['id' => $document->id, 'review_status' => 'rejected']);
    }

    public function test_report_moderation_cannot_be_bypassed_by_republishing_and_hides_all_discovery_paths(): void
    {
        $owner = $this->user('employer');
        $company = $this->company($owner);
        $job = $this->job($company);
        $seeker = $this->user('seeker');
        JobSeekerProfile::create(['user_id' => $seeker->id, 'basic_info' => ['job_title_ar' => 'مطور']]);
        $this->actingAs($seeker, 'sanctum')->postJson('/api/seeker/saved-jobs/'.$job->id)->assertOk();
        $report = $this->postJson('/api/reports', ['job_post_id' => $job->id, 'reason' => 'Misleading vacancy'])->assertCreated()->json('data.id');
        $admin = $this->user('admin', 'reviewer');
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/reports/pending')->assertOk()->assertJsonCount(1, 'data.data')
            ->assertJsonPath('data.data.0.job_post.title', 'Developer')->assertJsonPath('data.data.0.reporter.name', $seeker->name);
        $this->patchJson('/api/admin/reports/'.$report, ['status' => 'resolved', 'hide_job' => true])->assertOk();
        $this->assertDatabaseHas('job_posts', ['id' => $job->id, 'status' => 'blocked', 'moderated_by' => $admin->id]);
        $this->actingAs($owner, 'sanctum')->postJson('/api/employer/jobs/'.$job->id.'/publish')->assertForbidden();
        $this->putJson('/api/employer/jobs/'.$job->id, ['title' => 'Changed', 'description' => 'Build', 'skills_required' => ['PHP'], 'moderated_at' => null])->assertForbidden();
        $this->postJson('/api/employer/jobs/'.$job->id.'/close')->assertForbidden();
        $this->getJson('/api/jobs/'.$job->id)->assertNotFound();
        $this->getJson('/api/jobs')->assertOk()->assertJsonCount(0, 'data.data');
        $this->actingAs($seeker, 'sanctum')->getJson('/api/seeker/saved-jobs')->assertOk()->assertJsonCount(0, 'data.data');
        $this->getJson('/api/seeker/recommendations')->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/seeker/jobs/'.$job->id.'/match')->assertNotFound();
        $this->postJson('/api/seeker/jobs/'.$job->id.'/apply')->assertConflict();
        $this->assertDatabaseCount('applications', 0);
        $this->assertDatabaseHas('abuse_reports', ['id' => $report, 'status' => 'resolved']);
    }

    public function test_admin_removal_preserves_applications_and_resolves_pending_reports(): void
    {
        $company = $this->company();
        $job = $this->job($company);
        $seeker = $this->user('seeker');
        $application = Application::create(['job_post_id' => $job->id, 'seeker_user_id' => $seeker->id, 'status' => 'new']);
        $report = AbuseReport::create(['job_post_id' => $job->id, 'reporter_id' => $seeker->id, 'reason' => 'Fake']);
        $this->actingAs($this->user(), 'sanctum')->deleteJson('/api/admin/jobs/'.$job->id, ['reason' => 'Policy violation'])->assertOk();
        $this->assertDatabaseHas('job_posts', ['id' => $job->id, 'status' => 'removed', 'moderation_reason' => 'Policy violation']);
        $this->assertDatabaseHas('applications', ['id' => $application->id, 'status' => 'new']);
        $this->assertDatabaseHas('abuse_reports', ['id' => $report->id, 'status' => 'resolved']);
        $this->getJson('/api/jobs/'.$job->id)->assertNotFound();
        $this->actingAs($company->user, 'sanctum')->postJson('/api/employer/jobs/'.$job->id.'/publish')->assertForbidden();
    }

    public function test_freezing_revokes_tokens_blocks_account_access_and_hides_company_jobs_until_unfrozen(): void
    {
        Notification::fake();
        $owner = $this->user('employer');
        $company = $this->company($owner);
        $job = $this->job($company);
        $owner->createToken('existing');
        $admin = $this->user();
        $this->actingAs($admin, 'sanctum')->putJson('/api/admin/companies/'.$company->id.'/freeze', ['reason' => 'Repeated abuse'])->assertOk();
        $this->assertSame(0, $owner->tokens()->count());
        $this->assertFalse($company->fresh()->isVerified());
        $this->getJson('/api/admin/companies?status=frozen')->assertOk()->assertJsonPath('data.data.0.id', $company->id);
        $this->getJson('/api/companies')->assertOk()->assertJsonCount(0, 'data.data');
        $this->getJson('/api/companies/'.$company->id)->assertNotFound();
        $this->getJson('/api/jobs/'.$job->id)->assertNotFound();
        $this->getJson('/api/jobs')->assertOk()->assertJsonCount(0, 'data.data');
        $this->postJson('/api/auth/login', ['email' => $owner->email, 'password' => 'password'])->assertForbidden();
        $this->actingAs($owner, 'sanctum')->getJson('/api/user')->assertForbidden();
        $this->putJson('/api/employer/company', ['name' => 'Changed'])->assertForbidden();
        $this->postJson('/api/employer/jobs/'.$job->id.'/publish')->assertForbidden();
        $this->actingAs($admin, 'sanctum')->putJson('/api/admin/companies/'.$company->id.'/unfreeze')->assertOk();
        $this->assertTrue($company->fresh()->isVerified());
        $this->getJson('/api/jobs/'.$job->id)->assertOk();
        $this->postJson('/api/auth/login', ['email' => $owner->email, 'password' => 'password'])->assertOk();
        Notification::assertSentToOnce($owner, WaslaAlert::class);
        $this->assertDatabaseHas('admin_activities', ['action' => 'company.frozen', 'actor_id' => $admin->id]);
        $this->assertDatabaseHas('admin_activities', ['action' => 'company.unfrozen', 'actor_id' => $admin->id]);
    }

    public function test_dismiss_alias_closes_only_the_selected_report(): void
    {
        $seeker = $this->user('seeker');
        $company = $this->company();
        $job = $this->job($company);
        $first = AbuseReport::create(['job_post_id' => $job->id, 'reporter_id' => $seeker->id, 'reason' => 'First']);
        $second = AbuseReport::create(['job_post_id' => $job->id, 'reporter_id' => $seeker->id, 'reason' => 'Second']);
        $this->actingAs($this->user('admin', 'support'), 'sanctum')->putJson('/api/admin/reports/'.$first->id.'/dismiss')->assertOk();
        $this->getJson('/api/admin/reports/pending')->assertOk()->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.id', $second->id);
        $this->assertDatabaseHas('abuse_reports', ['id' => $first->id, 'status' => 'dismissed']);
        $this->assertDatabaseHas('job_posts', ['id' => $job->id, 'status' => 'active', 'moderated_at' => null]);
    }
}
