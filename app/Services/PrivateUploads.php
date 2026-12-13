<?php

namespace App\Services;

use App\Models\Company;
use App\Models\CompanyDocument;
use App\Models\JobSeekerProfile;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class PrivateUploads
{
    /** @param callable(array&): mixed $operation */
    public function write(callable $operation): mixed
    {
        $staged = [];
        try {
            return DB::transaction(function () use ($operation, &$staged): mixed {
                return $operation($staged);
            });
        } catch (Throwable $exception) {
            foreach ($staged as $file) {
                $this->delete($file['disk'], $file['path']);
            }

            throw $exception;
        }
    }

    /** @return array{disk: string, path: string, name: string, mime: string, size: int} */
    public function store(UploadedFile $upload, string $directory, array &$staged): array
    {
        $disk = config('wasla.private_disk');
        abort_if($disk === 'public', 503, 'Private upload storage is unavailable.');
        $name = $upload->hashName();
        $path = $directory.'/'.$name;
        $staged[] = ['disk' => $disk, 'path' => $path];
        abort_unless($upload->storeAs($directory, $name, $disk) === $path, 503, 'Unable to store the uploaded file.');

        return [
            'disk' => $disk, 'path' => $path,
            'name' => $upload->getClientOriginalName(),
            'mime' => $upload->getMimeType() ?: 'application/octet-stream',
            'size' => $upload->getSize(),
        ];
    }

    /** @param list<UploadedFile> $uploads
     * @param  list<array<string, mixed>>  $replaced
     */
    public function checkProfileQuota(JobSeekerProfile $profile, array $uploads, array $replaced = []): void
    {
        $incoming = array_sum(array_map(fn (UploadedFile $upload): int => $upload->getSize(), $uploads));
        if ($incoming === 0) {
            return;
        }
        $usage = (int) $this->pendingProfileFiles()->where('user_id', $profile->user_id)->sum('size');
        foreach (array_unique($this->profileFiles($profile), SORT_REGULAR) as $file) {
            if (! in_array($file, $replaced, true) || ! $this->managedProfilePath($profile->user_id, $file['path'])) {
                $usage += $this->size($file);
            }
        }
        abort_if($usage + $incoming > config('wasla.seeker_upload_bytes'), 422, 'Profile storage quota exceeded.');
    }

    public function checkCompanyQuota(Company $company, UploadedFile $upload): void
    {
        $documents = $company->documents()->whereNull('file_retired_at');
        abort_if($documents->count() >= config('wasla.company_upload_count')
            || $documents->sum('size') + $upload->getSize() > config('wasla.company_upload_bytes'),
            422, 'Company document storage quota exceeded.');
    }

    /** @return array{disk: string, path: string|null, size: int|null} */
    public function profileFile(JobSeekerProfile $profile, string $type): array
    {
        return [
            'disk' => $profile->{"{$type}_disk"} ?? config('wasla.private_disk'),
            'path' => $profile->{"{$type}_path"},
            'size' => $profile->{"{$type}_size"},
        ];
    }

    /** @param list<array<string, mixed>> $files */
    public function retireProfileFiles(int $userId, array $files): void
    {
        foreach ($files as $file) {
            if (! $this->managedProfilePath($userId, $file['path'] ?? null)) {
                continue;
            }
            $id = DB::table('private_upload_retirements')->insertGetId([
                'user_id' => $userId, 'disk' => $file['disk'], 'path' => $file['path'],
                'size' => $this->size($file), 'purge_after' => now(),
            ]);
            DB::afterCommit(fn () => $this->attemptProfilePurge($id));
        }
    }

    public function pendingProfileFiles(): Builder
    {
        return DB::table('private_upload_retirements')->whereNull('purged_at');
    }

    public function attemptProfilePurge(int $id): bool
    {
        try {
            return DB::transaction(function () use ($id): bool {
                $candidate = $this->pendingProfileFiles()->find($id);
                if (! $candidate) {
                    return false;
                }
                $profile = JobSeekerProfile::where('user_id', $candidate->user_id)->lockForUpdate()->first();
                $candidate = $this->pendingProfileFiles()->where('purge_after', '<=', now())->lockForUpdate()->find($id);
                if (! $candidate || ! $this->managedProfilePath($candidate->user_id, $candidate->path)) {
                    return false;
                }
                foreach ($profile ? $this->profileFiles($profile) : [] as $file) {
                    if ($file['disk'] === $candidate->disk && $file['path'] === $candidate->path) {
                        return false;
                    }
                }
                if (! $this->delete($candidate->disk, $candidate->path)) {
                    return false;
                }
                DB::table('private_upload_retirements')->where('id', $id)->update(['purged_at' => now()]);

                return true;
            });
        } catch (Throwable $exception) {
            Log::warning('WASLA profile upload cleanup deferred', ['retirement_id' => $id, 'exception' => $exception::class]);

            return false;
        }
    }

    public function attemptCompanyPurge(CompanyDocument $candidate): bool
    {
        return DB::transaction(function () use ($candidate): bool {
            $company = Company::whereKey($candidate->company_id)->lockForUpdate()->first();
            $document = $company?->documents()->whereNull('file_retired_at')
                ->whereIn('review_status', ['superseded', 'rejected'])
                ->where('retirement_eligible_at', '<=', now())->lockForUpdate()->find($candidate->id);
            if (! $document || ! $this->managedPath('wasla/companies/'.$company->id.'/', $document->path)
                || $company->documents()->where('id', '!=', $document->id)->whereNull('file_retired_at')
                    ->where('disk', $document->disk)->where('path', $document->path)->exists()
                || ! $this->delete($document->disk, $document->path)) {
                return false;
            }
            $document->update(['file_retired_at' => now()]);

            return true;
        });
    }

    /** @return list<array<string, mixed>> */
    private function profileFiles(JobSeekerProfile $profile): array
    {
        $files = [$this->profileFile($profile, 'cv'), $this->profileFile($profile, 'avatar')];
        foreach (['portfolio', 'certificates'] as $section) {
            foreach ($profile->$section ?? [] as $entry) {
                foreach ($entry['files'] ?? [] as $file) {
                    $files[] = $file;
                }
            }
        }

        return array_values(array_filter($files, fn (array $file): bool => isset($file['disk'], $file['path'])));
    }

    /** @param array<string, mixed> $file */
    private function size(array $file): int
    {
        if (isset($file['size'])) {
            return (int) $file['size'];
        }
        $disk = Storage::disk($file['disk']);

        return $disk->exists($file['path']) ? $disk->size($file['path']) : 0;
    }

    private function managedProfilePath(int $userId, ?string $path): bool
    {
        return $path !== null && collect([
            "wasla/cv/$userId/", "wasla/avatars/$userId/",
            "wasla/profile/$userId/portfolio/", "wasla/profile/$userId/certificates/",
        ])->contains(fn (string $prefix): bool => $this->managedPath($prefix, $path));
    }

    private function managedPath(string $prefix, string $path): bool
    {
        return str_starts_with($path, $prefix)
            && preg_match('/\A[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9]+)?\z/', substr($path, strlen($prefix))) === 1;
    }

    private function delete(string $disk, string $path): bool
    {
        try {
            if (Storage::disk($disk)->delete($path)) {
                return true;
            }
        } catch (Throwable $exception) {
            Log::warning('WASLA private upload delete failed', ['exception' => $exception::class]);

            return false;
        }
        Log::warning('WASLA private upload delete did not complete');

        return false;
    }
}
