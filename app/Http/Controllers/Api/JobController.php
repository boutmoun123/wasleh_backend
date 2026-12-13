<?php

namespace App\Http\Controllers\Api;

use App\Events\JobPublished;
use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\JobPost;
use App\Services\ContactGuard;
use App\Services\PublishingAllowance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class JobController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'q' => ['nullable', 'string', 'max:100'], 'city' => ['nullable', 'string', 'max:120'],
            'job_type' => ['nullable', Rule::in(['onsite', 'remote', 'hybrid'])],
            'employment_type' => ['nullable', Rule::in(['full_time', 'part_time', 'contract', 'internship'])],
            'category_id' => ['nullable', 'integer', 'min:1'], 'salary_min' => ['nullable', 'integer', 'min:0'],
        ]);
        $query = JobPost::visible()->with('company:id,name,industry,city,verification_status');
        foreach (['city', 'job_type', 'employment_type', 'category_id'] as $key) {
            if ($request->filled($key)) {
                $query->where($key, $request->string($key)->toString());
            }
        }
        if ($request->filled('q')) {
            $term = mb_substr($request->string('q')->toString(), 0, 100);
            $query->where(function ($query) use ($term) {
                $query->whereLike('title', '%'.$term.'%')
                    ->orWhereLike('skills_required', '%'.trim(json_encode($term, JSON_UNESCAPED_UNICODE), '"').'%')
                    ->orWhereLike('skills_required', '%'.trim(json_encode($term), '"').'%')
                    ->orWhereHas('company', fn ($company) => $company->whereLike('name', '%'.$term.'%'));
            });
        }
        if ($request->filled('salary_min')) {
            $query->where('salary_max', '>=', (int) $request->input('salary_min'));
        }

        return response()->json(['status' => 'success', 'data' => $query->latest()->paginate(15)]);
    }

    public function publicShow(JobPost $job): JsonResponse
    {
        abort_unless(JobPost::visible()->whereKey($job->id)->exists(), 404);

        return response()->json(['status' => 'success', 'data' => $job->load('company:id,name,industry,city,verification_status')]);
    }

    private function mine(Request $request, JobPost $job): void
    {
        abort_unless($request->user()->company && $job->company_id === $request->user()->company->id, 403);
    }

    private function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'], 'description' => ['required', 'string', 'max:8000'],
            'city' => ['nullable', 'string', 'max:120'], 'job_type' => ['nullable', Rule::in(['onsite', 'remote', 'hybrid'])],
            'employment_type' => ['nullable', Rule::in(['full_time', 'part_time', 'contract', 'internship'])],
            'salary_min' => ['nullable', 'integer', 'min:0'], 'salary_max' => ['nullable', 'integer', 'gte:salary_min'],
            'min_experience_years' => ['nullable', 'integer', 'between:0,60'],
            'skills_required' => ['required', 'array', 'max:60'], 'skills_required.*' => ['required', 'string', 'max:100'],
            'requirements' => ['nullable', 'array', 'max:30'], 'requirements.*' => ['string', 'max:300'],
            'expires_at' => ['nullable', 'date', 'after_or_equal:today'],
            'category_id' => ['nullable', 'integer', 'exists:job_categories,id'],
        ];
    }

    private function validateText(array $data, ContactGuard $guard): void
    {
        $text = ($data['title'] ?? '').' '.($data['description'] ?? '').' '.($data['city'] ?? '').' '.implode(' ', $data['requirements'] ?? []).' '.implode(' ', $data['skills_required'] ?? []);
        if ($guard->containsContact($text)) {
            throw ValidationException::withMessages(['description' => ['Contact details are not allowed in job text.']]);
        }
    }

    public function mineIndex(Request $request): JsonResponse
    {
        $company = $request->user()->company;

        return response()->json(['status' => 'success', 'data' => $company ? $company->jobs()->latest()->paginate(15) : []]);
    }

    public function store(Request $request, ContactGuard $guard): JsonResponse
    {
        $company = $request->user()->company;
        if (! $company) {
            return response()->json(['message' => 'Create company profile first.'], 422);
        }
        $data = $request->validate($this->rules());
        $this->validateText($data, $guard);
        $job = $company->jobs()->create($data + ['status' => 'draft']);

        return response()->json(['status' => 'success', 'data' => $job], 201);
    }

    public function update(Request $request, JobPost $job, ContactGuard $guard): JsonResponse
    {
        $this->mine($request, $job);
        abort_if($job->status === 'closed', 409, 'Closed jobs cannot be edited.');
        abort_if($job->moderated_at !== null, 403, 'This job has been blocked by administration.');
        $data = $request->validate($this->rules());
        $this->validateText($data, $guard);
        $job = DB::transaction(function () use ($job, $data): JobPost {
            Company::whereKey($job->company_id)->lockForUpdate()->firstOrFail();
            $job = JobPost::whereKey($job->id)->lockForUpdate()->firstOrFail();
            abort_if($job->status === 'closed', 409, 'Closed jobs cannot be edited.');
            abort_if($job->moderated_at !== null, 403, 'This job has been blocked by administration.');
            $job->update($data);

            return $job;
        }, 3);

        return response()->json(['status' => 'success', 'data' => $job]);
    }

    public function destroy(Request $request, JobPost $job): JsonResponse
    {
        $this->mine($request, $job);
        DB::transaction(function () use ($job): void {
            Company::whereKey($job->company_id)->lockForUpdate()->firstOrFail();
            $job = JobPost::whereKey($job->id)->lockForUpdate()->firstOrFail();
            abort_unless($job->status === 'draft' && ! $job->applications()->exists(), 409, 'Only unused draft jobs may be deleted.');
            $job->delete();
        }, 3);

        return response()->json(['status' => 'success', 'message' => 'Draft job deleted.']);
    }

    public function publish(Request $request, JobPost $job, PublishingAllowance $allowance): JsonResponse
    {
        $this->mine($request, $job);
        abort_if($job->moderated_at !== null, 403, 'This job has been blocked by administration.');
        if ($job->status === 'active') {
            return response()->json(['status' => 'success', 'data' => $job]);
        }
        if ($job->status === 'closed') {
            return response()->json(['message' => 'Cannot reopen a closed job.'], 409);
        }
        if (! $request->user()->company->isVerified()) {
            return response()->json(['message' => 'Company verification required.'], 403);
        }
        if ($job->expires_at && $job->expires_at->startOfDay()->lt(today())) {
            return response()->json(['message' => 'Job has expired.'], 422);
        }
        $newPublication = DB::transaction(function () use ($job, $allowance): bool {
            $company = Company::whereKey($job->company_id)->lockForUpdate()->firstOrFail();
            abort_unless($company->isVerified(), 403, 'Company verification required.');
            $locked = JobPost::whereKey($job->id)->lockForUpdate()->firstOrFail();
            abort_if($locked->moderated_at !== null, 403, 'This job has been blocked by administration.');
            if ($locked->status === 'active') {
                return false;
            }
            abort_if($locked->status === 'closed', 409, 'Cannot reopen a closed job.');
            abort_if($locked->expires_at && $locked->expires_at->lt(today()), 422, 'Job has expired.');
            $newPublication = $locked->published_at === null;
            if ($newPublication) {
                $allowance->consume($locked->company_id);
                $locked->published_at = now();
            }
            $locked->status = 'active';
            $locked->save();

            return $newPublication;
        }, 3);
        $job->refresh();
        if ($newPublication) {
            JobPublished::dispatch($job->id);
        }

        return response()->json(['status' => 'success', 'data' => $job]);
    }

    public function pause(Request $request, JobPost $job): JsonResponse
    {
        $this->mine($request, $job);
        $job = DB::transaction(function () use ($job): JobPost {
            Company::whereKey($job->company_id)->lockForUpdate()->firstOrFail();
            $job = JobPost::whereKey($job->id)->lockForUpdate()->firstOrFail();
            abort_if($job->moderated_at !== null, 403, 'This job has been blocked by administration.');
            abort_unless($job->status === 'active', 409);
            $job->update(['status' => 'paused']);

            return $job;
        }, 3);

        return response()->json(['status' => 'success', 'data' => $job]);
    }

    public function close(Request $request, JobPost $job): JsonResponse
    {
        $this->mine($request, $job);
        abort_if($job->moderated_at !== null, 403, 'This job has been blocked by administration.');
        if ($job->status === 'closed') {
            return response()->json(['status' => 'success', 'data' => $job]);
        }
        DB::transaction(function () use ($job): void {
            Company::whereKey($job->company_id)->lockForUpdate()->firstOrFail();
            $job = JobPost::whereKey($job->id)->lockForUpdate()->firstOrFail();
            abort_if($job->moderated_at !== null, 403, 'This job has been blocked by administration.');
            abort_if($job->applications()->whereNotIn('status', ['accepted', 'rejected', 'withdrawn'])->exists(), 422, 'Record final outcome for every application before closing the job.');
            $job->update(['status' => 'closed', 'closed_at' => now()]);
        }, 3);
        $job->refresh();

        return response()->json(['status' => 'success', 'data' => $job]);
    }
}
