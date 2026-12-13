<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

class CompanyDocument extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['disk', 'path', 'reviewed_by', 'retirement_eligible_at'];

    protected function casts(): array
    {
        return ['retirement_eligible_at' => 'datetime', 'file_retired_at' => 'datetime'];
    }

    public static function retirementDeadline(): Carbon
    {
        return now()->addDays(max(1, config('wasla.company_document_retention_days')));
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function scopePendingVerification(Builder $query): Builder
    {
        return $query->where('review_status', 'pending')
            ->whereHas('company', fn (Builder $company) => $company->where('verification_status', 'pending')->whereNull('frozen_at'));
    }
}
