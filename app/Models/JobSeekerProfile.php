<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class JobSeekerProfile extends Model
{
    public const PREFERENCE_KEYS = ['city', 'job_title', 'min_salary', 'alerts', 'job_type', 'employment_type'];

    protected $guarded = ['id'];

    protected $hidden = ['cv_disk', 'cv_path', 'cv_size', 'avatar_disk', 'avatar_path', 'avatar_size'];

    protected function casts(): array
    {
        return [
            'basic_info' => 'array', 'skills' => 'array', 'experience' => 'array', 'education' => 'array',
            'languages' => 'array', 'preferences' => 'array', 'is_public' => 'boolean', 'show_contact' => 'boolean',
            'portfolio' => 'array', 'certificates' => 'array', 'references' => 'array',
        ];
    }

    /** @return array<string, mixed> */
    public function allowedPreferences(): array
    {
        return array_intersect_key($this->preferences ?? [], array_flip(self::PREFERENCE_KEYS));
    }

    /** @return array<int, string> */
    public function skillNames(): array
    {
        return array_values(array_map(fn (mixed $skill): string => is_array($skill) ? $skill['name'] : $skill, $this->skills ?? []));
    }

    /** @return array<int, string> */
    public function languageNames(): array
    {
        return array_values(array_map(fn (mixed $language): string => is_array($language) ? $language['name'] : $language, $this->languages ?? []));
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
