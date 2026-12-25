<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

abstract class ProfileRequest extends FormRequest
{
    /** @return array<string,mixed> */
    abstract protected function sectionRules(): array;

    /** @return array<string,mixed> */
    public function rules(): array
    {
        $rules = $this->sectionRules();
        foreach ($rules as $field => $constraints) {
            if (in_array('string', $constraints, true)) {
                $rules[$field][] = 'not_regex:/<\s*\/?\s*[a-z][^>]*>/i';
            }
        }

        return $rules;
    }
}
