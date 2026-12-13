<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AbuseReport;
use App\Models\Company;
use App\Models\CompanyDocument;
use App\Models\JobPost;
use App\Models\Quota;
use App\Notifications\WaslaAlert;
use App\Services\AdminAudit;
use App\Services\JobModeration;
use App\Services\PublishingAllowance;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminController extends Controller
{
    public function __construct(private AdminAudit $audit, private PublishingAllowance $allowance) {}

    public function companies(Request $request): JsonResponse
    {
        $companies = $this->companyQuery($request)->latest('companies.id')->paginate($request->integer('per_page', 20));
        $companies->getCollection()->each(fn (Company $company): Company => $this->presentCompany($company));

        return response()->json(['status' => 'success', 'data' => $companies, 'statistics' => [
            'total_companies' => Company::count(),
            'pending_verifications' => CompanyDocument::pendingVerification()->count(),
            'active_subscriptions' => DB::table('subscriptions')->where('status', 'active')->where('starts_at', '<=', now())->where('expires_at', '>', now())->count(),
        ]]);
    }

    private function companyQuery(Request $request): Builder
    {
        $request->validate([
            'search' => ['nullable', 'string', 'max:100'], 'q' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', Rule::in(['verified', 'pending', 'rejected', 'frozen'])],
            'per_page' => ['nullable', 'integer', 'between:1,100'],
        ]);
        $subscriptions = DB::table('subscriptions')->whereColumn('company_id', 'companies.id')->where('status', 'active')
            ->where('starts_at', '<=', now())->where('expires_at', '>', now());
        $query = Company::with('user:id,email', 'quota', 'documents:id,company_id,original_name,mime,size,review_status,review_note,created_at')
            ->select('companies.*')
            ->selectSub((clone $subscriptions)->selectRaw('COALESCE(SUM(remaining_posts), 0)'), 'subscription_posts')
            ->selectSub((clone $subscriptions)->select('plan_snapshot')->orderBy('expires_at')->orderBy('id')->limit(1), 'current_plan_snapshot');
        $search = $request->input('search', $request->input('q'));
        if (filled($search)) {
            $query->where(fn (Builder $query) => $query->where('name', 'like', '%'.$search.'%')
                ->orWhereHas('user', fn (Builder $user) => $user->where('email', 'like', '%'.$search.'%')));
        }
        if ($request->input('status') === 'frozen') {
            $query->whereNotNull('frozen_at');
        } elseif ($request->filled('status')) {
            $query->where('verification_status', $request->input('status'))->whereNull('frozen_at');
        }

        return $query;
    }

    private function presentCompany(Company $company): Company
    {
        $company->setAttribute('email', $company->user?->email);
        $company->setAttribute('available_posts', (int) $company->quota?->available_posts + (int) $company->subscription_posts);
        $company->setAttribute('plan', $company->current_plan_snapshot ? json_decode($company->current_plan_snapshot, true, flags: JSON_THROW_ON_ERROR) : null);
        $company->unsetRelation('user');
        unset($company->current_plan_snapshot);

        return $company;
    }

    public function verifyCompany(Request $request, Company $company): JsonResponse
    {
        $request->merge(['note' => $request->input('note', $request->input('reason'))]);
        $data = $request->validate([
            'status' => ['required', Rule::in(['verified', 'rejected'])],
            'note' => ['required_if:status,rejected', 'nullable', 'string', 'max:500'],
        ]);
        DB::transaction(function () use ($request, $company, $data): void {
            $company = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            abort_if($company->frozen_at !== null, 409, 'Unfreeze this company before reviewing verification.');
            if ($company->verification_status === $data['status']) {
                return;
            }
            if ($data['status'] === 'verified') {
                abort_unless($company->documents()->whereIn('review_status', ['pending', 'accepted'])->exists(), 422, 'Upload company verification documents before approval.');
            }
            $company->update([
                'verification_status' => $data['status'], 'verified_at' => $data['status'] === 'verified' ? now() : null,
                'verification_note' => $data['note'] ?? null,
            ]);
            $company->documents()->where('review_status', 'pending')->update([
                'review_status' => $data['status'] === 'verified' ? 'accepted' : 'rejected', 'review_note' => $data['note'] ?? null,
                'retirement_eligible_at' => $data['status'] === 'rejected' ? CompanyDocument::retirementDeadline() : null,
            ]);
            $message = $data['status'] === 'verified' ? 'تم توثيق شركتك بنجاح.' : 'تم رفض توثيق شركتك: '.$data['note'];
            $company->user->notify(new WaslaAlert($message, 'company_verification', $company->id));
            $this->audit->record($request->user(), 'company.'.$data['status'], $message.' '.$company->name, ['company_id' => $company->id]);
        });

        return response()->json(['status' => 'success', 'data' => $company->fresh()]);
    }

    public function pendingVerifications(Request $request): JsonResponse
    {
        $request->validate(['per_page' => ['nullable', 'integer', 'between:1,100']]);
        $documents = CompanyDocument::pendingVerification()
            ->with('company:id,user_id,name,registration_number', 'company.user:id,email')
            ->select(['id', 'company_id', 'original_name', 'mime', 'size', 'review_status', 'created_at'])
            ->oldest('id')->paginate($request->integer('per_page', 20));
        $documents->getCollection()->each(function (CompanyDocument $document): void {
            $document->setAttribute('download_url', route('admin.company-documents.download', $document));
        });

        return response()->json(['status' => 'success', 'data' => $documents]);
    }

    public function approveVerification(Request $request, CompanyDocument $document): JsonResponse
    {
        return $this->reviewVerification($request, $document, 'verified');
    }

    public function rejectVerification(Request $request, CompanyDocument $document): JsonResponse
    {
        return $this->reviewVerification($request, $document, 'rejected');
    }

    private function reviewVerification(Request $request, CompanyDocument $document, string $status): JsonResponse
    {
        return DB::transaction(function () use ($request, $document, $status): JsonResponse {
            $company = Company::whereKey($document->company_id)->lockForUpdate()->firstOrFail();
            $document = CompanyDocument::whereKey($document->id)->lockForUpdate()->firstOrFail();
            abort_unless($document->review_status === 'pending', 409, 'This verification has already been reviewed.');
            $request->merge(['status' => $status]);

            return $this->verifyCompany($request, $company);
        }, 3);
    }

    public function downloadDocument(CompanyDocument $document): StreamedResponse
    {
        abort_unless(! $document->file_retired_at && Storage::disk($document->disk)->exists($document->path), 404);

        return Storage::disk($document->disk)->download($document->path, $document->original_name, [
            'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => 'private, no-store',
        ]);
    }

    public function grantQuota(Request $request, Company $company): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required_without:add_jobs', 'integer', 'between:1,100000'],
            'add_jobs' => ['required_without:amount', 'integer', 'between:1,100000'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $amount = (int) ($data['amount'] ?? $data['add_jobs']);
        abort_if(isset($data['amount'], $data['add_jobs']) && (int) $data['amount'] !== (int) $data['add_jobs'], 422, 'Conflicting quota amounts.');
        DB::transaction(function () use ($request, $company, $data, $amount): void {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $quota = Quota::firstOrCreate(['company_id' => $company->id], ['available_posts' => 0]);
            $quota = Quota::whereKey($quota->id)->lockForUpdate()->firstOrFail();
            $quota->increment('available_posts', $amount, ['last_renewed' => now()]);
            DB::table('quota_adjustments')->insert([
                'company_id' => $company->id, 'company_name' => $company->name,
                'actor_id' => $request->user()->id, 'actor_name' => $request->user()->name,
                'amount' => $amount, 'balance_after' => $this->allowance->available($company->id),
                'note' => $data['note'] ?? null, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $this->audit->record($request->user(), 'company.quota_added', 'تم شحن رصيد '.$company->name.' بـ '.$amount.' وظائف.', ['company_id' => $company->id, 'amount' => $amount]);
        });

        return response()->json(['status' => 'success', 'data' => $company->quota()->first()]);
    }

    public function billingHistory(Request $request): JsonResponse
    {
        $data = $request->validate(['company_id' => ['nullable', 'integer', 'min:1'], 'per_page' => ['nullable', 'integer', 'between:1,100']]);
        $query = DB::table('quota_adjustments')->orderByDesc('id');
        if (isset($data['company_id'])) {
            $query->where('company_id', $data['company_id']);
        }

        return response()->json(['status' => 'success', 'data' => $query->paginate($request->integer('per_page', 20))]);
    }

    public function freezeCompany(Request $request, Company $company): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);
        DB::transaction(function () use ($request, $company, $data): void {
            $company = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            if ($company->frozen_at !== null) {
                return;
            }
            $company->update(['frozen_at' => now(), 'frozen_by' => $request->user()->id, 'freeze_reason' => $data['reason'] ?? 'Administrative freeze.']);
            $company->user->revokeCredentials();
            $company->user->notify(new WaslaAlert('تم تجميد حساب الشركة: '.$company->freeze_reason, 'company_frozen', $company->id));
            $this->audit->record($request->user(), 'company.frozen', 'تم تجميد شركة '.$company->name, ['company_id' => $company->id, 'reason' => $company->freeze_reason]);
        });

        return response()->json(['status' => 'success', 'data' => $company->fresh()]);
    }

    public function unfreezeCompany(Request $request, Company $company): JsonResponse
    {
        DB::transaction(function () use ($request, $company): void {
            $company = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            if ($company->frozen_at === null) {
                return;
            }
            $company->update(['frozen_at' => null, 'frozen_by' => null, 'freeze_reason' => null]);
            $this->audit->record($request->user(), 'company.unfrozen', 'تم إلغاء تجميد شركة '.$company->name, ['company_id' => $company->id]);
        });

        return response()->json(['status' => 'success', 'data' => $company->fresh()]);
    }

    public function reports(Request $request): JsonResponse
    {
        $request->validate(['status' => ['nullable', Rule::in(['pending', 'new', 'reviewing', 'resolved', 'dismissed'])], 'per_page' => ['nullable', 'integer', 'between:1,100']]);
        $query = AbuseReport::with('jobPost:id,company_id,title,status', 'jobPost.company:id,name', 'reporter:id,name', 'reportedUser:id,name');
        if ($request->input('status') === 'pending') {
            $query->whereIn('status', ['new', 'reviewing']);
        } elseif ($request->filled('status')) {
            $query->where('status', $request->input('status'));
        }

        return response()->json(['status' => 'success', 'data' => $query->latest('id')->paginate($request->integer('per_page', 25)),
            'pending_count' => AbuseReport::whereIn('status', ['new', 'reviewing'])->count()]);
    }

    public function pendingReports(Request $request): JsonResponse
    {
        $request->merge(['status' => 'pending']);

        return $this->reports($request);
    }

    public function reviewReport(Request $request, AbuseReport $report, JobModeration $moderation): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['reviewing', 'resolved', 'dismissed'])],
            'admin_note' => ['nullable', 'string', 'max:1000'], 'hide_job' => ['nullable', 'boolean']]);
        DB::transaction(function () use ($request, $report, $data, $moderation): void {
            if (($data['hide_job'] ?? false) && $report->jobPost) {
                Company::whereKey($report->jobPost->company_id)->lockForUpdate()->firstOrFail();
                JobPost::whereKey($report->job_post_id)->lockForUpdate()->firstOrFail();
            }
            $report = AbuseReport::whereKey($report->id)->lockForUpdate()->firstOrFail();
            $report->update(['status' => $data['status'], 'admin_note' => $data['admin_note'] ?? null]);
            if (($data['hide_job'] ?? false) && $report->jobPost) {
                $moderation->block($request->user(), $report->jobPost, $data['admin_note'] ?? $report->reason);
            }
            $this->audit->record($request->user(), 'report.'.$data['status'], 'تمت مراجعة البلاغ رقم '.$report->id, ['report_id' => $report->id]);
        }, 3);

        return response()->json(['status' => 'success', 'data' => $report->fresh()]);
    }

    public function dismissReport(Request $request, AbuseReport $report, JobModeration $moderation): JsonResponse
    {
        $request->merge(['status' => 'dismissed', 'hide_job' => false]);

        return $this->reviewReport($request, $report, $moderation);
    }

    public function deleteJob(Request $request, JobPost $job, JobModeration $moderation): JsonResponse
    {
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:1000']]);
        DB::transaction(function () use ($request, $job, $moderation, $data): void {
            $moderation->block($request->user(), $job, $data['reason'] ?? 'Removed by administration.', true);
            AbuseReport::where('job_post_id', $job->id)->whereIn('status', ['new', 'reviewing'])->update(['status' => 'resolved', 'admin_note' => $data['reason'] ?? 'Job removed by administration.']);
        });

        return response()->json(['status' => 'success', 'message' => 'Job removed from publication.']);
    }

    public function exportApplicants(JobPost $job): StreamedResponse
    {
        return response()->streamDownload(function () use ($job) {
            $stream = fopen('php://output', 'w');
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, ['application_id', 'job_id', 'seeker_id', 'seeker_name', 'status', 'match_score', 'applied_at']);
            $job->applications()->with('seeker:id,name')->orderBy('id')->chunk(250, function ($apps) use ($stream) {
                foreach ($apps as $app) {
                    // CSV formula injection protection for spreadsheet consumers.
                    $name = $app->seeker?->name ?? '';
                    if (preg_match('/^[\s]*[=+@\-]/u', $name)) {
                        $name = "'".$name;
                    }
                    fputcsv($stream, [$app->id, $app->job_post_id, $app->seeker_user_id, $name, $app->status, $app->match_score, $app->applied_at]);
                }
            });
            fclose($stream);
        }, 'wasla-job-'.$job->id.'-applicants.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
