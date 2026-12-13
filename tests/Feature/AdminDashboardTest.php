<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\JobPost;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role = 'admin', ?string $adminRole = null): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role, 'admin_role' => $adminRole, 'is_verified' => true])->save();

        return $user;
    }

    /** @return array<string, array{string, ?string, list<string>}> */
    public static function permissions(): array
    {
        return [
            'super admin' => ['admin', 'super_admin', ['dashboard.view', 'companies.view', 'verifications.review', 'billing.manage', 'reports.review', 'employees.manage', 'plans.manage', 'categories.manage', 'applicants.export']],
            'legacy admin' => ['admin', null, ['dashboard.view', 'companies.view', 'verifications.review', 'billing.manage', 'reports.review', 'employees.manage', 'plans.manage', 'categories.manage', 'applicants.export']],
            'support' => ['admin', 'support', ['dashboard.view', 'companies.view', 'billing.manage', 'reports.review']],
            'reviewer' => ['admin', 'reviewer', ['dashboard.view', 'companies.view', 'verifications.review', 'reports.review']],
            'seeker' => ['seeker', 'super_admin', []],
            'employer' => ['employer', 'super_admin', []],
            'unknown role' => ['admin', 'unknown', []],
        ];
    }

    #[DataProvider('permissions')]
    public function test_admin_permissions_are_limited_to_the_assigned_role(string $role, ?string $adminRole, array $allowed): void
    {
        $user = $this->user($role, $adminRole);

        foreach (['dashboard.view', 'companies.view', 'verifications.review', 'billing.manage', 'reports.review', 'employees.manage', 'plans.manage', 'categories.manage', 'applicants.export'] as $ability) {
            $this->assertSame(in_array($ability, $allowed, true), Gate::forUser($user)->allows('admin.'.$ability), $ability);
        }
    }

    public function test_daily_visits_are_deduplicated_and_admin_requests_do_not_inflate_them(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 11)->startOfDay());
        $admin = $this->user();
        $this->getJson('/api/health')->assertOk();
        $this->assertDatabaseCount('site_visits', 0);
        $this->postJson('/api/visits')->assertOk();
        $this->getJson('/api/categories')->assertOk();
        $this->postJson('/api/visits')->assertOk();
        $this->withHeader('User-Agent', 'Second visitor')->postJson('/api/visits')->assertOk();
        $this->assertDatabaseCount('site_visits', 2);
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/dashboard/stats')->assertOk()->assertJsonPath('data.daily_visits', 2);
        $this->getJson('/api/admin/dashboard/stats')->assertOk();
        $this->assertDatabaseCount('site_visits', 2);
        $this->assertNotSame('127.0.0.1', DB::table('site_visits')->value('visitor_hash'));

        $this->travel(1)->days();
        $this->postJson('/api/visits')->assertOk();

        $this->getJson('/api/admin/dashboard/stats')->assertOk()->assertJsonPath('data.daily_visits', 1)
            ->assertJsonPath('data.growth_percentages.daily_visits', -50);
        $this->assertDatabaseCount('site_visits', 3);
    }

    public function test_dashboard_returns_real_totals_growth_activity_and_daily_trends(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 11)->startOfDay());
        $admin = $this->user();
        $this->user('seeker')->forceFill(['created_at' => '2026-10-05 00:00:00'])->save();
        $this->user('seeker');
        $this->user('seeker');
        $this->user('seeker')->forceFill(['is_verified' => false])->save();
        $company = Company::create(['user_id' => $this->user('employer')->id, 'name' => 'Visible company', 'verification_status' => 'verified', 'verified_at' => now()]);
        $frozen = Company::create(['user_id' => $this->user('employer')->id, 'name' => 'Frozen company', 'verification_status' => 'verified', 'verified_at' => now(), 'frozen_at' => now()]);
        Company::create(['user_id' => $this->user('employer')->id, 'name' => 'Pending']);
        $job = ['company_id' => $company->id, 'title' => 'Engineer', 'description' => 'Build', 'status' => 'active'];
        JobPost::create($job);
        JobPost::create(array_merge($job, ['expires_at' => today()->subDay()]));
        JobPost::create(array_merge($job, ['company_id' => $frozen->id]));
        JobPost::create(array_merge($job, ['moderated_at' => now()]));
        $this->actingAs($admin, 'sanctum')->postJson('/api/admin/companies/'.$company->id.'/quota', ['amount' => 3])->assertOk();
        $this->postJson('/api/visits')->assertOk();

        $this->getJson('/api/admin/dashboard/stats')->assertOk()->assertJsonPath('data.total_seekers', 3)
            ->assertJsonPath('data.verified_companies', 1)->assertJsonPath('data.active_jobs', 1)
            ->assertJsonPath('data.daily_visits', 1)->assertJsonPath('data.growth_percentages.total_seekers', 100)
            ->assertJsonPath('data.growth_percentages.verified_companies', null)
            ->assertJsonCount(30, 'data.trends')->assertJsonPath('data.trends.29.date', '2026-11-11')
            ->assertJsonPath('data.trends.29.jobs', 4)->assertJsonFragment(['action' => 'company.quota_added']);
        $export = $this->get('/api/admin/dashboard/export')->assertOk()->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $this->assertStringContainsString('total_seekers,3', $export->streamedContent());
    }

    public function test_dashboard_requires_a_verified_active_administrator(): void
    {
        $this->getJson('/api/admin/dashboard/stats')->assertUnauthorized();
        $this->actingAs($this->user('seeker'), 'sanctum')->getJson('/api/admin/dashboard/stats')->assertForbidden();
        $admin = $this->user();
        $admin->forceFill(['is_verified' => false])->save();
        $this->actingAs($admin, 'sanctum')->getJson('/api/admin/dashboard/stats')->assertForbidden();
        $admin->forceFill(['is_verified' => true, 'is_active' => false])->save();
        $this->getJson('/api/admin/dashboard/stats')->assertForbidden();
        $this->assertFalse(Gate::forUser($admin)->allows('admin.dashboard.view'));
    }

    public function test_reviewer_cannot_manage_employees_billing_plans_or_categories(): void
    {
        $this->actingAs($this->user('admin', 'reviewer'), 'sanctum');
        $this->getJson('/api/admin/employees')->assertForbidden();
        $this->postJson('/api/admin/employees', [])->assertForbidden();
        $this->getJson('/api/admin/billing/history')->assertForbidden();
        $this->getJson('/api/admin/subscriptions')->assertForbidden();
        $this->postJson('/api/admin/plans', [])->assertForbidden();
        $this->postJson('/api/admin/categories', [])->assertForbidden();
        $this->getJson('/api/admin/dashboard/stats')->assertOk();
        $this->assertDatabaseCount('admin_activities', 0);
    }
}
