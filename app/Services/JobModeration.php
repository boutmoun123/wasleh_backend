<?php

namespace App\Services;

use App\Models\Company;
use App\Models\JobPost;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class JobModeration
{
    public function __construct(private AdminAudit $audit) {}

    public function block(User $actor, JobPost $job, string $reason, bool $remove = false): void
    {
        DB::transaction(function () use ($actor, $job, $reason, $remove): void {
            Company::whereKey($job->company_id)->lockForUpdate()->firstOrFail();
            $job = JobPost::whereKey($job->id)->lockForUpdate()->firstOrFail();
            $job->update([
                'status' => $remove ? 'removed' : 'blocked', 'moderated_at' => now(),
                'moderated_by' => $actor->id, 'moderation_reason' => $reason,
            ]);
            $this->audit->record($actor, $remove ? 'job.removed' : 'job.blocked', 'تم حظر إعلان '.$job->title, ['job_id' => $job->id, 'reason' => $reason]);
        }, 3);
    }
}
