<?php

namespace App\Models;

class SeekerReference extends ProfileEntry
{
    public const SECTION = 'references';

    public const FIELDS = ['name', 'position', 'company', 'phone', 'email'];
}
