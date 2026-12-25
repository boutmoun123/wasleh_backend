<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

abstract class ProfileEntry extends Model
{
    use HasFactory;

    protected $hidden = ['profile_id', 'files'];

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public function profile(): BelongsTo
    {
        return $this->belongsTo(JobSeekerProfile::class);
    }

    /** @param array<string,mixed> $values */
    public function setFields(array $values): void
    {
        foreach (static::FIELDS as $key) {
            $this->setAttribute(Str::snake($key), $values[$key] ?? null);
        }
    }

    /** @return array<string,mixed> */
    public function data(): array
    {
        $values = ['id' => $this->entry_id];
        foreach (static::FIELDS as $key) {
            $values[$key] = $this->getAttribute(Str::snake($key));
        }

        return $values + ['files' => []];
    }
}
