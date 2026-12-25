<?php

namespace Database\Seeders;

use App\Models\SeekerReference;
use Illuminate\Database\Seeder;

class SeekerReferenceSeeder extends Seeder
{
    public function run(): void
    {
        SeekerReference::factory()->create();
    }
}
