<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class ProfileEntryRequest extends ProfileRequest
{
    protected function prepareForValidation(): void
    {
        if (in_array($this->input('isCurrent'), ['0', '1', 0, 1], true)) {
            $this->merge(['isCurrent' => $this->boolean('isCurrent')]);
        }
    }

    /** @return array<string,mixed> */
    protected function sectionRules(): array
    {
        $section = $this->route('section');
        self::ensureAvailable($section);
        $text = ['required', 'string', 'max:255'];
        $optional = ['nullable', 'string', 'max:255'];
        $rules = match ($section) {
            'experience' => [
                'titleAr' => $text, 'titleEn' => $text, 'companyAr' => $optional, 'companyEn' => $optional,
                'from' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
                'to' => ['exclude_if:isCurrent,true', 'required_unless:isCurrent,true', 'nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
                'isCurrent' => ['required', 'boolean'],
                'descAr' => ['nullable', 'string', 'max:2000'], 'descEn' => ['nullable', 'string', 'max:2000'],
            ],
            'education' => [
                'degreeAr' => $text, 'degreeEn' => $text, 'instAr' => $text, 'instEn' => $text,
                'majorAr' => $optional, 'majorEn' => $optional,
                'from' => ['required', 'integer', 'between:1950,2100'],
                'to' => ['exclude_if:isCurrent,true', 'required_unless:isCurrent,true', 'nullable', 'integer', 'between:1950,2100', 'gte:from'],
                'isCurrent' => ['required', 'boolean'],
            ],
            'skills' => ['name' => ['required', 'string', 'max:100'], 'level' => ['required', Rule::in(['مبتدئ', 'متوسط', 'متقدم', 'خبير'])]],
            'languages' => ['name' => ['required', 'string', 'max:100'], 'level' => ['required', Rule::in(['مبتدئ', 'متوسط', 'متقدم', 'لغة أم / طليق'])]],
            'portfolio' => [
                'title' => $text, 'url' => ['nullable', 'url:http,https', 'max:2048'],
                'description' => ['nullable', 'string', 'max:3000'],
                'media' => ['nullable', 'array', 'list', 'max:10'],
                'media.*' => ['required', 'file', 'mimes:jpg,jpeg,png,webp,mp4,webm,mov', 'max:20480'],
            ],
            'certificates' => [
                'title' => $text, 'issuer' => $text, 'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
                'url' => ['nullable', 'url:http,https', 'max:2048'],
                'certificateFile' => ['nullable', 'file', 'mimes:pdf,jpg,jpeg,png,docx', 'max:5120'],
            ],
            'references' => [
                'name' => $text, 'position' => $text, 'company' => $text,
                'phone' => ['nullable', 'string', 'max:30'], 'email' => ['nullable', 'email', 'max:255'],
            ],
        };
        if (in_array($section, ['portfolio', 'certificates'], true)) {
            $rules['removeFiles'] = ['nullable', 'array', 'max:10'];
            $rules['removeFiles.*'] = ['required', 'uuid', 'distinct'];
        }

        return $rules;
    }

    public static function ensureAvailable(string $section): void
    {
        if (in_array($section, ['portfolio', 'certificates', 'references'], true)) {
            abort_unless(config('features.extended_profile') === true, 404, 'Feature unavailable.');
        }
    }
}
