<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class SubscriptionController extends Controller
{
    public function plans(): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => DB::table('plans')->where('is_active', true)->orderBy('price_minor')->orderBy('id')->get()]);
    }

    public function adminPlans(): JsonResponse
    {
        return response()->json(['status' => 'success', 'data' => DB::table('plans')->orderBy('id')->paginate(20)]);
    }

    public function savePlan(Request $request, ?int $plan = null): JsonResponse
    {
        if ($plan !== null) {
            abort_unless(DB::table('plans')->where('id', $plan)->exists(), 404);
        }
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:3000'],
            'price_minor' => ['required', 'integer', 'between:0,1000000000'],
            'currency' => ['required', 'string', 'regex:/^[A-Z]{3}$/'],
            'duration_days' => ['required', 'integer', 'between:1,3660'],
            'post_quota' => ['required', 'integer', 'between:1,100000'],
            'is_active' => ['required', 'boolean'],
        ]);
        if ($plan === null) {
            $plan = DB::table('plans')->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
            $status = 201;
        } else {
            DB::table('plans')->where('id', $plan)->update($data + ['updated_at' => now()]);
            $status = 200;
        }

        return response()->json(['status' => 'success', 'data' => DB::table('plans')->find($plan)], $status);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['plan_id' => ['required', 'integer', 'exists:plans,id']]);
        $company = $request->user()->company;
        abort_unless($company && $company->isVerified(), 403, 'Verified company required.');
        $id = DB::transaction(function () use ($company, $data): int {
            DB::table('companies')->where('id', $company->id)->lockForUpdate()->first();
            $plan = DB::table('plans')->where('id', $data['plan_id'])->where('is_active', true)->lockForUpdate()->first();
            abort_unless($plan, 422, 'Plan is not available.');
            abort_if(DB::table('subscriptions')->where('company_id', $company->id)->where('status', 'pending')->exists(), 409, 'A subscription request is already pending.');

            return DB::table('subscriptions')->insertGetId([
                'company_id' => $company->id, 'plan_id' => $plan->id, 'status' => 'pending',
                'plan_snapshot' => json_encode((array) $plan, JSON_THROW_ON_ERROR),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        });

        return response()->json(['status' => 'success', 'data' => $this->serialize(DB::table('subscriptions')->find($id))], 201);
    }

    public function mine(Request $request): JsonResponse
    {
        return $this->listing($request->user()->company?->id ?? 0);
    }

    public function index(): JsonResponse
    {
        return $this->listing(null);
    }

    private function listing(?int $companyId): JsonResponse
    {
        $query = DB::table('subscriptions')->orderByDesc('id');
        if ($companyId !== null) {
            $query->where('company_id', $companyId);
        }
        $list = $query->paginate(20);
        $list->getCollection()->transform(fn (object $row): array => $this->serialize($row));

        return response()->json(['status' => 'success', 'data' => $list]);
    }

    public function review(Request $request, int $subscription): JsonResponse
    {
        $data = $request->validate(['status' => ['required', Rule::in(['active', 'rejected'])], 'note' => ['nullable', 'string', 'max:1000']]);
        DB::transaction(function () use ($request, $subscription, $data): void {
            $record = DB::table('subscriptions')->where('id', $subscription)->lockForUpdate()->first();
            abort_unless($record, 404);
            if ($record->status === $data['status']) {
                return;
            }
            abort_unless($record->status === 'pending', 409, 'This request has already been reviewed.');
            $snapshot = json_decode($record->plan_snapshot, true, flags: JSON_THROW_ON_ERROR);
            $update = ['status' => $data['status'], 'reviewed_by' => $request->user()->id, 'note' => $data['note'] ?? null, 'updated_at' => now()];
            if ($data['status'] === 'active') {
                $company = DB::table('companies')->where('id', $record->company_id)->first();
                abort_unless($company && $company->verification_status === 'verified' && $company->verified_at !== null && $company->frozen_at === null, 422, 'Company verification required.');
                $update += [
                    'starts_at' => now(), 'expires_at' => now()->addDays($snapshot['duration_days']),
                    'remaining_posts' => $snapshot['post_quota'],
                ];
            }
            DB::table('subscriptions')->where('id', $subscription)->update($update);
        });

        return response()->json(['status' => 'success', 'data' => $this->serialize(DB::table('subscriptions')->find($subscription))]);
    }

    public function cancel(Request $request, int $subscription): JsonResponse
    {
        DB::transaction(function () use ($request, $subscription): void {
            $record = DB::table('subscriptions')->where('id', $subscription)
                ->where('company_id', $request->user()->company?->id ?? 0)->lockForUpdate()->first();
            abort_unless($record, 404);
            abort_unless($record->status === 'pending', 409, 'Only pending requests can be cancelled.');
            DB::table('subscriptions')->where('id', $subscription)->update(['status' => 'cancelled', 'updated_at' => now()]);
        });

        return response()->json(['status' => 'success']);
    }

    /** @return array<string, mixed> */
    private function serialize(object $row): array
    {
        $data = (array) $row;
        $data['plan_snapshot'] = json_decode($row->plan_snapshot, true, flags: JSON_THROW_ON_ERROR);
        if ($row->status === 'active' && $row->expires_at <= now()->toDateTimeString()) {
            $data['status'] = 'expired';
        }

        return $data;
    }
}
