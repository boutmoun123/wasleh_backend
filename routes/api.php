<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AdminDashboardController;
use App\Http\Controllers\Api\AdminEmployeeController;
use App\Http\Controllers\Api\ApplicationController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CandidateController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\DiscoveryController;
use App\Http\Controllers\Api\JobController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\ProfileEntryController;
use App\Http\Controllers\Api\RecommendationController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\SeekerDashboardController;
use App\Http\Controllers\Api\SubscriptionController;
use App\Http\Middleware\EnsureAccountActive;
use App\Http\Middleware\EnsureBrowserSessionIsCurrent;
use App\Http\Middleware\EnsurePublishingQuota;
use App\Http\Middleware\EnsureRole;
use App\Http\Middleware\TrackSiteVisit;
use App\Models\JobSeekerProfile;
use Illuminate\Support\Facades\Route;

Route::get('/health', fn () => response()->json(['status' => 'success', 'message' => 'WASLA Backend API is working']));

Route::prefix('auth')->group(function () {
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
    Route::post('/verify-otp', [AuthController::class, 'verifyOtp'])->middleware('throttle:otp-verify');
    Route::post('/resend-otp', [AuthController::class, 'resendOtp'])->middleware('throttle:otp-delivery');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:otp-delivery');
    Route::post('/verify-reset-otp', [AuthController::class, 'verifyPasswordResetOtp'])->middleware('throttle:password-reset');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:password-reset');
});

Route::post('/visits', [AdminDashboardController::class, 'visit'])->middleware('throttle:30,1')->middleware('feature:admin_dashboard');
Route::middleware(TrackSiteVisit::class)->group(function (): void {
    Route::get('/jobs', [JobController::class, 'index']);
    Route::get('/statistics', [DiscoveryController::class, 'statistics'])->middleware('feature:discovery');
    Route::get('/categories', [DiscoveryController::class, 'categories']);
    Route::get('/cities', [DiscoveryController::class, 'cities']);
    Route::get('/companies', [DiscoveryController::class, 'companies'])->middleware('feature:discovery');
    Route::get('/companies/{company}', [DiscoveryController::class, 'company'])->whereNumber('company')->middleware('feature:discovery');
    Route::get('/plans', [SubscriptionController::class, 'plans'])->middleware('feature:subscriptions');
    Route::get('/jobs/{job}', [JobController::class, 'publicShow'])->whereNumber('job');
});

