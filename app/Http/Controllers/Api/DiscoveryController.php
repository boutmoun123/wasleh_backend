<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\JobPost;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class DiscoveryController extends Controller
{
    public function statistics(): JsonResponse
    {
        $start = now()->startOfMonth();
        $previous = $start->copy()->subMonth();
        $queries = [
            'seekers' => User::where('role', 'seeker')->where('is_verified', true),
            'companies' => Company::where('verification_status', 'verified')->whereNotNull('verified_at')->whereNull('frozen_at'),
            'jobs' => JobPost::visible(),
        ];
        $data = [];
        foreach ($queries as $key => $query) {
            $current = (clone $query)->where('created_at', '>=', $start)->count();
            $before = (clone $query)->where('created_at', '>=', $previous)->where('created_at', '<', $start)->count();
            $data[$key] = [
                'total' => $query->count(), 'new_this_month' => $current,
                'growth_percentage' => $before > 0 ? round(($current - $before) / $before * 100, 2) : null,
            ];
        }

        return response()->json(['status' => 'success', 'data' => $data]);
    }

    public function categories(): JsonResponse
    {
        $counts = JobPost::visible()->selectRaw('category_id, COUNT(*) as jobs_count')->groupBy('category_id');
        $categories = DB::table('job_categories')->leftJoinSub($counts, 'counts', 'job_categories.id', '=', 'counts.category_id')
            ->select('job_categories.id', 'name_ar', 'name_en', 'slug')->selectRaw('COALESCE(counts.jobs_count, 0) as jobs_count')
            ->orderByDesc('jobs_count')->orderBy('job_categories.id')->get();

        return response()->json(['status' => 'success', 'data' => $categories]);
    }

    public function cities(): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => JobPost::visible()->whereNotNull('city')
            ->where('city', '!=', '')->distinct()->orderBy('city')->pluck('city')]);
    }

    public function companies(Request $request): JsonResponse
    {
        $request->validate(['q' => ['nullable', 'string', 'max:100'], 'city' => ['nullable', 'string', 'max:120']]);
        $query = Company::where('verification_status', 'verified')->whereNotNull('verified_at')->whereNull('frozen_at')
            ->select(['id', 'name', 'industry', 'city', 'description', 'website', 'verification_status'])
            ->withCount(['jobs as active_jobs_count' => fn (Builder $query) => $query->visible()]);
        if ($request->filled('q')) {
            $query->where('name', 'like', '%'.$request->string('q')->toString().'%');
        }
        if ($request->filled('city')) {
            $query->where('city', $request->string('city')->toString());
        }

        return response()->json(['status' => 'success', 'data' => $query->orderBy('name')->orderBy('id')->paginate(15)]);
    }

    public function company(Company $company): JsonResponse
    {
        abort_unless($company->isVerified(), 404);

        return response()->json(['status' => 'success', 'data' => [
            'company' => $company->only(['id', 'name', 'industry', 'city', 'description', 'website', 'verification_status']),
            'jobs' => $company->jobs()->visible()->latest('id')->paginate(15),
        ]]);
    }

    public function saveCategory(Request $request, ?int $category = null): JsonResponse
    {
        if ($category !== null) {
            abort_unless(DB::table('job_categories')->where('id', $category)->exists(), 404);
        }
        $data = $request->validate([
            'name_ar' => ['required', 'string', 'max:255'], 'name_en' => ['required', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:100', 'alpha_dash:ascii', Rule::unique('job_categories', 'slug')->ignore($category)],
        ]);
        if ($category === null) {
            $category = DB::table('job_categories')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
            $status = 201;
        } else {
            DB::table('job_categories')->where('id', $category)->update($data + ['updated_at' => now()]);
            $status = 200;
        }

        return response()->json(['status' => 'success', 'data' => DB::table('job_categories')->find($category)], $status);
    }

    public function deleteCategory(int $category): JsonResponse
    {
        abort_unless(DB::table('job_categories')->where('id', $category)->delete(), 404);

        return response()->json(['status' => 'success']);
    }
}
