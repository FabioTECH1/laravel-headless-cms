<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, HasUlids, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'is_admin',
        'can_access_admin',
        'must_change_password',
        'suspended_at',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_admin' => 'boolean',
            'can_access_admin' => 'boolean',
            'must_change_password' => 'boolean',
            'suspended_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $user) {
            if ($user->isDirty('suspended_at') || ($user->isDirty('can_access_admin') && ! $user->can_access_admin)) {
                $user->session_version = (int) $user->session_version + 1;
                $user->remember_token = null;
            }
        });
        static::updated(function (self $user) {
            if ($user->wasChanged('suspended_at')) {
                $user->tokens()->delete();
            }
        });
    }

    public function isPrivilegedAdmin(): bool
    {
        return ! $this->suspended_at && $this->is_admin && $this->hasRole('super-admin');
    }

    public function canAccessAdmin(): bool
    {
        return ! $this->suspended_at && ($this->is_admin || ($this->can_access_admin && $this->getAllPermissions()->contains(fn ($permission) => in_array($permission->name, ['view-content', 'create-content', 'edit-content', 'delete-content', 'publish-content', 'view-schema', 'create-schema', 'edit-schema', 'delete-schema', 'view-media', 'upload-media', 'edit-media', 'delete-media', 'view-users', 'create-users', 'edit-users', 'delete-users', 'view-settings', 'edit-settings', 'manage-api-tokens']))));
    }

    public function scopeActive($query)
    {
        return $query->whereNull('suspended_at');
    }

    public function scopeSuspended($query)
    {
        return $query->whereNotNull('suspended_at');
    }
}
