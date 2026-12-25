<?php

namespace Database\Seeders;

use App\Models\SeekerPortfolio;
use Illuminate\Database\Seeder;

class SeekerPortfolioSeeder extends Seeder
{
    public function run(): void
    {
        SeekerPortfolio::factory()->create();
    }
}
