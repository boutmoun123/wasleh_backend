<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\BasicInfoRequest;
use App\Http\Requests\ProfileEntryRequest;
use App\Http\Resources\ProfileEntryResource;
use App\Models\JobSeekerProfile;
use App\Services\PrivateUploads;
use App\Services\ProfileEntries;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProfileEntryController extends Controller
{
    public function __construct(private ProfileEntries $entries) {}

    public function basicInfo(BasicInfoRequest $request): JsonResponse
    {
        $data = $request->validated();
        $profile = JobSeekerProfile::firstOrCreate(['user_id' => $request->user()->id]);
        DB::transaction(function () use ($profile, $data): void {
            $profile = JobSeekerProfile::whereKey($profile->id)->lockForUpdate()->firstOrFail();
            $profile->mergeBasicInfo($data);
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

    public function index(Request $request, string $section): JsonResponse
    {
        ProfileEntryRequest::ensureAvailable($section);
        $profile = $this->entries->owned($request->user());

        return response()->json(['status' => 'success', 'data' => ProfileEntryResource::collection($profile->entries($section)->get())]);
    }

    public function show(Request $request, string $section, string $entry): JsonResponse
    {
        ProfileEntryRequest::ensureAvailable($section);
        $record = $this->entries->find($this->entries->owned($request->user()), $section, $entry);

        return response()->json(['status' => 'success', 'data' => new ProfileEntryResource($record)]);
    }

    public function store(ProfileEntryRequest $request, string $section): JsonResponse
    {
        $record = $this->entries->save($request->user(), $section, null, $request->validated());

        return response()->json(['status' => 'success', 'data' => new ProfileEntryResource($record)], 201);
    }

    public function update(ProfileEntryRequest $request, string $section, string $entry): JsonResponse
    {
        $record = $this->entries->save($request->user(), $section, $entry, $request->validated());

        return response()->json(['status' => 'success', 'data' => new ProfileEntryResource($record)]);
    }

    public function destroy(Request $request, string $section, string $entry): JsonResponse
    {
        ProfileEntryRequest::ensureAvailable($section);
        $this->entries->delete($request->user(), $section, $entry);

        return response()->json(['status' => 'success']);
    }

    public function download(Request $request, JobSeekerProfile $profile, string $section, string $entry, string $file): StreamedResponse
    {
        $this->authorizeRead($request, $profile);
        abort_unless(in_array($section, ['portfolio', 'certificates'], true), 404);
        $record = $this->entries->find($profile, $section, $entry);
        $attachment = collect($record->files ?? [])->firstWhere('id', '===', $file);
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
}
