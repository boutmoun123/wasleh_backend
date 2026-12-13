<?php

namespace App\Models;

use App\Services\AdminAccess;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = ['name', 'email', 'phone', 'password'];

    protected $attributes = ['is_active' => true];

    protected $hidden = [
        'password', 'remember_token', 'otp_code', 'otp_expires_at', 'otp_attempts',
        'otp_delivery_value', 'registration_password_confirm', 'session_version',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed', 'is_verified' => 'boolean',
            'otp_expires_at' => 'datetime', 'email_verified_at' => 'datetime',
            'is_active' => 'boolean', 'last_login_at' => 'datetime',
            'otp_delivery_value' => 'encrypted', 'registration_password_confirm' => 'boolean', 'session_version' => 'integer',
        ];
    }

    public function revokeCredentials(): void
    {
        $this->increment('session_version');
        $this->tokens()->delete();
    }

    public function scopeForAuthEmail(Builder $query, string $normalizedEmail): Builder
    {
        if ($query->getConnection()->getDriverName() === 'mysql') {
            return $query->where('email', $normalizedEmail);
        }

        return $query->whereRaw('LOWER(email) = ?', [$normalizedEmail]);
    }

    /** @return list<string> */
    public function adminPermissions(): array
    {
        return $this->role === 'admin' && $this->is_active && $this->is_verified
            ? AdminAccess::permissions($this->admin_role) : [];
    }

    public function company()
    {
        return $this->hasOne(Company::class);
    }

    public function seekerProfile()
    {
        return $this->hasOne(JobSeekerProfile::class);
    }

    public function applications()
    {
        return $this->hasMany(Application::class, 'seeker_user_id');
    }
}
