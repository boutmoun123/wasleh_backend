<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class BasicInfoRequest extends ProfileRequest
{
    /** @return array<string,mixed> */
    protected function sectionRules(): array
    {
        return [
            'cvName' => ['required', 'string', 'max:255'],
            'jobType' => ['required', Rule::in(['fulltime', 'parttime', 'remote'])],
            'country' => ['nullable', 'string', 'max:100'],
            'city' => ['nullable', 'string', 'max:100'],
            'titleAr' => ['required', 'string', 'max:255'],
            'titleEn' => ['nullable', 'string', 'max:255'],
            'summaryAr' => ['nullable', 'string', 'max:3000'],
            'summaryEn' => ['nullable', 'string', 'max:3000'],
        ];
    }
}
