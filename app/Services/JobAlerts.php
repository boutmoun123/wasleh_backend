<?php

namespace App\Services;

use App\Models\Company;
use App\Models\JobPost;
use App\Models\User;
use App\Notifications\WaslaAlert;
use Illuminate\Support\Facades\DB;

class JobAlerts
{
    public function send(int $jobId, int $recipientId, string $kind): bool
    {
        if (config('features.job_alerts') !== true) {
            return false;
        }

        $job = JobPost::find($jobId);
        if (! $job) {
            return false;
        }

        return DB::transaction(function () use ($job, $recipientId, $kind): bool {
            $company = Company::whereKey($job->company_id)->lockForUpdate()->first();
            $job = JobPost::whereKey($job->id)->lockForUpdate()->first();
            $recipient = User::whereKey($recipientId)->where('is_active', true)->where('is_verified', true)->first();
            if (! $company || ! $job || ! $recipient || ! JobPost::visible()->whereKey($job->id)->exists()) {
                return false;
            }
            if ($kind === 'job_deadline' && ($recipient->id !== $company->user_id || ! $job->expires_at?->isTomorrow())) {
                return false;
            }
            if ($kind === 'matching_job' && $recipient->role !== 'seeker') {
                return false;
            }
            $message = match ($kind) {
                'job_deadline' => 'Job closes tomorrow: '.$job->title,
                'matching_job' => 'New matching job: '.$job->title,
            };
            $date = $kind === 'job_deadline' ? $job->expires_at : ($job->published_at ?? $job->created_at);
            $inserted = DB::table('job_notification_receipts')->insertOrIgnore([
                'job_post_id' => $job->id, 'user_id' => $recipient->id, 'kind' => $kind,
                'occurs_on' => $date->toDateString(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            if (! $inserted) {
                return false;
            }
            $recipient->notify(new WaslaAlert($message, $kind, $job->id));

            return true;
        }, 3);
    }
}
