<?php

namespace App\Models;

class SeekerExperience extends ProfileEntry
{
    public const SECTION = 'experience';

    public const FIELDS = ['titleAr', 'titleEn', 'companyAr', 'companyEn', 'from', 'to', 'isCurrent', 'descAr', 'descEn', 'title', 'company', 'description', 'start_date', 'end_date', 'years', 'achievements'];

    protected function casts(): array
    {
        return ['is_current' => 'boolean', 'years' => 'float', 'achievements' => 'array'];
    }
}
