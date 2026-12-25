<?php

namespace Database\Seeders;

use App\Models\SeekerSkill;
use Illuminate\Database\Seeder;

class SeekerSkillSeeder extends Seeder
{
    public function run(): void
    {
        SeekerSkill::factory()->create();
    }
}
