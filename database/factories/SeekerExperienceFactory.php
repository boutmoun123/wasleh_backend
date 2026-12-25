<?php

namespace Database\Factories;

use App\Models\JobSeekerProfile;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class SeekerExperienceFactory extends Factory
{
    /** @return array<string,mixed> */
    public function definition(): array
    {
        return [
            'profile_id' => fn (): int => JobSeekerProfile::create(['user_id' => User::factory()->create(['role' => 'seeker', 'is_verified' => true])->id])->id,
            'entry_id' => (string) Str::uuid(), 'sort_order' => 0,
            'title_ar' => 'مطور', 'title_en' => 'Developer', 'from' => '2020-01-01', 'is_current' => true, 'title' => 'مطور',
        ];
    }
}
