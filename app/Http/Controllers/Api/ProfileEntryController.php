<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\JobSeekerProfile;
use App\Services\PrivateUploads;
use App\Services\ProfilePresentation;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProfileEntryController extends Controller
{
    public const SECTIONS = ['experience', 'education', 'skills', 'languages', 'portfolio', 'certificates', 'references'];

    public function basicInfo(Request $request): JsonResponse
    {
        $data = $request->validate([
            'cvName' => ['required', 'string', 'max:255'],
            'jobType' => ['required', Rule::in(['fulltime', 'parttime', 'remote'])],
            'country' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
            'titleAr' => ['required', 'string', 'max:255'],
            'titleEn' => ['nullable', 'string', 'max:255'],
            'summaryAr' => ['nullable', 'string', 'max:3000'],
            'summaryEn' => ['nullable', 'string', 'max:3000'],
        ]);
        $profile = JobSeekerProfile::firstOrCreate(['user_id' => $request->user()->id]);
        DB::transaction(function () use ($profile, $data): void {
            $profile = JobSeekerProfile::whereKey($profile->id)->lockForUpdate()->firstOrFail();
            $profile->basic_info = array_merge($profile->basic_info ?? [], $data, [
                'cv_name' => $data['cvName'], 'job_title_ar' => $data['titleAr'],
                'job_title_en' => $data['titleEn'] ?? null,
                'summary_ar' => $data['summaryAr'] ?? null, 'summary_en' => $data['summaryEn'] ?? null,
            ]);
            $profile->preferences = array_merge($profile->allowedPreferences(), [
                'job_type' => $data['jobType'] === 'remote' ? 'remote' : null,
                'employment_type' => match ($data['jobType']) {
                    'fulltime' => 'full_time', 'parttime' => 'part_time', default => null,
                },
            ]);
            $profile->save();
        });

        return response()->json(['status' => 'success', 'data' => $profile->fresh()->basic_info]);
    }

    public function index(Request $request, string $section, ProfilePresentation $presentation): JsonResponse
    {
        $this->section($section);
        $profile = JobSeekerProfile::firstOrCreate(['user_id' => $request->user()->id]);
        DB::transaction(function () use ($profile, $section): void {
            $profile = JobSeekerProfile::whereKey($profile->id)->lockForUpdate()->firstOrFail();
            $entries = array_map(function (mixed $entry): array {
                $entry = is_array($entry) ? $entry : ['name' => $entry];
                $entry['id'] ??= (string) Str::uuid();

                return $entry;
            }, $profile->$section ?? []);
            $profile->$section = $entries;
            if ($profile->isDirty($section)) {
                $profile->save();
            }
        });
        $profile->refresh();

        return response()->json(['status' => 'success', 'data' => array_map(
            fn (mixed $entry): mixed => is_array($entry) ? $presentation->entry($entry, $profile->id, $section) : $entry,
            $profile->$section ?? [],
        )]);
    }

    public function store(Request $request, string $section, ProfilePresentation $presentation, PrivateUploads $uploads): JsonResponse
    {
        return $this->persist($request, $section, null, $presentation, $uploads);
    }

    public function update(Request $request, string $section, string $entry, ProfilePresentation $presentation, PrivateUploads $uploads): JsonResponse
    {
        return $this->persist($request, $section, $entry, $presentation, $uploads);
    }

    private function persist(Request $request, string $section, ?string $entryId, ProfilePresentation $presentation, PrivateUploads $uploads): JsonResponse
    {
        $this->section($section);
        $data = $request->validate($this->rules($section));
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
        unset($data['media'], $data['certificateFile'], $data['removeFiles']);
        $profile = JobSeekerProfile::firstOrCreate(['user_id' => $request->user()->id]);
        $result = $uploads->write(function (array &$staged) use ($request, $profile, $section, $entryId, $data, $uploads): array {
            $profile = JobSeekerProfile::whereKey($profile->id)->lockForUpdate()->firstOrFail();
            $entries = $profile->$section ?? [];
            $index = count($entries);
            if ($entryId !== null) {
                $index = collect($entries)->search(fn (mixed $item): bool => is_array($item) && ($item['id'] ?? null) === $entryId);
                abort_if($index === false, 404);
            }
            abort_if($entryId === null && count($entries) >= 100, 422, 'Maximum entries reached.');
            $previous = $entryId === null ? [] : $entries[$index];
            $files = $previous['files'] ?? [];
            $removeIds = (array) $request->input('removeFiles', []);
            foreach ($removeIds as $removeId) {
                abort_unless(collect($files)->contains('id', $removeId), 422, 'Unknown attachment.');
            }
            $removedFiles = array_values(array_filter($files, fn (array $file): bool => in_array($file['id'], $removeIds, true)));
            $files = array_values(array_filter($files, fn (array $file): bool => ! in_array($file['id'], $removeIds, true)));
            $incoming = $section === 'portfolio' ? $request->file('media', []) : [];
            if ($section === 'certificates' && $request->hasFile('certificateFile')) {
                $incoming = [$request->file('certificateFile')];
                $removedFiles = array_merge($removedFiles, $files);
                $files = [];
            }
            abort_if(count($files) + count($incoming) > 10, 422, 'Maximum ten attachments.');
            $uploads->checkProfileQuota($profile, array_values($incoming), $removedFiles);
            foreach ($incoming as $upload) {
                $file = $uploads->store($upload, 'wasla/profile/'.$profile->user_id.'/'.$section, $staged);
                $files[] = ['id' => (string) Str::uuid(), ...$file];
            }
            $entry = array_merge($data, ['id' => $entryId ?? (string) Str::uuid(), 'files' => $files]);
            $entries[$index] = $entry;
            $profile->$section = array_values($entries);
            $profile->save();
            $uploads->retireProfileFiles($profile->user_id, $removedFiles);

            return $entry;
        });

        return response()->json(['status' => 'success', 'data' => $presentation->entry($result, $profile->id, $section)], $entryId === null ? 201 : 200);
    }

    public function destroy(Request $request, string $section, string $entry, PrivateUploads $uploads): JsonResponse
    {
        $this->section($section);
        DB::transaction(function () use ($request, $section, $entry, $uploads): void {
            $profile = JobSeekerProfile::where('user_id', $request->user()->id)->lockForUpdate()->firstOrFail();
            $entries = $profile->$section ?? [];
            $index = collect($entries)->search(fn (mixed $item): bool => is_array($item) && ($item['id'] ?? null) === $entry);
            abort_if($index === false, 404);
            $files = $entries[$index]['files'] ?? [];
            unset($entries[$index]);
            $profile->$section = array_values($entries);
            $profile->save();

            $uploads->retireProfileFiles($profile->user_id, $files);
        });

        return response()->json(['status' => 'success']);
    }

    public function download(Request $request, JobSeekerProfile $profile, string $section, string $entry, string $file): StreamedResponse
    {
        $this->authorizeRead($request, $profile);
        abort_unless(in_array($section, ['portfolio', 'certificates'], true), 404);
        $record = collect($profile->$section ?? [])->firstWhere('id', $entry);
        $attachment = collect($record['files'] ?? [])->firstWhere('id', $file);
        abort_unless($attachment && Storage::disk($attachment['disk'])->exists($attachment['path']), 404);

        return Storage::disk($attachment['disk'])->download($attachment['path'], $attachment['name'], [
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function avatar(Request $request, PrivateUploads $uploads): JsonResponse
    {
        $request->validate(['avatar' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048', 'dimensions:max_width=4096,max_height=4096']]);
        $profile = JobSeekerProfile::firstOrCreate(['user_id' => $request->user()->id]);
        $upload = $request->file('avatar');
        $uploads->write(function (array &$staged) use ($profile, $upload, $uploads): void {
            $profile = JobSeekerProfile::whereKey($profile->id)->lockForUpdate()->firstOrFail();
            $old = $uploads->profileFile($profile, 'avatar');
            $uploads->checkProfileQuota($profile, [$upload], [$old]);
            $file = $uploads->store($upload, 'wasla/avatars/'.$profile->user_id, $staged);
            $profile->update(['avatar_disk' => $file['disk'], 'avatar_path' => $file['path'], 'avatar_size' => $file['size']]);
            $uploads->retireProfileFiles($profile->user_id, [$old]);
        });

        return response()->json(['status' => 'success', 'data' => ['avatar_uploaded' => true]], 201);
    }

    public function showAvatar(Request $request, JobSeekerProfile $profile): StreamedResponse
    {
        $this->authorizeRead($request, $profile);
        abort_unless($profile->avatar_path && Storage::disk($profile->avatar_disk)->exists($profile->avatar_path), 404);

        return Storage::disk($profile->avatar_disk)->download($profile->avatar_path, 'avatar.'.pathinfo($profile->avatar_path, PATHINFO_EXTENSION), [
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
        ], 'inline');
    }

    public function deleteAvatar(Request $request, PrivateUploads $uploads): JsonResponse
    {
        DB::transaction(function () use ($request, $uploads): void {
            $profile = JobSeekerProfile::where('user_id', $request->user()->id)->lockForUpdate()->firstOrFail();
            $old = $uploads->profileFile($profile, 'avatar');
            $profile->update(['avatar_disk' => null, 'avatar_path' => null, 'avatar_size' => null]);
            $uploads->retireProfileFiles($profile->user_id, [$old]);
        });

        return response()->json(['status' => 'success']);
    }

    private function authorizeRead(Request $request, JobSeekerProfile $profile): void
    {
        if ($profile->user_id === $request->user()->id) {
            return;
        }
        abort_unless($request->user()->role === 'employer' && $request->user()->company?->isVerified(), 403);
        abort_unless(config('features.candidate_discovery') && $profile->is_public
            && $profile->user?->is_active && $profile->user->is_verified && $profile->user->role === 'seeker', 404);
    }

    private function section(string $section): void
    {
        abort_unless(in_array($section, self::SECTIONS, true), 404);
        if (in_array($section, ['portfolio', 'certificates', 'references'], true)) {
            abort_unless(config('features.extended_profile') === true, 404, 'Feature unavailable.');
        }
    }

    /** @return array<string, mixed> */
    private function rules(string $section): array
    {
        $text = ['required', 'string', 'max:255'];
        $optional = ['nullable', 'string', 'max:255'];
        $rules = match ($section) {
            'experience' => [
                'titleAr' => $text, 'titleEn' => $text, 'companyAr' => $optional, 'companyEn' => $optional,
                'from' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
                'to' => ['exclude_if:isCurrent,true', 'required_unless:isCurrent,true', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
                'isCurrent' => ['required', 'boolean'],
                'descAr' => ['nullable', 'string', 'max:2000'], 'descEn' => ['nullable', 'string', 'max:2000'],
            ],
            'education' => [
                'degreeAr' => $text, 'degreeEn' => $text, 'instAr' => $text, 'instEn' => $text,
                'majorAr' => $optional, 'majorEn' => $optional,
                'from' => ['required', 'integer', 'between:1950,2100'],
                'to' => ['exclude_if:isCurrent,true', 'required_unless:isCurrent,true', 'nullable', 'integer', 'between:1950,2100', 'gte:from'],
                'isCurrent' => ['required', 'boolean'],
            ],
            'skills' => ['name' => ['required', 'string', 'max:100'], 'level' => ['required', Rule::in(['مبتدئ', 'متوسط', 'متقدم', 'خبير'])]],
            'languages' => ['name' => ['required', 'string', 'max:100'], 'level' => ['required', Rule::in(['مبتدئ', 'متوسط', 'متقدم', 'لغة أم / طليق'])]],
            'portfolio' => [
                'title' => $text, 'url' => ['nullable', 'url:http,https', 'max:2048'],
                'description' => ['nullable', 'string', 'max:3000'],
                'media' => ['nullable', 'array', 'max:10'],
                'media.*' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,mp4,webm,mov', 'max:20480'],
            ],
            'certificates' => [
                'title' => $text, 'issuer' => $text, 'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
                'url' => ['nullable', 'url:http,https', 'max:2048'],
                'certificateFile' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,docx', 'max:5120'],
            ],
            'references' => [
                'name' => $text, 'position' => $text, 'company' => $text,
                'phone' => ['nullable', 'string', 'max:30'], 'email' => ['nullable', 'email', 'max:255'],
            ],
        };
        if (in_array($section, ['portfolio', 'certificates'], true)) {
            $rules['removeFiles'] = ['nullable', 'array', 'max:10'];
            $rules['removeFiles.*'] = ['required', 'uuid', 'distinct'];
        }

        return $rules;
    }
}
