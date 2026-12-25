<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\ProfileSectionRequest;
use App\Models\JobSeekerProfile;
use App\Services\AtsCvAnalyzer;
use App\Services\CvParser;
use App\Services\PrivateUploads;
use App\Services\ProfileEntries;
use App\Services\ProfilePresentation;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class ProfileController extends Controller
{
    private function profile(Request $request): JobSeekerProfile
    {
        return JobSeekerProfile::firstOrCreate(['user_id' => $request->user()->id]);
    }

    public function show(Request $request, ProfilePresentation $presentation): JsonResponse
    {
        $p = $this->profile($request)->refresh();

        return response()->json(['status' => 'success', 'data' => $presentation->profile($p)]);
    }

    public function showSection(Request $request, string $singleton): JsonResponse
    {
        $profile = $this->profile($request)->refresh();
        $basic = $profile->basic_info ?? [];
        $data = match ($singleton) {
            'basic-info' => $basic,
            'summary' => ['summaryAr' => $basic['summary_ar'] ?? $basic['summaryAr'] ?? null, 'summaryEn' => $basic['summary_en'] ?? $basic['summaryEn'] ?? null],
            'preferences' => ['preferences' => $profile->allowedPreferences()],
            'privacy' => $profile->only(['is_public', 'show_contact']),
        };

        return response()->json(['status' => 'success', 'data' => $data]);
    }

    public function updateSection(ProfileSectionRequest $request, string $section, ProfileEntries $entries): JsonResponse
    {
        $data = $request->validated();
        if (isset(JobSeekerProfile::SECTIONS[$section])) {
            $entries->replace($request->user(), $section, $data[$section]);
        } else {
            $profile = $this->profile($request);
            DB::transaction(function () use ($profile, $section, $data): void {
                $profile = JobSeekerProfile::whereKey($profile->id)->lockForUpdate()->firstOrFail();
                if ($section === 'privacy') {
                    $profile->fill($data);
                } elseif ($section === 'preferences') {
                    $profile->preferences = $data['preferences'];
                } else {
                    $profile->mergeBasicInfo($data);
                }
                $profile->save();
            });
        }

        return response()->json(['status' => 'success', 'message' => 'تم حفظ القسم بنجاح.']);
    }

    public function parseCv(Request $request, CvParser $parser): JsonResponse
    {
        $request->validate(['cv_file' => ['required', 'file', 'mimes:pdf,docx', 'max:5120']]);
        try {
            $data = $parser->parse($request->file('cv_file'));
        } catch (InvalidArgumentException $exception) {
            return response()->json(['status' => 'error', 'message' => $exception->getMessage()], 422);
        } catch (Throwable) {
            return response()->json(['status' => 'error', 'message' => 'Unable to parse the uploaded CV.'], 422);
        }

        // Parsing returns suggestions only. Do not auto-approve extracted personal data.
        return response()->json(['status' => 'success', 'message' => 'راجع البيانات وصححها قبل الحفظ.', 'parsed_data' => $data]);
    }

    public function atsAnalysis(Request $request, AtsCvAnalyzer $analyzer): JsonResponse
    {
        return response()->json([
            'status' => 'success',
            'data' => $analyzer->analyzeProfile($request->user(), $this->profile($request)),
        ]);
    }

    public function uploadCv(Request $request, PrivateUploads $uploads): JsonResponse
    {
        $request->validate(['cv_file' => ['required', 'file', 'mimes:pdf,docx', 'max:5120']]);
        $profile = $this->profile($request);
        $upload = $request->file('cv_file');
        $uploads->write(function (array &$staged) use ($profile, $upload, $uploads): void {
            $profile = JobSeekerProfile::whereKey($profile->id)->lockForUpdate()->firstOrFail();
            $old = $uploads->profileFile($profile, 'cv');
            $uploads->checkProfileQuota($profile, [$upload], [$old]);
            $file = $uploads->store($upload, 'wasla/cv/'.$profile->user_id, $staged);
            $profile->update(['cv_disk' => $file['disk'], 'cv_path' => $file['path'], 'cv_size' => $file['size']]);
            $uploads->retireProfileFiles($profile->user_id, [$old]);
        });

        return response()->json(['status' => 'success', 'message' => 'CV saved privately.'], 201);
    }

    public function downloadCv(Request $request): StreamedResponse
    {
        $profile = $this->profile($request);
        $disk = Storage::disk($profile->cv_disk ?? config('wasla.private_disk'));
        abort_unless($profile->cv_path && $disk->exists($profile->cv_path), 404);

        return $disk->download($profile->cv_path, 'wasla-cv.'.pathinfo($profile->cv_path, PATHINFO_EXTENSION), [
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function generatePdf(Request $request)
    {
        if (! class_exists(Pdf::class)) {
            return response()->json(['message' => 'Install barryvdh/laravel-dompdf.'], 503);
        }
        $p = $this->profile($request)->load(array_values(JobSeekerProfile::SECTIONS));
        $data = $request->validate(['language' => ['nullable', Rule::in(['ar', 'en'])]]);
        $pdf = Pdf::loadView('cv.profile', ['user' => $request->user(), 'profile' => $p, 'language' => $data['language'] ?? 'en']);

        return $pdf->download('wasla-resume.pdf');
    }
}
