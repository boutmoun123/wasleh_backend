<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class JobSeekerProfile extends Model
{
    public const PREFERENCE_KEYS = ['city', 'job_title', 'min_salary', 'alerts', 'job_type', 'employment_type'];

    public const SECTIONS = [
        'experience' => 'experienceEntries',
        'education' => 'educationEntries',
        'skills' => 'skillEntries',
        'languages' => 'languageEntries',
        'certificates' => 'certificateEntries',
        'portfolio' => 'portfolioEntries',
        'references' => 'referenceEntries',
    ];

    protected $guarded = ['id', 'sections_migrated_at'];

    protected $hidden = ['sections_migrated_at', 'experienceEntries', 'educationEntries', 'skillEntries', 'languageEntries', 'certificateEntries', 'portfolioEntries', 'referenceEntries', 'cv_disk', 'cv_path', 'cv_size', 'avatar_disk', 'avatar_path', 'avatar_size'];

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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    protected static function booted(): void
    {
        static::creating(function (self $profile): void {
            if (! array_intersect_key($profile->getAttributes(), self::SECTIONS)) {
                $profile->sections_migrated_at = now();
            }
        });

        static::updating(function (self $profile): void {
            if ($profile->isDirty(array_keys(self::SECTIONS))) {
                throw new \LogicException('Use ProfileEntries to write repeatable sections.');
            }
        });
    }

    /** @param array<string,mixed> $fields */
    public function mergeBasicInfo(array $fields): void
    {
        foreach (['cvName' => 'cv_name', 'summaryAr' => 'summary_ar', 'summaryEn' => 'summary_en', 'titleAr' => 'job_title_ar', 'titleEn' => 'job_title_en'] as $alias => $key) {
            if (array_key_exists($alias, $fields)) {
                $fields[$key] = $fields[$alias];
            } elseif (array_key_exists($key, $fields)) {
                $fields[$alias] = $fields[$key];
            }
        }
        $this->basic_info = array_merge($this->basic_info ?? [], $fields);
    }

    public function entries(string $section): HasMany
    {
        return $this->{self::SECTIONS[$section]}();
    }

    /** @return list<array<string,mixed>|string> */
    private function sectionData(string $section, ?string $legacy): array
    {
        if (! $this->sections_migrated_at) {
            return $this->fromJson($legacy) ?? [];
        }

        return $this->{self::SECTIONS[$section]}->map(fn (ProfileEntry $entry): array => $entry->data())->all();
    }

    public function experienceEntries(): HasMany
    {
        return $this->hasMany(SeekerExperience::class, 'profile_id')->orderBy('sort_order')->orderBy('id');
    }

    /** @return list<array<string,mixed>|string> */
    public function getExperienceAttribute(?string $value): array
    {
        return $this->sectionData('experience', $value);
    }

    public function educationEntries(): HasMany
    {
        return $this->hasMany(SeekerEducation::class, 'profile_id')->orderBy('sort_order')->orderBy('id');
    }

    /** @return list<array<string,mixed>|string> */
    public function getEducationAttribute(?string $value): array
    {
        return $this->sectionData('education', $value);
    }

    public function skillEntries(): HasMany
    {
        return $this->hasMany(SeekerSkill::class, 'profile_id')->orderBy('sort_order')->orderBy('id');
    }

    /** @return list<array<string,mixed>|string> */
    public function getSkillsAttribute(?string $value): array
    {
        return $this->sectionData('skills', $value);
    }

    public function languageEntries(): HasMany
    {
        return $this->hasMany(SeekerLanguage::class, 'profile_id')->orderBy('sort_order')->orderBy('id');
    }

    /** @return list<array<string,mixed>|string> */
    public function getLanguagesAttribute(?string $value): array
    {
        return $this->sectionData('languages', $value);
    }

    public function certificateEntries(): HasMany
    {
        return $this->hasMany(SeekerCertificate::class, 'profile_id')->orderBy('sort_order')->orderBy('id');
    }

    /** @return list<array<string,mixed>|string> */
    public function getCertificatesAttribute(?string $value): array
    {
        return $this->sectionData('certificates', $value);
    }

    public function portfolioEntries(): HasMany
    {
        return $this->hasMany(SeekerPortfolio::class, 'profile_id')->orderBy('sort_order')->orderBy('id');
    }

    /** @return list<array<string,mixed>|string> */
    public function getPortfolioAttribute(?string $value): array
    {
        return $this->sectionData('portfolio', $value);
    }

    public function referenceEntries(): HasMany
    {
        return $this->hasMany(SeekerReference::class, 'profile_id')->orderBy('sort_order')->orderBy('id');
    }

    /** @return list<array<string,mixed>|string> */
    public function getReferencesAttribute(?string $value): array
    {
        return $this->sectionData('references', $value);
    }
}
