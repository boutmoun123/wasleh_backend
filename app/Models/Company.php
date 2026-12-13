<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class Company extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['verified_at' => 'datetime', 'frozen_at' => 'datetime'];
    }

    protected function website(): Attribute
    {
        return Attribute::get(fn (?string $value): ?string => $value !== null && Str::isUrl($value, ['http', 'https']) ? $value : null);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function jobs()
    {
        return $this->hasMany(JobPost::class);
    }

    public function quota()
    {
        return $this->hasOne(Quota::class);
    }

    public function documents()
    {
        return $this->hasMany(CompanyDocument::class);
    }

    public function isVerified(): bool
    {
        return $this->verification_status === 'verified' && $this->verified_at !== null && $this->frozen_at === null;
    }
}
