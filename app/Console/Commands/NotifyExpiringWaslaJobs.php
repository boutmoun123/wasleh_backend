<?php

namespace App\Console\Commands;

use App\Models\JobPost;
use App\Services\JobAlerts;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;

class NotifyExpiringWaslaJobs extends Command
{
    protected $signature = 'wasla:notify-expiring-jobs';

    protected $description = 'Notify employers whose job closing date is tomorrow.';

    public function handle(JobAlerts $alerts): int
    {
        if (config('features.job_alerts') !== true) {
            $this->info('Job alerts are disabled.');

            return self::SUCCESS;
        }

        $sent = 0;
        JobPost::visible()->with('company')->whereDate('expires_at', today()->addDay())
            ->chunkById(100, function (Collection $jobs) use (&$sent, $alerts): void {
                foreach ($jobs as $job) {
                    if ($job->company && $alerts->send($job->id, $job->company->user_id, 'job_deadline')) {
                        $sent++;
                    }
                }
            });
        $this->info('Notified '.$sent.' employers.');

        return self::SUCCESS;
    }
}
