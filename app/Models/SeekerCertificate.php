<?php

namespace App\Models;

class SeekerCertificate extends ProfileEntry
{
    public const SECTION = 'certificates';

    public const FIELDS = ['title', 'issuer', 'date', 'url', 'files'];

    protected function casts(): array
    {
        return ['files' => 'array'];
    }
}
