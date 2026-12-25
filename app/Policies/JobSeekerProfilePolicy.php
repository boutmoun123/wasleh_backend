<?php

namespace App\Policies;

use App\Models\JobSeekerProfile;
use App\Models\User;

class JobSeekerProfilePolicy
{
    public function manage(User $user, JobSeekerProfile $profile): bool
    {
        return $user->role === 'seeker' && $user->is_verified && $user->is_active && $user->id === $profile->user_id;
    }
}
