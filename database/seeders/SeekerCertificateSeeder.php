<?php

namespace Database\Seeders;

use App\Models\SeekerCertificate;
use Illuminate\Database\Seeder;

class SeekerCertificateSeeder extends Seeder
{
    public function run(): void
    {
        SeekerCertificate::factory()->create();
    }
}
