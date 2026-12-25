<?php

namespace App\Http\Requests;

use App\Models\JobSeekerProfile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class ProfileSectionRequest extends ProfileRequest
{
    /** @return array<string,mixed> */
    protected function sectionRules(): array
    {
        $section = $this->route('section');
        if (! in_array($section, ['basic-info', 'skills', 'experience', 'education', 'languages', 'preferences', 'privacy', 'summary'], true)) {
            abort(response()->json(['status' => 'error', 'message' => 'Unknown profile section.'], 404));
        }
        if ($section === 'summary' && ! $this->hasAny(['summaryAr', 'summaryEn'])) {
            return ['summaryAr' => ['present']];
        }

        return match ($section) {
            'summary' => [
                'summaryAr' => ['nullable', 'string', 'max:3000'],
                'summaryEn' => ['nullable', 'string', 'max:3000'],
            ],
            'basic-info' => [
                'first_name' => ['required', 'string', 'max:100'], 'last_name' => ['nullable', 'string', 'max:100'],
                'country' => ['nullable', 'string', 'max:100'], 'city' => ['nullable', 'string', 'max:100'],
                'gender' => ['nullable', Rule::in(['male', 'female', 'other', 'prefer_not_to_say'])],
                'job_title_ar' => ['required', 'string', 'max:255'], 'job_title_en' => ['nullable', 'string', 'max:255'],
                'summary_ar' => ['nullable', 'string', 'max:3000'], 'summary_en' => ['nullable', 'string', 'max:3000'],
            ],
            'skills' => ['skills' => ['required', 'array', 'list', 'max:100'], 'skills.*' => ['required', 'string', 'max:100']],
            'experience' => ['experience' => ['required', 'array', 'list', 'max:40'], 'experience.*.title' => ['required', 'string', 'max:255'],
                'experience.*' => ['required', 'array:title,company,years,start_date,end_date,description,achievements'],
                'experience.*.company' => ['nullable', 'string', 'max:255'], 'experience.*.years' => ['required', 'numeric', 'min:0', 'max:70'],
                'experience.*.start_date' => ['nullable', 'date_format:Y-m'], 'experience.*.end_date' => ['nullable', 'date_format:Y-m'],
                'experience.*.description' => ['nullable', 'string', 'max:2000'],
                'experience.*.achievements' => ['nullable', 'array', 'max:10'],
                'experience.*.achievements.*' => ['string', 'max:300']],
            'education' => ['education' => ['required', 'array', 'list', 'max:30'], 'education.*.degree' => ['required', 'string', 'max:255'],
                'education.*' => ['required', 'array:degree,institution,field,year'],
                'education.*.institution' => ['nullable', 'string', 'max:255'], 'education.*.field' => ['nullable', 'string', 'max:255'],
                'education.*.year' => ['nullable', 'integer', 'between:1950,2100']],
            'languages' => ['languages' => ['required', 'array', 'list', 'max:30'], 'languages.*' => ['required', 'string', 'max:100']],
            'preferences' => ['preferences' => ['required', 'array:'.implode(',', JobSeekerProfile::PREFERENCE_KEYS)], 'preferences.city' => ['nullable', 'string', 'max:100'],
                'preferences.job_title' => ['nullable', 'string', 'max:255'], 'preferences.min_salary' => ['nullable', 'integer', 'min:0'],
                'preferences.alerts' => ['nullable', 'boolean'], 'preferences.job_type' => ['nullable', Rule::in(['onsite', 'remote', 'hybrid'])],
                'preferences.employment_type' => ['nullable', Rule::in(['full_time', 'part_time', 'contract', 'internship'])]],
            'privacy' => ['is_public' => ['required', 'boolean'], 'show_contact' => ['required', 'boolean']],
        };
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty() || $this->route('section') !== 'experience') {
                return;
            }
            foreach ($this->input('experience') as $index => $item) {
                if (isset($item['start_date'], $item['end_date']) && $item['end_date'] < $item['start_date']) {
                    $validator->errors()->add("experience.$index.end_date", 'The end date must be on or after the start date.');
                }
            }
        }];
    }
}
