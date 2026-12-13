<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\JobPost;
use App\Models\User;
use App\Services\SiteVisits;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminDashboardController extends Controller
{
    public function visit(Request $request, SiteVisits $visits): JsonResponse
    {
        $visits->record($request);

        return response()->json(['status' => 'success']);
    }

    public function show(): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => $this->statistics()]);
    }

    /** @return array<string, mixed> */
    private function statistics(): array
    {
        $seekers = User::where('role', 'seeker')->where('is_verified', true)->where('is_active', true);
        $companies = Company::where('verification_status', 'verified')->whereNotNull('verified_at')->whereNull('frozen_at');
        $jobs = JobPost::visible();
        $visits = DB::table('site_visits');
        $todayVisits = (clone $visits)->where('visited_on', today()->toDateString())->count();
        $yesterdayVisits = (clone $visits)->where('visited_on', today()->subDay()->toDateString())->count();
        $activities = DB::table('admin_activities')->orderByDesc('id')->limit(10)->get()->map(function (object $activity): array {
            return [
                'id' => 'activity-'.$activity->id, 'text' => $activity->text, 'action' => $activity->action,
                'actor_name' => $activity->actor_name, 'created_at' => $activity->created_at,
            ];
        });
        $registrations = User::where('role', 'seeker')->latest('id')->limit(10)->get(['id', 'name', 'created_at'])->map(fn (User $user): array => [
            'id' => 'registration-'.$user->id, 'text' => 'تسجيل باحث عن عمل جديد: '.$user->name,
            'action' => 'seeker.registered', 'actor_name' => $user->name, 'created_at' => $user->created_at->toDateTimeString(),
        ]);
        $recent = $activities->concat($registrations)->sortByDesc('created_at')->take(10)->values()->map(function (array $activity): array {
            $activity['time'] = Carbon::parse($activity['created_at'])->locale('ar')->diffForHumans();

            return $activity;
        });

        return [
            'total_seekers' => (clone $seekers)->count(), 'verified_companies' => (clone $companies)->count(),
            'active_jobs' => (clone $jobs)->count(), 'daily_visits' => $todayVisits,
            'growth_percentages' => [
                'total_seekers' => $this->monthlyGrowth($seekers), 'verified_companies' => $this->monthlyGrowth($companies),
                'active_jobs' => $this->monthlyGrowth($jobs),
                'daily_visits' => $yesterdayVisits > 0 ? round(($todayVisits - $yesterdayVisits) / $yesterdayVisits * 100, 2) : null,
            ],
            'recent_activities' => $recent, 'trends' => $this->trends(),
            'visits_method' => 'daily_unique_ip_user_agent',
        ];
    }

    private function monthlyGrowth(Builder|QueryBuilder $query): ?float
    {
        $start = now()->startOfMonth();
        $current = (clone $query)->where('created_at', '>=', $start)->count();
        $previous = (clone $query)->where('created_at', '>=', $start->copy()->subMonth())->where('created_at', '<', $start)->count();

        return $previous > 0 ? round(($current - $previous) / $previous * 100, 2) : null;
    }

    /** @return list<array{date: string, seekers: int, companies: int, jobs: int, visits: int}> */
    private function trends(): array
    {
        $start = today()->subDays(29);
        $counts = [];
        foreach (['seekers' => User::where('role', 'seeker'), 'companies' => Company::query(), 'jobs' => JobPost::query()] as $key => $query) {
            $counts[$key] = $query->where('created_at', '>=', $start)->selectRaw('DATE(created_at) as day, COUNT(*) as total')->groupByRaw('DATE(created_at)')->pluck('total', 'day');
        }
        $counts['visits'] = DB::table('site_visits')->where('visited_on', '>=', $start->toDateString())->selectRaw('visited_on, COUNT(*) as total')->groupBy('visited_on')->pluck('total', 'visited_on');
        $rows = [];
        for ($date = $start->copy(); $date->lte(today()); $date->addDay()) {
            $day = $date->toDateString();
            $rows[] = ['date' => $day, 'seekers' => (int) ($counts['seekers'][$day] ?? 0), 'companies' => (int) ($counts['companies'][$day] ?? 0),
                'jobs' => (int) ($counts['jobs'][$day] ?? 0), 'visits' => (int) ($counts['visits'][$day] ?? 0)];
        }

        return $rows;
    }

    public function export(): StreamedResponse
    {
        $statistics = $this->statistics();

        return response()->streamDownload(function () use ($statistics): void {
            $stream = fopen('php://output', 'w');
            fwrite($stream, "\xEF\xBB\xBF");
            fputcsv($stream, ['metric', 'value'], ',', '"', '');
            foreach (['total_seekers', 'verified_companies', 'active_jobs', 'daily_visits'] as $metric) {
                fputcsv($stream, [$metric, $statistics[$metric]], ',', '"', '');
            }
            fclose($stream);
        }, 'wasla-dashboard-'.today()->toDateString().'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
