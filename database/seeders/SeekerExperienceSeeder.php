<?php

namespace Database\Seeders;

use App\Models\SeekerExperience;
use Illuminate\Database\Seeder;

class SeekerExperienceSeeder extends Seeder
{
    public function run(): void
    {
        SeekerExperience::factory()->create();
    }
}
