<?php

namespace App\Services;

use App\Models\JobSeekerProfile;
use App\Models\ProfileEntry;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class ProfileEntries
{
    public function __construct(private PrivateUploads $uploads) {}

    public function owned(User $user, bool $lock = false): JobSeekerProfile
    {
        $profile = $lock
            ? $user->seekerProfile()->lockForUpdate()->firstOrFail()
            : $user->seekerProfile()->firstOrCreate();
        Gate::forUser($user)->authorize('manage', $profile);
        abort_unless($profile->sections_migrated_at, 503, 'Profile migration pending.');

        return $profile;
    }

    public function find(JobSeekerProfile $profile, string $section, string $id): ProfileEntry
    {
        $entry = $profile->entries($section)->where('entry_id', $id)->firstOrFail();
        abort_unless($entry->entry_id === $id, 404);

        return $entry;
    }

    /** @param array<string,mixed> $data */
    public function save(User $user, string $section, ?string $entryId, array $data): ProfileEntry
    {
        $data = $this->withLegacyFields($section, $data);
        $this->owned($user);

        return $this->uploads->write(function (array &$staged) use ($user, $section, $entryId, $data): ProfileEntry {
            $profile = $this->owned($user, true);
            $entries = $profile->entries($section);
            if ($entryId === null) {
                abort_if($entries->count() >= 100, 422, 'Maximum entries reached.');
                $record = $entries->make();
                $record->entry_id = (string) Str::uuid();
                $record->sort_order = ($entries->max('sort_order') ?? -1) + 1;
            } else {
                $record = $this->find($profile, $section, $entryId);
            }
            $removedFiles = [];
            if (in_array($section, ['portfolio', 'certificates'], true)) {
                [$data['files'], $removedFiles] = $this->attachments($profile, $record, $data, $staged);
            }
            if ($section === 'experience' && $record->exists) {
                $data['achievements'] = $record->achievements;
            }
            $record->setFields($data);
            $record->save();
            $profile->touch();
            $this->uploads->retireProfileFiles($profile->user_id, $removedFiles);

            return $record;
        });
    }

    public function delete(User $user, string $section, string $id): void
    {
        DB::transaction(function () use ($user, $section, $id): void {
            $profile = $this->owned($user, true);
            $record = $this->find($profile, $section, $id);
            $record->delete();
            $profile->touch();
            $this->uploads->retireProfileFiles($profile->user_id, $record->files ?? []);
        });
    }

    /**
     * The old API submits a complete list without IDs. Reuse matching entries even if reordered.
     *
     * @param  list<string|array<string,mixed>>  $items
     */
    public function replace(User $user, string $section, array $items): void
    {
        $this->owned($user);
        DB::transaction(function () use ($user, $section, $items): void {
            $profile = $this->owned($user, true);
            $entries = $profile->entries($section);
            $remaining = $entries->get();
            foreach (array_values($items) as $order => $item) {
                $fields = is_string($item) ? ['name' => $item] : $item;
                $candidate = $entries->make();
                $candidate->setFields($fields);
                $values = array_intersect_key($candidate->data(), $fields);
                $match = $remaining->search(fn (ProfileEntry $entry): bool => array_intersect_key($entry->data(), $fields) === $values);
                if ($match === false) {
                    $entry = $candidate;
                    $entry->entry_id = (string) Str::uuid();
                } else {
                    $entry = $remaining->pull($match);
                }
                $entry->sort_order = $order;
                $entry->save();
            }
            foreach ($remaining as $obsolete) {
                $obsolete->delete();
            }
            $profile->touch();
        });
    }

    /**
     * @param  array<string,mixed>  $data
     * @return array<string,mixed>
     */
    private function withLegacyFields(string $section, array $data): array
    {
        if ($section === 'experience') {
            $end = ($data['isCurrent'] ?? false) ? today() : Carbon::parse($data['to']);
            $data = array_merge($data, [
                'title' => $data['titleAr'], 'company' => $data['companyAr'] ?? null,
                'description' => $data['descAr'] ?? null,
                'start_date' => $data['from'], 'end_date' => ($data['isCurrent'] ?? false) ? null : $data['to'],
                'years' => round(Carbon::parse($data['from'])->diffInDays($end) / 365.25, 2),
            ]);
            if ($data['isCurrent'] ?? false) {
                $data['to'] = null;
            }
        }
        if ($section === 'education') {
            $data = array_merge($data, ['degree' => $data['degreeAr'], 'institution' => $data['instAr'],
                'field' => $data['majorAr'] ?? null, 'year' => ($data['isCurrent'] ?? false) ? null : $data['to']]);
            if ($data['isCurrent'] ?? false) {
                $data['to'] = null;
            }
        }

        return $data;
    }

    /**
     * @param  array<string,mixed>  $data
     * @param  list<array{disk:string,path:string}>  $staged
     * @return array{list<array<string,mixed>>,list<array<string,mixed>>}
     */
    private function attachments(JobSeekerProfile $profile, ProfileEntry $record, array $data, array &$staged): array
    {
        $section = $record::SECTION;
        $files = $record->files ?? [];
        $removeIds = $data['removeFiles'] ?? [];
        foreach ($removeIds as $removeId) {
            abort_unless(collect($files)->containsStrict('id', $removeId), 422, 'Unknown attachment.');
        }
        $removedFiles = array_values(array_filter($files, fn (array $file): bool => in_array($file['id'], $removeIds, true)));
        $files = array_values(array_filter($files, fn (array $file): bool => ! in_array($file['id'], $removeIds, true)));
        $incoming = $section === 'portfolio' ? ($data['media'] ?? []) : [];
        if ($section === 'certificates' && isset($data['certificateFile'])) {
            $incoming = [$data['certificateFile']];
            $removedFiles = array_merge($removedFiles, $files);
            $files = [];
        }
        abort_if(count($files) + count($incoming) > 10, 422, 'Maximum ten attachments.');
        $this->uploads->checkProfileQuota($profile, array_values($incoming), $removedFiles);
        foreach ($incoming as $upload) {
            $file = $this->uploads->store($upload, 'wasla/profile/'.$profile->user_id.'/'.$section, $staged);
            $files[] = ['id' => (string) Str::uuid(), ...$file];
        }

        return [$files, $removedFiles];
    }
}
