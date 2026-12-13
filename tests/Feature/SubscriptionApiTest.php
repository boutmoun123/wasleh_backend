<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\JobPost;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SubscriptionApiTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        $user = User::factory()->create();
        $user->forceFill(['role' => $role, 'is_verified' => true])->save();

        return $user;
    }

    private function company(User $employer): Company
    {
        return Company::create(['user_id' => $employer->id, 'name' => 'Company', 'verification_status' => 'verified', 'verified_at' => now()]);
    }

    /** @return array<string, mixed> */
    private function plan(): array
    {
        return ['name' => 'Test plan', 'price_minor' => 1000, 'currency' => 'USD', 'duration_days' => 30, 'post_quota' => 2, 'is_active' => true];
    }

    public function test_manual_approval_grants_a_snapshot_quota_once_and_it_expires(): void
    {
        $this->freezeTime();
        $admin = $this->user('admin');
        $employer = $this->user('employer');
        $company = $this->company($employer);
        $planId = $this->actingAs($admin, 'sanctum')->postJson('/api/admin/plans', $this->plan())->assertCreated()->json('data.id');
        $id = $this->actingAs($employer, 'sanctum')->postJson('/api/employer/subscriptions', ['plan_id' => $planId])
            ->assertCreated()->assertJsonPath('data.status', 'pending')->json('data.id');
        $this->postJson('/api/employer/subscriptions', ['plan_id' => $planId])->assertConflict();
        $this->getJson('/api/employer/company')->assertJsonPath('data.available_posts', 0);
        $this->actingAs($admin, 'sanctum')->putJson('/api/admin/plans/'.$planId, array_merge($this->plan(), ['post_quota' => 20]))->assertOk();
        $this->patchJson('/api/admin/subscriptions/'.$id, ['status' => 'active'])->assertOk()->assertJsonPath('data.remaining_posts', 2);
        $this->patchJson('/api/admin/subscriptions/'.$id, ['status' => 'active'])->assertOk()->assertJsonPath('data.remaining_posts', 2);

        $job = JobPost::create(['company_id' => $company->id, 'title' => 'Developer', 'description' => 'Build', 'skills_required' => ['PHP']]);
        $this->actingAs($employer, 'sanctum')->postJson('/api/employer/jobs/'.$job->id.'/publish')->assertOk();
        $this->assertDatabaseHas('subscriptions', ['id' => $id, 'remaining_posts' => 1]);
        $this->postJson('/api/employer/jobs/'.$job->id.'/publish')->assertOk();
        $this->assertDatabaseHas('subscriptions', ['id' => $id, 'remaining_posts' => 1]);
        $this->getJson('/api/employer/company')->assertJsonPath('data.available_posts', 1);

        $this->travel(31)->days();
        $this->getJson('/api/employer/subscriptions')->assertJsonPath('data.data.0.status', 'expired');
        $this->getJson('/api/employer/company')->assertJsonPath('data.available_posts', 0);
        $secondJob = JobPost::create(['company_id' => $company->id, 'title' => 'Developer', 'description' => 'Build']);
        $this->postJson('/api/employer/jobs/'.$secondJob->id.'/publish')->assertUnprocessable();
        $this->assertDatabaseHas('job_posts', ['id' => $secondJob->id, 'status' => 'draft']);
    }

    public function test_subscription_requests_are_private_and_only_admin_can_approve(): void
    {
        $admin = $this->user('admin');
        $owner = $this->user('employer');
        $other = $this->user('employer');
        $this->company($owner);
        $this->company($other);
        $plan = $this->actingAs($admin, 'sanctum')->postJson('/api/admin/plans', $this->plan())->assertCreated()->json('data.id');
        $id = $this->actingAs($owner, 'sanctum')->postJson('/api/employer/subscriptions', ['plan_id' => $plan])->assertCreated()->json('data.id');
        $this->actingAs($other, 'sanctum')->getJson('/api/employer/subscriptions')->assertOk()->assertJsonCount(0, 'data.data');
        $this->deleteJson('/api/employer/subscriptions/'.$id)->assertNotFound();
        $this->patchJson('/api/admin/subscriptions/'.$id, ['status' => 'active'])->assertForbidden();
        $this->actingAs($owner, 'sanctum')->deleteJson('/api/employer/subscriptions/'.$id)->assertOk();
        $this->assertDatabaseHas('subscriptions', ['id' => $id, 'status' => 'cancelled']);
        $this->actingAs($admin, 'sanctum')->patchJson('/api/admin/subscriptions/'.$id, ['status' => 'active'])->assertConflict();
    }

    public function test_inactive_plans_and_unverified_companies_cannot_create_requests(): void
    {
        $admin = $this->user('admin');
        $plan = $this->actingAs($admin, 'sanctum')->postJson('/api/admin/plans', array_merge($this->plan(), ['is_active' => false]))->assertCreated()->json('data.id');
        $employer = $this->user('employer');
        $company = $this->company($employer);
        $this->actingAs($employer, 'sanctum')->postJson('/api/employer/subscriptions', ['plan_id' => $plan])->assertUnprocessable();
        $this->getJson('/api/plans')->assertOk()->assertJsonCount(0, 'data');
        $company->update(['verification_status' => 'pending', 'verified_at' => null]);
        $this->actingAs($employer->fresh(), 'sanctum')->postJson('/api/employer/subscriptions', ['plan_id' => $plan])->assertForbidden();
        $this->assertDatabaseCount('subscriptions', 0);
    }

    public function test_plan_creation_validates_amounts_and_requires_admin_role(): void
    {
        $this->postJson('/api/admin/plans', $this->plan())->assertUnauthorized();
        $this->actingAs($this->user('seeker'), 'sanctum')->postJson('/api/admin/plans', $this->plan())->assertForbidden();
        $this->actingAs($this->user('admin'), 'sanctum')->postJson('/api/admin/plans', array_merge($this->plan(), ['price_minor' => -1, 'duration_days' => 0]))
            ->assertUnprocessable()->assertJsonValidationErrors(['price_minor', 'duration_days']);
        $this->assertDatabaseCount('plans', 0);
    }
}
