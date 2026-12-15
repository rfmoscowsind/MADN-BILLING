<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    use HasUuids;

    protected $attributes = ['auth_version' => 1];

    protected $fillable = ['name', 'phone', 'email', 'password'];

    protected $hidden = ['password', 'remember_token', 'mfa_secret', 'mfa_last_step', 'mfa_recovery_hashes', 'auth_version'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'mfa_secret' => 'encrypted',
            'mfa_last_step' => 'integer',
            'mfa_recovery_hashes' => 'array',
            'auth_version' => 'integer',
        ];
    }
}
