<?php

namespace Tests\Feature;

use App\Events\JobPublished;
use App\Listeners\NotifyMatchingSeekers;
use App\Models\Company;
use App\Models\JobPost;
use App\Models\JobSeekerProfile;
use App\Models\User;
use App\Services\JobAlerts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PhaseOneReleaseTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['features' => array_fill_keys(array_keys(config('features')), false)]);
    }

    /** @return array<string, array{string, string, string}> */
    public static function disabledEndpoints(): array
    {
        return [
            'POST /visits' => ['POST', '/api/visits', 'seeker'],
            'GET /statistics' => ['GET', '/api/statistics', 'seeker'],
            'GET /companies' => ['GET', '/api/companies', 'seeker'],
            'GET /companies/1' => ['GET', '/api/companies/1', 'seeker'],
            'GET /plans' => ['GET', '/api/plans', 'seeker'],
            'GET /seeker/dashboard' => ['GET', '/api/seeker/dashboard', 'seeker'],
            'GET /seeker/saved-jobs' => ['GET', '/api/seeker/saved-jobs', 'seeker'],
            'GET /seeker/recommendations' => ['GET', '/api/seeker/recommendations', 'seeker'],
            'GET /seeker/jobs/1/match' => ['GET', '/api/seeker/jobs/1/match', 'seeker'],
            'GET /seeker/profile/ats-analysis' => ['GET', '/api/seeker/profile/ats-analysis', 'seeker'],
            'GET /seeker/profile/generate-cv' => ['GET', '/api/seeker/profile/generate-cv', 'seeker'],
            'GET /profiles/1/avatar' => ['GET', '/api/profiles/1/avatar', 'seeker'],
            'GET /profiles/1/portfolio/entry/files/file' => ['GET', '/api/profiles/1/portfolio/entry/files/file', 'seeker'],
            'POST /seeker/saved-jobs/1' => ['POST', '/api/seeker/saved-jobs/1', 'seeker'],
            'DELETE /seeker/saved-jobs/1' => ['DELETE', '/api/seeker/saved-jobs/1', 'seeker'],
            'POST /seeker/profile/parse-cv' => ['POST', '/api/seeker/profile/parse-cv', 'seeker'],
            'POST /seeker/profile/avatar' => ['POST', '/api/seeker/profile/avatar', 'seeker'],
            'DELETE /seeker/profile/avatar' => ['DELETE', '/api/seeker/profile/avatar', 'seeker'],
            'GET /seeker/profile/portfolio' => ['GET', '/api/seeker/profile/portfolio', 'seeker'],
            'POST /seeker/profile/portfolio' => ['POST', '/api/seeker/profile/portfolio', 'seeker'],
            'PUT /seeker/profile/portfolio/entry' => ['PUT', '/api/seeker/profile/portfolio/entry', 'seeker'],
            'DELETE /seeker/profile/portfolio/entry' => ['DELETE', '/api/seeker/profile/portfolio/entry', 'seeker'],
            'GET /seeker/profile/certificates' => ['GET', '/api/seeker/profile/certificates', 'seeker'],
            'POST /seeker/profile/certificates' => ['POST', '/api/seeker/profile/certificates', 'seeker'],
            'PUT /seeker/profile/certificates/entry' => ['PUT', '/api/seeker/profile/certificates/entry', 'seeker'],
            'DELETE /seeker/profile/certificates/entry' => ['DELETE', '/api/seeker/profile/certificates/entry', 'seeker'],
            'GET /seeker/profile/references' => ['GET', '/api/seeker/profile/references', 'seeker'],
            'POST /seeker/profile/references' => ['POST', '/api/seeker/profile/references', 'seeker'],
            'PUT /seeker/profile/references/entry' => ['PUT', '/api/seeker/profile/references/entry', 'seeker'],
            'DELETE /seeker/profile/references/entry' => ['DELETE', '/api/seeker/profile/references/entry', 'seeker'],
            'GET /employer/candidates' => ['GET', '/api/employer/candidates', 'employer'],
            'GET /employer/candidates/1' => ['GET', '/api/employer/candidates/1', 'employer'],
            'GET /employer/subscriptions' => ['GET', '/api/employer/subscriptions', 'employer'],
            'POST /employer/subscriptions' => ['POST', '/api/employer/subscriptions', 'employer'],
            'DELETE /employer/subscriptions/1' => ['DELETE', '/api/employer/subscriptions/1', 'employer'],
            'GET /admin/dashboard/stats' => ['GET', '/api/admin/dashboard/stats', 'admin'],
            'GET /admin/dashboard/export' => ['GET', '/api/admin/dashboard/export', 'admin'],
            'GET /admin/employees' => ['GET', '/api/admin/employees', 'admin'],
            'POST /admin/employees' => ['POST', '/api/admin/employees', 'admin'],
            'PUT /admin/employees/1' => ['PUT', '/api/admin/employees/1', 'admin'],
            'PATCH /admin/employees/1' => ['PATCH', '/api/admin/employees/1', 'admin'],
            'DELETE /admin/employees/1' => ['DELETE', '/api/admin/employees/1', 'admin'],
            'POST /admin/categories' => ['POST', '/api/admin/categories', 'admin'],
            'PUT /admin/categories/1' => ['PUT', '/api/admin/categories/1', 'admin'],
            'DELETE /admin/categories/1' => ['DELETE', '/api/admin/categories/1', 'admin'],
            'GET /admin/plans' => ['GET', '/api/admin/plans', 'admin'],
            'POST /admin/plans' => ['POST', '/api/admin/plans', 'admin'],
            'PUT /admin/plans/1' => ['PUT', '/api/admin/plans/1', 'admin'],
            'GET /admin/subscriptions' => ['GET', '/api/admin/subscriptions', 'admin'],
            'PATCH /admin/subscriptions/1' => ['PATCH', '/api/admin/subscriptions/1', 'admin'],
            'GET /admin/jobs/1/applicants/export' => ['GET', '/api/admin/jobs/1/applicants/export', 'admin'],
        ];
    }

    #[DataProvider('disabledEndpoints')]
    public function test_disabled_endpoints_return_404_before_validation_or_mutation(string $method, string $uri, string $role): void
    {
        $user = User::factory()->create(['role' => $role, 'is_verified' => true]);
        $this->actingAs($user, 'sanctum')->json($method, $uri, [])
            ->assertNotFound()->assertJsonPath('message', 'Feature unavailable.');
        foreach (['plans', 'subscriptions', 'saved_jobs', 'profile_views', 'site_visits', 'admin_activities', 'job_seeker_profiles'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertDatabaseCount('users', 1);
    }

    public function test_disabled_public_and_private_features_are_unavailable_to_guests(): void
    {
        $this->getJson('/api/plans')->assertNotFound()->assertJsonPath('message', 'Feature unavailable.');
        $this->getJson('/api/admin/employees')->assertNotFound()->assertJsonPath('message', 'Feature unavailable.');
        $this->getJson('/api/seeker/profile')->assertUnauthorized();
    }

    public function test_reenabling_one_feature_does_not_enable_others_or_bypass_roles(): void
    {
        config(['features.subscriptions' => true]);
        $this->getJson('/api/plans')->assertOk();
        $this->getJson('/api/companies')->assertNotFound();
        $this->postJson('/api/admin/plans')->assertUnauthorized();
        $seeker = User::factory()->create(['role' => 'seeker', 'is_verified' => true]);
        $this->actingAs($seeker, 'sanctum')->postJson('/api/admin/plans')->assertForbidden();
    }

    public function test_basic_profile_contract_hides_deferred_data_without_deleting_it(): void
    {
        $seeker = User::factory()->create(['role' => 'seeker', 'is_verified' => true]);
        $profile = JobSeekerProfile::create([
            'user_id' => $seeker->id,
            'basic_info' => ['job_title_ar' => 'Developer', 'summary_ar' => 'Summary', 'city' => 'Damascus'],
            'skills' => ['PHP'], 'languages' => ['Arabic'],
            'education' => [['degree' => 'Computer Science']],
            'experience' => [['title' => 'Developer', 'years' => 2]],
            'portfolio' => [['id' => 'old-project', 'title' => 'Existing project']],
            'certificates' => [['id' => 'old-certificate', 'title' => 'Existing certificate']],
            'references' => [['name' => 'Existing reference']],
            'avatar_disk' => 'local', 'avatar_path' => 'existing-avatar.png',
        ]);
        $before = $profile->fresh()->getRawOriginal();
        $this->actingAs($seeker, 'sanctum')->getJson('/api/seeker/profile')->assertOk()
            ->assertJsonPath('data.completion_percentage', 100)
            ->assertJsonPath('data.missing_sections', [])
            ->assertJsonPath('data.recommendations', [])
            ->assertJsonPath('data.portfolio', [])
            ->assertJsonPath('data.certificates', [])
            ->assertJsonPath('data.references', [])
            ->assertJsonPath('data.avatar_url', null)
            ->assertJsonPath('data.avatar_uploaded', false);
        $this->assertSame($before, $profile->fresh()->getRawOriginal());
        config(['features.extended_profile' => true]);
        $this->getJson('/api/seeker/profile')->assertOk()->assertJsonPath('data.portfolio.0.title', 'Existing project');
    }

    public function test_phase_two_events_commands_and_scheduler_do_not_send_alerts(): void
    {
        $this->travelTo(now()->startOfHour());
        $owner = User::factory()->create(['role' => 'employer', 'is_verified' => true]);
        $company = Company::create(['user_id' => $owner->id, 'name' => 'Company', 'verification_status' => 'verified', 'verified_at' => now()]);
        $job = JobPost::create(['company_id' => $company->id, 'title' => 'Developer', 'description' => 'Build', 'status' => 'active', 'expires_at' => today()->addDay()]);
        Queue::fake();
        JobPublished::dispatch($job->id);
        Queue::assertNothingPushed();
        $this->app->make(NotifyMatchingSeekers::class)->handle(new JobPublished($job->id));
        $this->assertFalse($this->app->make(JobAlerts::class)->send($job->id, $owner->id, 'job_deadline'));
        $this->artisan('wasla:notify-expiring-jobs', ['--no-interaction' => true])->expectsOutput('Job alerts are disabled.')->assertSuccessful();
        $this->artisan('schedule:run', ['--no-interaction' => true])->assertSuccessful();
        $this->assertDatabaseCount('job_notification_receipts', 0);
        $this->assertDatabaseCount('notifications', 0);
    }

    public function test_browsing_core_jobs_does_not_collect_deferred_analytics(): void
    {
        $this->getJson('/api/jobs')->assertOk();
        $this->getJson('/api/categories')->assertOk();
        $this->getJson('/api/cities')->assertOk();
        $this->assertDatabaseCount('site_visits', 0);
    }

    public function test_cached_routes_still_apply_feature_flags_at_request_time(): void
    {
        try {
            $this->artisan('route:cache', ['--no-interaction' => true])->assertSuccessful();
            $this->refreshApplication();
            if ($this->usingInMemoryDatabases()) {
                $this->restoreInMemoryDatabase();
            }
            config(['features.subscriptions' => false]);
            $this->getJson('/api/plans')->assertNotFound();
            config(['features.subscriptions' => true]);
            $this->getJson('/api/plans')->assertOk();
        } finally {
            $this->artisan('route:clear', ['--no-interaction' => true])->assertSuccessful();
        }
    }

    public function test_cached_routes_return_404_for_all_deferred_endpoints_including_head(): void
    {
        try {
            $this->artisan('route:cache', ['--no-interaction' => true])->assertSuccessful();
            $this->refreshApplication();
            config(['features' => array_fill_keys(array_keys(config('features')), false)]);

            foreach (self::disabledEndpoints() as [$method, $uri, $role]) {
                $user = User::factory()->make(['role' => $role, 'is_verified' => true]);
                $this->actingAs($user, 'sanctum')->json($method, $uri)
                    ->assertNotFound()->assertJsonPath('message', 'Feature unavailable.');
                if ($method === 'GET') {
                    $this->json('HEAD', $uri)->assertNotFound();
                }
            }
        } finally {
            $this->artisan('route:clear', ['--no-interaction' => true])->assertSuccessful();
        }
    }
}
