<?php

namespace Database\Seeders;

use App\Models\SeekerEducation;
use Illuminate\Database\Seeder;

class SeekerEducationSeeder extends Seeder
{
    public function run(): void
    {
        SeekerEducation::factory()->create();
    }
}