Route::middleware(['auth:sanctum', EnsureBrowserSessionIsCurrent::class, EnsureAccountActive::class])->group(function () {
    Route::get('/profiles/{profile}/avatar', [ProfileEntryController::class, 'showAvatar'])->whereNumber('profile')->name('profiles.avatar')->middleware('feature:extended_profile');
    Route::get('/profiles/{profile}/{section}/{entry}/files/{file}', [ProfileEntryController::class, 'download'])->middleware('feature:extended_profile')
        ->whereNumber('profile')->whereIn('section', ['portfolio', 'certificates'])->name('profiles.files');
    Route::get('/user', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::post('/auth/logout-all', [AuthController::class, 'logoutAll']);
    Route::put('/auth/password', [AuthController::class, 'changePassword'])->middleware('throttle:password-change');
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::patch('/notifications/{id}/read', [NotificationController::class, 'markRead']);
    Route::post('/reports', [ReportController::class, 'store'])->middleware('throttle:5,1');

    Route::middleware(EnsureRole::class.':seeker')->prefix('seeker')->group(function () {
        Route::get('/dashboard', [SeekerDashboardController::class, 'show'])->middleware('feature:seeker_dashboard');
        Route::get('/saved-jobs', [SeekerDashboardController::class, 'savedJobs'])->middleware('feature:saved_jobs');
        Route::post('/saved-jobs/{job}', [SeekerDashboardController::class, 'saveJob'])->whereNumber('job')->middleware('feature:saved_jobs');
        Route::delete('/saved-jobs/{job}', [SeekerDashboardController::class, 'unsaveJob'])->whereNumber('job')->middleware('feature:saved_jobs');
        Route::post('/profile/basic-info', [ProfileEntryController::class, 'basicInfo']);
        Route::put('/profile/basic-info', [ProfileEntryController::class, 'basicInfo']);
        Route::post('/profile/avatar', [ProfileEntryController::class, 'avatar'])->middleware('throttle:uploads')->middleware('feature:extended_profile');
        Route::delete('/profile/avatar', [ProfileEntryController::class, 'deleteAvatar'])->middleware('feature:extended_profile');
        Route::get('/profile/{singleton}', [ProfileController::class, 'showSection'])->whereIn('singleton', ['basic-info', 'summary', 'preferences', 'privacy'])->name('seeker.profile.singleton');
        Route::put('/profile/{section}', [ProfileController::class, 'updateSection'])->whereIn('section', ['summary', 'preferences', 'privacy'])->name('seeker.profile.singleton.update');
        Route::get('/profile/{section}/{entry}', [ProfileEntryController::class, 'show'])->whereIn('section', array_keys(JobSeekerProfile::SECTIONS));
        Route::get('/profile/{section}', [ProfileEntryController::class, 'index'])->whereIn('section', array_keys(JobSeekerProfile::SECTIONS));
        Route::post('/profile/{section}', [ProfileEntryController::class, 'store'])->whereIn('section', array_keys(JobSeekerProfile::SECTIONS))
            ->middleware(['throttle:30,1', 'uploads.profile']);
        Route::put('/profile/{section}/{entry}', [ProfileEntryController::class, 'update'])->whereIn('section', array_keys(JobSeekerProfile::SECTIONS))->middleware('uploads.profile');
        Route::delete('/profile/{section}/{entry}', [ProfileEntryController::class, 'destroy'])->whereIn('section', array_keys(JobSeekerProfile::SECTIONS));
        Route::get('/profile', [ProfileController::class, 'show']);
        Route::put('/profile/section/{section}', [ProfileController::class, 'updateSection']);
        Route::post('/profile/parse-cv', [ProfileController::class, 'parseCv'])->middleware('throttle:uploads')->middleware('feature:cv_parsing');
        Route::get('/profile/ats-analysis', [ProfileController::class, 'atsAnalysis'])->middleware('feature:ats_analysis');
        Route::post('/profile/upload-cv', [ProfileController::class, 'uploadCv'])->middleware('throttle:uploads');
        Route::get('/profile/download-cv', [ProfileController::class, 'downloadCv']);
        Route::get('/profile/generate-cv', [ProfileController::class, 'generatePdf'])->middleware('feature:pdf_cv');
        Route::get('/recommendations', [RecommendationController::class, 'index'])->middleware('feature:recommendations');
        Route::get('/jobs/{job}/match', [RecommendationController::class, 'evaluate'])->middleware('feature:recommendations');
        Route::post('/jobs/{job}/apply', [ApplicationController::class, 'apply'])->middleware('throttle:10,1');
        Route::get('/applications', [ApplicationController::class, 'myApplications']);
        Route::patch('/applications/{application}/withdraw', [ApplicationController::class, 'withdraw']);
    });
    Route::middleware(EnsureRole::class.':employer')->prefix('employer')->group(function () {
        Route::get('/candidates/{profile}', [SeekerDashboardController::class, 'candidate'])->whereNumber('profile')->middleware('throttle:60,1')->middleware('feature:candidate_discovery');
        Route::get('/subscriptions', [SubscriptionController::class, 'mine'])->middleware('feature:subscriptions');
        Route::post('/subscriptions', [SubscriptionController::class, 'store'])->middleware('throttle:5,1')->middleware('feature:subscriptions');
        Route::delete('/subscriptions/{subscription}', [SubscriptionController::class, 'cancel'])->whereNumber('subscription')->middleware('feature:subscriptions');
        Route::get('/company', [CompanyController::class, 'show']);
        Route::put('/company', [CompanyController::class, 'save']);
        Route::post('/company/documents', [CompanyController::class, 'uploadDocument'])->middleware('throttle:uploads');
        Route::get('/company/documents/{document}', [CompanyController::class, 'downloadDocument']);
        Route::get('/candidates', [CandidateController::class, 'index'])->middleware('feature:candidate_discovery');
        Route::get('/jobs', [JobController::class, 'mineIndex']);
        Route::post('/jobs', [JobController::class, 'store']);
        Route::put('/jobs/{job}', [JobController::class, 'update']);
        Route::delete('/jobs/{job}', [JobController::class, 'destroy']);
        Route::post('/jobs/{job}/publish', [JobController::class, 'publish'])->middleware(EnsurePublishingQuota::class);
        Route::post('/jobs/{job}/pause', [JobController::class, 'pause']);
        Route::post('/jobs/{job}/close', [JobController::class, 'close']);
        Route::get('/jobs/{job}/applicants', [ApplicationController::class, 'applicants']);
        Route::patch('/applications/{application}/status', [ApplicationController::class, 'status']);
        Route::get('/applications/{application}/contact', [ApplicationController::class, 'contact']);
    });
    Route::middleware(EnsureRole::class.':admin')->prefix('admin')->group(function () {
        Route::middleware('can:admin.dashboard.view')->group(function (): void {
            Route::get('/dashboard/stats', [AdminDashboardController::class, 'show'])->middleware('feature:admin_dashboard');
            Route::get('/dashboard/export', [AdminDashboardController::class, 'export'])->middleware('feature:admin_dashboard')->middleware('feature:exports');
        });
        Route::middleware('can:admin.employees.manage')->group(function (): void {
            Route::apiResource('employees', AdminEmployeeController::class)->only(['index', 'store', 'update', 'destroy'])->middleware('feature:admin_employees');
        });
        Route::middleware('can:admin.categories.manage')->group(function (): void {
            Route::post('/categories', [DiscoveryController::class, 'saveCategory'])->middleware('feature:discovery');
            Route::put('/categories/{category}', [DiscoveryController::class, 'saveCategory'])->whereNumber('category')->middleware('feature:discovery');
            Route::delete('/categories/{category}', [DiscoveryController::class, 'deleteCategory'])->whereNumber('category')->middleware('feature:discovery');
        });
        Route::middleware('can:admin.plans.manage')->group(function (): void {
            Route::get('/plans', [SubscriptionController::class, 'adminPlans'])->middleware('feature:subscriptions');
            Route::post('/plans', [SubscriptionController::class, 'savePlan'])->middleware('feature:subscriptions');
            Route::put('/plans/{plan}', [SubscriptionController::class, 'savePlan'])->whereNumber('plan')->middleware('feature:subscriptions');
        });
        Route::middleware('can:admin.billing.manage')->group(function (): void {
            Route::get('/subscriptions', [SubscriptionController::class, 'index'])->middleware('feature:subscriptions');
            Route::patch('/subscriptions/{subscription}', [SubscriptionController::class, 'review'])->whereNumber('subscription')->middleware('feature:subscriptions');
            Route::post('/companies/{company}/quota', [AdminController::class, 'grantQuota']);
            Route::put('/companies/{company}/balance', [AdminController::class, 'grantQuota']);
            Route::get('/billing/history', [AdminController::class, 'billingHistory']);
        });
        Route::get('/companies', [AdminController::class, 'companies'])->middleware('can:admin.companies.view');
        Route::middleware('can:admin.verifications.review')->group(function (): void {
            Route::patch('/companies/{company}/verify', [AdminController::class, 'verifyCompany']);
            Route::get('/company-documents/{document}', [AdminController::class, 'downloadDocument'])->name('admin.company-documents.download');
            Route::get('/verifications/pending', [AdminController::class, 'pendingVerifications']);
            Route::put('/verifications/{document}/approve', [AdminController::class, 'approveVerification']);
            Route::put('/verifications/{document}/reject', [AdminController::class, 'rejectVerification']);
        });
        Route::middleware('can:admin.reports.review')->group(function (): void {
            Route::get('/reports/pending', [AdminController::class, 'pendingReports']);
            Route::get('/reports', [AdminController::class, 'reports']);
            Route::patch('/reports/{report}', [AdminController::class, 'reviewReport']);
            Route::put('/reports/{report}/dismiss', [AdminController::class, 'dismissReport']);
            Route::delete('/jobs/{job}', [AdminController::class, 'deleteJob']);
            Route::put('/companies/{company}/freeze', [AdminController::class, 'freezeCompany']);
            Route::put('/companies/{company}/unfreeze', [AdminController::class, 'unfreezeCompany']);
        });
        Route::get('/jobs/{job}/applicants/export', [AdminController::class, 'exportApplicants'])->middleware('can:admin.applicants.export')->middleware('feature:exports');
    });
});
