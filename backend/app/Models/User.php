<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    use HasApiTokens, HasFactory, Notifiable, SoftDeletes;

    protected $fillable = [
        'name',
        'email',
        'password',
        'role_id',
        'manager_id',
        'status',
        'last_login_at',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'last_login_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    public function role(): BelongsTo
    {
        return $this->belongsTo(Role::class);
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function subordinates(): HasMany
    {
        return $this->hasMany(User::class, 'manager_id');
    }

    public function senderIdentities(): BelongsToMany
    {
        return $this->belongsToMany(SenderIdentity::class, 'user_sender_assignments')
            ->withPivot('is_default')
            ->withTimestamps();
    }

    public function campaigns(): HasMany
    {
        return $this->hasMany(Campaign::class);
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class, 'owner_id');
    }

    public function isSuperAdmin(): bool
    {
        return $this->role?->name === 'super_admin';
    }

    public function isManager(): bool
    {
        return $this->role?->name === 'manager';
    }

    public function isEmployee(): bool
    {
        return $this->role?->name === 'employee';
    }

    public function hasRole(string|array $roles): bool
    {
        $roles = (array) $roles;
        return in_array($this->role?->name, $roles, true);
    }

    /**
     * Owner ids this user may read and change.
     * Null means every user (super admin).
     *
     * @return array<int>|null
     */
    public function accessibleOwnerIds(): ?array
    {
        if ($this->isSuperAdmin()) {
            return null;
        }

        if ($this->isManager()) {
            return User::query()
                ->where('manager_id', $this->id)
                ->pluck('id')
                ->push($this->id)
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        return [(int) $this->id];
    }

    public function canManageRecord(?int $ownerId): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        if ($ownerId === null) {
            return false;
        }

        $ids = $this->accessibleOwnerIds();

        return $ids !== null && in_array($ownerId, $ids, true);
    }
}
