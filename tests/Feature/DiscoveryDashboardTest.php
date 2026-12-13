<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\JobPost;
use App\Models\JobSeekerProfile;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DiscoveryDashboardTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'seeker'): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role, 'is_verified' => true])->save();

        return $user;
    }

    private function company(User $employer): Company
    {
        return Company::create(['user_id' => $employer->id, 'name' => 'Acme', 'city' => 'Damascus', 'verification_status' => 'verified', 'verified_at' => now()]);
    }

    public function test_public_search_matches_company_skills_and_categories_but_hides_expired_jobs(): void
    {
        $this->freezeTime();
        $company = $this->company($this->user('employer'));
        $category = DB::table('job_categories')->insertGetId(['name_ar' => 'تقنية', 'name_en' => 'Technology', 'slug' => 'test-tech']);
        $job = JobPost::create(['company_id' => $company->id, 'title' => 'Engineer', 'description' => 'Build', 'skills_required' => ['Laravel'], 'status' => 'active', 'city' => 'Damascus', 'category_id' => $category]);
        JobPost::create(['company_id' => $company->id, 'title' => 'Laravel', 'description' => 'Old', 'status' => 'active', 'expires_at' => today()->subDay(), 'category_id' => $category]);

        $this->getJson('/api/jobs?q=Acme')->assertOk()->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.id', $job->id);
        $this->getJson('/api/jobs?q=Laravel&category_id='.$category)->assertOk()->assertJsonCount(1, 'data.data');
        $this->getJson('/api/jobs?q=missing')->assertOk()->assertJsonCount(0, 'data.data');
        $this->getJson('/api/categories')->assertOk()->assertJsonFragment(['slug' => 'test-tech', 'jobs_count' => 1]);
        $this->getJson('/api/cities')->assertOk()->assertJsonPath('data', ['Damascus']);
    }

    public function test_public_companies_hide_private_data_and_unverified_companies(): void
    {
        $company = $this->company($this->user('employer'));
        $pending = Company::create(['user_id' => $this->user('employer')->id, 'name' => 'Pending']);
        $this->getJson('/api/companies?city=Damascus')->assertOk()->assertJsonCount(1, 'data.data')->assertJsonMissingPath('data.data.0.user_id');
        $this->getJson('/api/companies/'.$company->id)->assertOk()->assertJsonMissingPath('data.company.documents')->assertJsonMissingPath('data.company.user_id');
        $this->getJson('/api/companies/'.$pending->id)->assertNotFound();
    }

    public function test_saved_jobs_are_idempotent_isolated_and_counted_in_dashboard(): void
    {
        $owner = $this->user();
        $other = $this->user();
        $company = $this->company($this->user('employer'));
        $job = JobPost::create(['company_id' => $company->id, 'title' => 'Engineer', 'description' => 'Build', 'status' => 'active']);
        $draft = JobPost::create(['company_id' => $company->id, 'title' => 'Draft', 'description' => 'Build']);

        $this->postJson('/api/seeker/saved-jobs/'.$job->id)->assertUnauthorized();
        $this->actingAs($owner, 'sanctum')->postJson('/api/seeker/saved-jobs/'.$job->id)->assertOk();
        $this->postJson('/api/seeker/saved-jobs/'.$job->id)->assertOk();
        $this->postJson('/api/seeker/saved-jobs/'.$draft->id)->assertNotFound();
        $this->getJson('/api/seeker/dashboard')->assertOk()->assertJsonPath('data.saved_jobs_count', 1)->assertJsonPath('data.completion_percentage', 0);
        $this->getJson('/api/seeker/saved-jobs')->assertOk()->assertJsonCount(1, 'data.data');
        $this->actingAs($other, 'sanctum')->deleteJson('/api/seeker/saved-jobs/'.$job->id)->assertOk();
        $this->assertDatabaseHas('saved_jobs', ['user_id' => $owner->id, 'job_post_id' => $job->id]);
        $this->getJson('/api/seeker/saved-jobs')->assertJsonCount(0, 'data.data');
        $this->actingAs($owner, 'sanctum')->deleteJson('/api/seeker/saved-jobs/'.$job->id)->assertOk();
        $this->getJson('/api/seeker/dashboard')->assertJsonPath('data.saved_jobs_count', 0);
    }

    public function test_candidate_views_respect_privacy_and_count_once_per_company_user_per_day(): void
    {
        $this->freezeTime();
        $seeker = $this->user();
        $employer = $this->user('employer');
        $this->company($employer);
        $profile = JobSeekerProfile::create([
            'user_id' => $seeker->id, 'is_public' => true, 'show_contact' => false,
            'references' => [['name' => 'Ref', 'phone' => '12345', 'email' => 'ref@example.com']],
            'preferences' => ['min_salary' => 5000],
        ]);
        $url = '/api/employer/candidates/'.$profile->id;
        $this->actingAs($employer, 'sanctum')->getJson($url)->assertOk()
            ->assertJsonMissingPath('data.contact')->assertJsonMissingPath('data.references.0.phone')
            ->assertJsonMissingPath('data.references.0.email')->assertJsonMissingPath('data.preferences');
        $this->getJson($url)->assertOk();
        $this->assertDatabaseCount('profile_views', 1);
        $this->actingAs($seeker, 'sanctum')->getJson('/api/seeker/dashboard')->assertJsonPath('data.profile_views_count', 1);

        $profile->update(['show_contact' => true]);
        $this->actingAs($employer, 'sanctum')->getJson($url)->assertOk()->assertJsonPath('data.contact.email', $seeker->email);
        $profile->update(['is_public' => false]);
        $this->getJson($url)->assertNotFound();
        $this->assertDatabaseCount('profile_views', 1);
        $this->actingAs($this->user('employer'), 'sanctum')->getJson($url)->assertForbidden();
    }

    public function test_statistics_use_monthly_windows_and_return_null_without_a_baseline(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 7)->startOfDay());
        $user = $this->user();
        $user->forceFill(['created_at' => '2026-10-05 00:00:00'])->save();
        $this->user();
        $this->user();
        $this->getJson('/api/statistics')->assertOk()->assertJsonPath('data.seekers.total', 3)
            ->assertJsonPath('data.seekers.new_this_month', 2)->assertJsonPath('data.seekers.growth_percentage', 100)
            ->assertJsonPath('data.companies.growth_percentage', null);
    }

    public function test_categories_are_managed_only_by_admins_and_validate_unique_slugs(): void
    {
        $payload = ['name_ar' => 'تقنية', 'name_en' => 'Technology', 'slug' => 'test-tech'];
        $this->actingAs($this->user('employer'), 'sanctum')->postJson('/api/admin/categories', $payload)->assertForbidden();
        $this->actingAs($this->user('admin'), 'sanctum')->postJson('/api/admin/categories', $payload)->assertCreated();
        $this->postJson('/api/admin/categories', $payload)->assertUnprocessable()->assertJsonValidationErrors('slug');
        $category = DB::table('job_categories')->where('slug', 'test-tech')->value('id');
        $this->putJson('/api/admin/categories/'.$category, $payload + [])->assertOk();
        $this->deleteJson('/api/admin/categories/'.$category)->assertOk();
        $this->assertDatabaseMissing('job_categories', ['id' => $category]);
    }
}
