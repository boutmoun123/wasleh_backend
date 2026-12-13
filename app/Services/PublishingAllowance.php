<?php

namespace App\Services;

use App\Models\Quota;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PublishingAllowance
{
    private function activeSubscriptions(int $companyId): Builder
    {
        return DB::table('subscriptions')->where('company_id', $companyId)->where('status', 'active')
            ->where('starts_at', '<=', now())->where('expires_at', '>', now());
    }

    public function available(int $companyId): int
    {
        return (int) Quota::where('company_id', $companyId)->value('available_posts')
            + (int) $this->activeSubscriptions($companyId)->sum('remaining_posts');
    }

    public function consume(int $companyId): void
    {
        $subscription = $this->activeSubscriptions($companyId)->where('remaining_posts', '>', 0)
            ->orderBy('expires_at')->orderBy('id')->lockForUpdate()->first();
        if ($subscription) {
            DB::table('subscriptions')->where('id', $subscription->id)->decrement('remaining_posts');

            return;
        }
        $quota = Quota::where('company_id', $companyId)->lockForUpdate()->first();
        if (! $quota || $quota->available_posts < 1) {
            throw ValidationException::withMessages(['quota' => ['No available publishing quota.']]);
        }
        $quota->decrement('available_posts');
    }
}
