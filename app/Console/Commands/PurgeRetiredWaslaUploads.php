<?php

namespace App\Console\Commands;

use App\Models\CompanyDocument;
use App\Services\PrivateUploads;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('wasla:purge-retired-uploads {--apply : Apply eligible storage cleanup}')]
#[Description('Inspect or purge retired WASLA uploads while retaining document review records')]
class PurgeRetiredWaslaUploads extends Command
{
    public function handle(PrivateUploads $uploads): int
    {
        $profileFiles = $uploads->pendingProfileFiles()->where('purge_after', '<=', now());
        $companyDocuments = CompanyDocument::whereNull('file_retired_at')
            ->whereIn('review_status', ['superseded', 'rejected'])
            ->where('retirement_eligible_at', '<=', now());

        if (! $this->option('apply')) {
            $this->info(sprintf('%d profile files and %d company documents are due for review.',
                $profileFiles->count(), $companyDocuments->count()));

            return self::SUCCESS;
        }

        $removed = 0;
        foreach ($profileFiles->lazyById() as $file) {
            $removed += (int) $uploads->attemptProfilePurge($file->id);
        }
        if (config('wasla.purge_retired_uploads')) {
            foreach ($companyDocuments->lazyById() as $document) {
                $removed += (int) $uploads->attemptCompanyPurge($document);
            }
        }
        $this->info(sprintf('%d retired files purged.', $removed));

        return self::SUCCESS;
    }
}
