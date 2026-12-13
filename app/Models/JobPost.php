<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class JobPost extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['skills_required' => 'array', 'requirements' => 'array', 'published_at' => 'datetime',
            'closed_at' => 'datetime', 'expires_at' => 'date', 'moderated_at' => 'datetime'];
    }

    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    public function applications()
    {
        return $this->hasMany(Application::class);
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('status', 'active')->whereNull('moderated_at')
            ->whereHas('company', fn (Builder $company) => $company->whereNull('frozen_at')->where('verification_status', 'verified')->whereNotNull('verified_at'))
            ->where(fn (Builder $query) => $query->whereNull('expires_at')->orWhereDate('expires_at', '>=', today()));
    }
}
