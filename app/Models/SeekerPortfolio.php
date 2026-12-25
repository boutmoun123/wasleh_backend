<?php

namespace App\Models;

class SeekerPortfolio extends ProfileEntry
{
    public const SECTION = 'portfolio';

    public const FIELDS = ['title', 'url', 'description', 'files'];

    protected function casts(): array
    {
        return ['files' => 'array'];
    }
}
