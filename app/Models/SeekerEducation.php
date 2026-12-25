<?php

namespace App\Models;

class SeekerEducation extends ProfileEntry
{
    protected $table = 'seeker_educations';

    public const SECTION = 'education';

    public const FIELDS = ['degreeAr', 'degreeEn', 'instAr', 'instEn', 'majorAr', 'majorEn', 'from', 'to', 'isCurrent', 'degree', 'institution', 'field', 'year'];

    protected function casts(): array
    {
        return ['from' => 'integer', 'to' => 'integer', 'is_current' => 'boolean', 'year' => 'integer'];
    }
}
