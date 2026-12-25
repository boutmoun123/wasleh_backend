<?php

namespace App\Listeners;

use App\Events\JobPublished;
use App\Models\JobPost;
use App\Models\JobSeekerProfile;
use App\Services\JobAlerts;
use App\Services\MatchEngine;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Collection;

class NotifyMatchingSeekers implements ShouldQueue
{
    public int $tries = 3;

    public int $timeout = 120;

    public array $backoff = [10, 30, 60];

    public function __construct(private MatchEngine $engine, private JobAlerts $alerts) {}

    public function shouldQueue(JobPublished $event): bool
    {
        return config('features.job_alerts') === true;
    }

    public function handle(JobPublished $event): void
    {
        if (! $this->shouldQueue($event)) {
            return;
        }

        $job = JobPost::visible()->find($event->jobId);
        if (! $job) {
            return;
        }
        JobSeekerProfile::with(['user', 'skillEntries', 'experienceEntries'])->chunkById(100, function (Collection $profiles) use ($job): void {
            foreach ($profiles as $profile) {
                if (! $profile->user?->is_verified || ! $profile->user->is_active || $profile->user->role !== 'seeker') {
                    continue;
                }
                $preferences = $profile->preferences ?? [];
                if (! ($preferences['alerts'] ?? false)) {
                    continue;
                }
                if (! empty($preferences['city']) && ! empty($job->city) && mb_strtolower(trim($preferences['city'])) !== mb_strtolower(trim($job->city))) {
                    continue;
                }
                if (($this->engine->evaluate($profile, $job)['score'] ?? 0) < 50) {
                    continue;
                }
                $this->alerts->send($job->id, $profile->user->id, 'matching_job');
            }
        });
    }
}
