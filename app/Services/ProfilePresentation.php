<?php

namespace App\Services;

use App\Models\JobSeekerProfile;
use Illuminate\Support\Str;

class ProfilePresentation
{
    /** @return array<string, mixed> */
    public function summary(JobSeekerProfile $profile): array
    {
        $basic = $profile->basic_info ?? [];
        $checks = [
            'professional_title' => filled($basic['job_title_ar'] ?? $basic['job_title_en'] ?? null),
            'summary' => filled($basic['summary_ar'] ?? $basic['summary_en'] ?? null),
            'location' => filled($basic['city'] ?? null),
            'skills' => count($profile->skills ?? []) > 0,
            'experience' => count($profile->experience ?? []) > 0,
            'education' => count($profile->education ?? []) > 0,
            'languages' => count($profile->languages ?? []) > 0,
            'avatar' => filled($profile->avatar_path),
            'portfolio' => count($profile->portfolio ?? []) >= 2,
            'certificates' => count($profile->certificates ?? []) > 0,
        ];

        if (config('features.extended_profile') !== true) {
            unset($checks['avatar'], $checks['portfolio'], $checks['certificates']);
        }

        return [
            'completion_percentage' => (int) round(count(array_filter($checks)) / count($checks) * 100),
            'strength_score' => (int) round(count(array_filter($checks)) / count($checks) * 100),
            'checks' => $checks,
            'missing_sections' => array_keys(array_filter($checks, fn (bool $present): bool => ! $present)),
            'recommendations' => array_values(array_filter([
                isset($checks['avatar']) && ! $checks['avatar'] ? 'أضف صورة شخصية احترافية.' : null,
                isset($checks['portfolio']) && ! $checks['portfolio'] ? 'أضف مشروعين على الأقل إلى معرض الأعمال.' : null,
                ! $checks['summary'] ? 'أكمل الملخص المهني.' : null,
                ! $checks['skills'] ? 'أضف مهاراتك ومستويات إتقانها.' : null,
                ! $checks['experience'] ? 'أضف خبراتك العملية.' : null,
                ! $checks['education'] ? 'أضف مؤهلاتك التعليمية.' : null,
                ! $checks['languages'] ? 'أضف اللغات ومستوياتها.' : null,
                isset($checks['certificates']) && ! $checks['certificates'] ? 'أضف شهاداتك ودوراتك.' : null,
                ! $checks['professional_title'] ? 'أضف المسمى المهني.' : null,
                ! $checks['location'] ? 'حدد مدينتك.' : null,
            ])),
        ];
    }

    /** @return array<string, mixed> */
    public function profile(JobSeekerProfile $profile, bool $includeContact = true): array
    {
        if ($profile->sections_migrated_at) {
            $profile->loadMissing(array_values(JobSeekerProfile::SECTIONS));
        }
        $data = $profile->only(['basic_info', 'experience', 'education', 'preferences', 'is_public', 'show_contact']);
        foreach (['basic_info', 'experience', 'education', 'preferences'] as $section) {
            $data[$section] ??= [];
        }
        $data['preferences'] = $profile->allowedPreferences();
        $data['id'] = $profile->id;
        $data['skills'] = $profile->skillNames();
        $data['languages'] = $profile->languageNames();
        $data['skill_details'] = $profile->skills ?? [];
        $data['language_details'] = $profile->languages ?? [];
        foreach (['portfolio', 'certificates'] as $section) {
            $data[$section] = array_map(fn (array $entry): array => self::entry($entry, $profile->id, $section), config('features.extended_profile') === true ? ($profile->$section ?? []) : []);
        }
        $data['references'] = array_map(function (array $entry) use ($includeContact): array {
            if (! $includeContact) {
                unset($entry['phone'], $entry['email']);
            }

            return $entry;
        }, config('features.extended_profile') === true ? ($profile->references ?? []) : []);
        $data['cv_uploaded'] = filled($profile->cv_path);
        $data['avatar_uploaded'] = config('features.extended_profile') === true && filled($profile->avatar_path);
        $data['avatar_url'] = $data['avatar_uploaded'] ? route('profiles.avatar', ['profile' => $profile->id]) : null;

        return array_merge($data, $this->summary($profile));
    }

    /** @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    public static function entry(array $entry, ?int $profileId = null, ?string $section = null): array
    {
        if (isset($entry['url']) && ! Str::isUrl($entry['url'], ['http', 'https'])) {
            $entry['url'] = null;
        }
        $entry['files'] = array_map(function (array $file) use ($entry, $profileId, $section): array {
            $data = array_intersect_key($file, array_flip(['id', 'name', 'mime', 'size']));
            if ($profileId !== null && $section !== null) {
                $data['download_url'] = route('profiles.files', ['profile' => $profileId, 'section' => $section, 'entry' => $entry['id'], 'file' => $file['id']]);
            }

            return $data;
        }, $entry['files'] ?? []);

        return $entry;
    }
}
