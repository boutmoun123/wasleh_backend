<?php

namespace Database\Seeders;

use App\Models\SeekerLanguage;
use Illuminate\Database\Seeder;

class SeekerLanguageSeeder extends Seeder
{
    public function run(): void
    {
        SeekerLanguage::factory()->create();
    }
}
