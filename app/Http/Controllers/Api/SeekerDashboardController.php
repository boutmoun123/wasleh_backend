<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Application;
use App\Models\JobPost;
use App\Models\JobSeekerProfile;
use App\Services\ProfilePresentation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SeekerDashboardController extends Controller
{
    public function show(Request $request, ProfilePresentation $presentation): JsonResponse
    {
        $userId = $request->user()->id;
        $profile = JobSeekerProfile::firstOrCreate(['user_id' => $userId]);
        $views = DB::table('profile_views')->where('profile_id', $profile->id);
        $month = now()->startOfMonth();
        $current = (clone $views)->where('viewed_on', '>=', $month->toDateString())->count();
        $previous = (clone $views)->where('viewed_on', '>=', $month->copy()->subMonth()->toDateString())
            ->where('viewed_on', '<', $month->toDateString())->count();
        $applications = Application::where('seeker_user_id', $userId);

        return response()->json(['status' => 'success', 'data' => array_merge($presentation->summary($profile), [
            'saved_jobs_count' => JobPost::visible()->whereIn('id', DB::table('saved_jobs')->where('user_id', $userId)->select('job_post_id'))->count(),
            'applications_count' => (clone $applications)->count(),
            'profile_views_count' => $views->count(),
            'profile_views_growth_percentage' => $previous > 0 ? round(($current - $previous) / $previous * 100, 2) : null,
            'recent_applications' => $applications->with('jobPost.company:id,name')->latest('id')->limit(5)->get(),
        ])]);
    }

    public function savedJobs(Request $request): JsonResponse
    {
        $query = JobPost::visible()->with('company:id,name,city,verification_status')
            ->whereIn('id', DB::table('saved_jobs')->where('user_id', $request->user()->id)->select('job_post_id'));

        return response()->json(['status' => 'success', 'data' => $query->latest('id')->paginate(15)]);
    }

    public function saveJob(Request $request, JobPost $job): JsonResponse
    {
        abort_unless(JobPost::visible()->whereKey($job->id)->exists(), 404);
        DB::table('saved_jobs')->insertOrIgnore([
            'user_id' => $request->user()->id, 'job_post_id' => $job->id, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return response()->json(['status' => 'success', 'data' => ['saved' => true]]);
    }

    public function unsaveJob(Request $request, JobPost $job): JsonResponse
    {
        DB::table('saved_jobs')->where('user_id', $request->user()->id)->where('job_post_id', $job->id)->delete();

        return response()->json(['status' => 'success', 'data' => ['saved' => false]]);
    }

    public function candidate(Request $request, JobSeekerProfile $profile, ProfilePresentation $presentation): JsonResponse
    {
        abort_unless($request->user()->company?->isVerified(), 403);
        abort_unless($profile->is_public && $profile->user?->is_active && $profile->user->is_verified
            && $profile->user->role === 'seeker', 404);
        DB::table('profile_views')->insertOrIgnore([
            'profile_id' => $profile->id, 'viewer_id' => $request->user()->id,
            'viewed_on' => today()->toDateString(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $data = $presentation->profile($profile, $profile->show_contact);
        unset($data['preferences'], $data['cv_uploaded'], $data['is_public'], $data['show_contact']);
        $data['name'] = $profile->user->name;
        if ($profile->show_contact) {
            $data['contact'] = $profile->user->only(['email', 'phone']);
        }

        return response()->json(['status' => 'success', 'data' => $data]);
    }
}
