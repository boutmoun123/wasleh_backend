<?php

namespace Tests\Feature;

use App\Events\JobPublished;
use App\Listeners\NotifyMatchingSeekers;
use App\Models\Company;
use App\Models\JobPost;
use App\Models\JobSeekerProfile;
use App\Models\User;
use App\Notifications\WaslaAlert;
use App\Services\JobAlerts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use RuntimeException;
use Tests\TestCase;

class NotificationReliabilityTest extends TestCase
{
    use RefreshDatabase;

    private function job(): JobPost
    {
        $owner = User::factory()->create(['role' => 'employer', 'is_verified' => true]);
        $company = Company::create(['user_id' => $owner->id, 'name' => 'Example company',
            'verification_status' => 'verified', 'verified_at' => now()]);

        return JobPost::create(['company_id' => $company->id, 'title' => 'Developer', 'description' => 'Build products',
            'skills_required' => ['PHP'], 'status' => 'active', 'published_at' => now(), 'expires_at' => today()->addDay()]);
    }

    private function seeker(): User
    {
        $user = User::factory()->create(['role' => 'seeker', 'is_verified' => true]);
        JobSeekerProfile::create(['user_id' => $user->id, 'skills' => [['name' => 'PHP']], 'preferences' => ['alerts' => true]]);

        return $user;
    }

    public function test_retried_matching_job_event_notifies_an_eligible_seeker_only_once(): void
    {
        Notification::fake();
        $job = $this->job();
        $seeker = $this->seeker();
        $listener = $this->app->make(NotifyMatchingSeekers::class);

        $listener->handle(new JobPublished($job->id));
        $listener->handle(new JobPublished($job->id));

        Notification::assertSentToTimes($seeker, WaslaAlert::class, 1);
        $this->assertDatabaseCount('job_notification_receipts', 1);
    }

    public function test_queued_matching_events_skip_disabled_seekers_and_hidden_jobs(): void
    {
        Notification::fake();
        $job = $this->job();
        $disabled = $this->seeker();
        $disabled->forceFill(['is_active' => false])->save();
        $eligible = $this->seeker();
        $listener = $this->app->make(NotifyMatchingSeekers::class);
        $job->company->update(['frozen_at' => now()]);

        $listener->handle(new JobPublished($job->id));
        $job->company->update(['frozen_at' => null, 'verification_status' => 'rejected', 'verified_at' => null]);
        $listener->handle(new JobPublished($job->id));
        Notification::assertNothingSent();

        $job->company->update(['verification_status' => 'verified', 'verified_at' => now()]);
        $listener->handle(new JobPublished($job->id));
        Notification::assertNotSentTo($disabled, WaslaAlert::class);
        Notification::assertSentToTimes($eligible, WaslaAlert::class, 1);
        $job->delete();
        $listener->handle(new JobPublished($job->id));
        Notification::assertSentToTimes($eligible, WaslaAlert::class, 1);
    }

    public function test_expiry_command_deduplicates_retries_but_not_a_new_closing_date(): void
    {
        Notification::fake();
        $this->freezeTime();
        $job = $this->job();
        $owner = $job->company->user;

        $this->artisan('wasla:notify-expiring-jobs', ['--no-interaction' => true])->expectsOutput('Notified 1 employers.')->assertSuccessful();
        $this->artisan('wasla:notify-expiring-jobs', ['--no-interaction' => true])->expectsOutput('Notified 0 employers.')->assertSuccessful();
        Notification::assertSentToTimes($owner, WaslaAlert::class, 1);

        $job->update(['expires_at' => today()->addDays(3)]);
        $this->travel(2)->days();
        $this->artisan('wasla:notify-expiring-jobs', ['--no-interaction' => true])->expectsOutput('Notified 1 employers.')->assertSuccessful();
        Notification::assertSentToTimes($owner, WaslaAlert::class, 2);
        $this->assertDatabaseCount('job_notification_receipts', 2);
    }

    public function test_expiry_notifications_skip_disabled_owners_and_frozen_companies(): void
    {
        Notification::fake();
        $disabledJob = $this->job();
        $disabledJob->company->user->forceFill(['is_active' => false])->save();
        $frozenJob = $this->job();
        $frozenJob->company->update(['frozen_at' => now()]);

        $this->artisan('wasla:notify-expiring-jobs', ['--no-interaction' => true])->expectsOutput('Notified 0 employers.')->assertSuccessful();

        Notification::assertNothingSent();
        $this->assertDatabaseCount('job_notification_receipts', 0);
    }

    public function test_a_failed_notification_does_not_consume_its_delivery_receipt(): void
    {
        $job = $this->job();
        $seeker = $this->seeker();
        Notification::shouldReceive('send')->once()->andThrow(new RuntimeException('Simulated delivery failure.'));
        $alerts = $this->app->make(JobAlerts::class);
        try {
            $alerts->send($job->id, $seeker->id, 'matching_job');
            $this->fail('The simulated delivery must fail.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Simulated delivery failure.', $exception->getMessage());
        }
        $this->assertDatabaseCount('job_notification_receipts', 0);

        Notification::fake();
        $this->assertTrue($alerts->send($job->id, $seeker->id, 'matching_job'));
        Notification::assertSentToTimes($seeker, WaslaAlert::class, 1);
    }
}
