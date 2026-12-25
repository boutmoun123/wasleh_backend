<?php

namespace App\Console\Commands;

use App\Models\JobSeekerProfile;
use App\Models\ProfileEntry;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;
use UnexpectedValueException;

class MigrateProfileSections extends Command
{
    protected $signature = 'wasla:profile-sections {--apply : Import pending profiles} {--verify : Compare all rows with frozen legacy data before reopening traffic}';

    protected $description = 'Check legacy profile data or backfill and verify it under a write freeze';

    private string $section = '';

    public function handle(): int
    {
        if ($this->option('apply') && $this->option('verify')) {
            return self::INVALID;
        }
        $failed = $checked = 0;
        $totals = array_fill_keys(array_keys(JobSeekerProfile::SECTIONS), 0);
        $query = JobSeekerProfile::query()->select('id');
        if (! $this->option('verify')) {
            $query->whereNull('sections_migrated_at');
        }
        foreach ($query->lazyById(100) as $profile) {
            $this->section = 'profile';
            try {
                $counts = DB::transaction(fn (): array => $this->process($profile->id));
                foreach ($counts as $section => $count) {
                    $totals[$section] += $count;
                }
                $checked++;
            } catch (Throwable $error) {
                $failed++;
                $this->error("Profile {$profile->id}, {$this->section}: ".$error::class);
            }
        }
        $this->info("Profiles checked=$checked failed=$failed");
        foreach ($totals as $section => $count) {
            $this->line("$section=$count");
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return array<string,int> */
    private function process(int $id): array
    {
        $profile = JobSeekerProfile::lockForUpdate()->findOrFail($id);
        $verify = $this->option('verify');
        if ($verify && ! $profile->sections_migrated_at) {
            throw new UnexpectedValueException;
        }
        if (! $verify && $profile->sections_migrated_at) {
            return [];
        }

        $counts = [];
        foreach (array_keys(JobSeekerProfile::SECTIONS) as $section) {
            $this->section = $section;
            $entries = $profile->entries($section);
            $items = $this->source($profile, $section);
            $counts[$section] = count($items);
            if (! $verify && $entries->exists()) {
                throw new UnexpectedValueException;
            }
            $expected = [];
            $ids = [];
            foreach ($items as $order => $item) {
                $entry = $entries->make();
                $this->populate($profile, $entry, $item, $order);
                if (isset($ids[strtolower($entry->entry_id)])) {
                    throw new UnexpectedValueException;
                }
                $ids[strtolower($entry->entry_id)] = true;
                if ($this->option('apply')) {
                    $entry->timestamps = false;
                    $entry->save();
                    $entry->timestamps = true;
                }
                $expected[] = $entry;
            }
            if ($verify || $this->option('apply')) {
                $stored = $entries->get();
                if ($stored->count() !== count($expected)) {
                    throw new UnexpectedValueException;
                }
                foreach ($expected as $order => $entry) {
                    $row = $stored[$order];
                    if ($verify && ! isset($items[$order]['id'])) {
                        if (! Str::isUuid($row->entry_id)) {
                            throw new UnexpectedValueException;
                        }
                        $entry->entry_id = $row->entry_id;
                    }
                    if ($row->sort_order !== $order || $this->canonical($row->data()) !== $this->canonical($entry->data())
                        || $row->created_at != $entry->created_at || $row->updated_at != $entry->updated_at) {
                        throw new UnexpectedValueException;
                    }
                }
            }
        }
        if ($this->option('apply')) {
            DB::table('job_seeker_profiles')->where('id', $id)->update(['sections_migrated_at' => now()]);
        }

        return $counts;
    }

    /** @param array<array-key,mixed> $data
     * @return array<array-key,mixed>
     */
    private function canonical(array $data): array
    {
        if (! array_is_list($data)) {
            ksort($data);
        }

        return array_map(fn (mixed $value): mixed => is_array($value) ? $this->canonical($value) : $value, $data);
    }

    /** @return list<array<string,mixed>> */
    private function source(JobSeekerProfile $profile, string $section): array
    {
        $raw = $profile->getRawOriginal($section);
        if ($raw === null || trim($raw) === '') {
            return [];
        }
        $items = json_decode($raw, true, 512, JSON_THROW_ON_ERROR) ?? [];
        if (! is_array($items) || ! array_is_list($items)) {
            throw new UnexpectedValueException;
        }
        foreach ($items as $index => $item) {
            if (is_string($item) && in_array($section, ['skills', 'languages'], true)) {
                $items[$index] = ['name' => $item];
            } elseif (! is_array($item) || ! $item) {
                throw new UnexpectedValueException;
            }
        }

        return $items;
    }

    /** @param array<string,mixed> $item */
    private function populate(JobSeekerProfile $profile, ProfileEntry $entry, array $item, int $order): void
    {
        if (($item['files'] ?? []) === [] && ! in_array('files', $entry::FIELDS, true)) {
            unset($item['files']);
        }
        if (array_diff(array_keys($item), [...$entry::FIELDS, 'id', 'created_at', 'updated_at'])) {
            throw new UnexpectedValueException;
        }
        $id = $item['id'] ?? (string) Str::uuid();
        if (! (is_string($id) || is_int($id)) || ! preg_match('/\A[a-zA-Z0-9_-]{1,100}\z/', (string) $id)) {
            throw new UnexpectedValueException;
        }
        $label = match ($entry::SECTION) {
            'experience' => $item['title'] ?? $item['titleAr'] ?? $item['titleEn'] ?? null,
            'education' => $item['degree'] ?? $item['degreeAr'] ?? $item['degreeEn'] ?? null,
            'portfolio', 'certificates' => $item['title'] ?? null,
            default => $item['name'] ?? null,
        };
        if (! is_string($label) || blank($label)) {
            throw new UnexpectedValueException;
        }
        $rules = [
            'created_at' => ['nullable', 'date'], 'updated_at' => ['nullable', 'date'],
        ];
        foreach ($entry::FIELDS as $key) {
            $rules[$key] = match ($key) {
                'files' => ['nullable', 'array', 'list'],
                'achievements' => ['nullable', 'array'],
                'isCurrent' => ['nullable', 'boolean'],
                'years' => ['nullable', 'numeric', 'min:0'],
                'year' => ['nullable', 'integer', 'digits:4'],
                'from', 'to', 'date' => $entry::SECTION === 'education' ? ['nullable', 'integer', 'digits:4'] : ['nullable', 'date_format:Y-m-d'],
                'start_date', 'end_date' => ['nullable', 'string', 'max:10'],
                'name', 'level' => ['nullable', 'string', $entry::SECTION === 'references' ? 'max:255' : 'max:100'],
                'phone' => ['nullable', 'string', 'max:30'],
                'url' => ['nullable', 'string', 'max:2048'],
                'description', 'descAr', 'descEn' => ['nullable', 'string', 'max:16383'],
                default => ['nullable', 'string', 'max:255'],
            };
        }
        $prefix = preg_quote("wasla/profile/{$profile->user_id}/".$entry::SECTION.'/', '~');
        validator($item, $rules + [
            'achievements.*' => ['string'],
            'files.*' => ['array'],
            'files.*.id' => ['required', 'string', 'distinct', 'regex:/\A[a-zA-Z0-9_-]{1,100}\z/'],
            'files.*.name' => ['required', 'string'],
            'files.*.disk' => ['required', 'string', Rule::in([config('wasla.private_disk')])],
            'files.*.path' => ['required', 'string', "regex:~\A{$prefix}[a-zA-Z0-9_-]+(?:\.[a-zA-Z0-9]+)?\z~"],
            'files.*.size' => ['integer', 'min:0'],
            'files.*.mime' => ['string'],
        ])->validate();

        $entry->entry_id = (string) $id;
        $entry->sort_order = $order;
        $entry->setFields($item);

        $created = $item['created_at'] ?? $profile->created_at;
        $updated = $item['updated_at'] ?? $profile->updated_at;
        $entry->created_at = $created ? CarbonImmutable::parse($created)->setTimezone(config('app.timezone')) : null;
        $entry->updated_at = $updated ? CarbonImmutable::parse($updated)->setTimezone(config('app.timezone')) : null;
    }
}
