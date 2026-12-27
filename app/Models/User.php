<?php

namespace App\Models;

use App\Enums\EmploymentType;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use App\Services\PermissionService;
use App\Models\Concerns\LogsActivity;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, LogsActivity, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'voice_name',
        'email',
        'password',
        'phone',
        'employment_type',
        'work_location_id',
        'telegram_user_id',
        'is_active',
        'desk_limit',
        'desk_hold_limit',
        'desk_timer_minutes',
        'desk_extend_minutes',
        'desk_extend_daily_limit',
        'desk_voice',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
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
            'is_active' => 'boolean',
            'view_only' => 'boolean',
            'desk_voice' => 'boolean',
            'last_seen_at' => 'datetime',
            'two_factor_confirmed_at' => 'datetime',
            'employment_type' => EmploymentType::class,
        ];
    }

    /** Rider calls: the hotline permission, or access to an active Rider line channel. Once per request. */
    public function handlesRiders(): bool
    {
        return $this->handlesRidersCache ??= $this->can('hotline.view')
            || $this->chatChannels()->where('chat_channels.is_active', true)->where('chat_channels.type', ChatChannel::RIDER)->exists();
    }

    private ?bool $handlesRidersCache = null;

    /** Communication channels this person handles (chats, and the rider line). */
    public function chatChannels(): \Illuminate\Database\Eloquent\Relations\BelongsToMany
    {
        return $this->belongsToMany(ChatChannel::class);
    }

    public function workLocation(): BelongsTo
    {
        return $this->belongsTo(Location::class, 'work_location_id');
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_roles')
            ->withPivot(['id', 'starts_at', 'expires_at', 'assigned_by', 'reason'])
            ->withTimestamps();
    }

    public function hasPermission(string $key): bool
    {
        return app(PermissionService::class)->for($this)->allows($key);
    }

    /** own | team | all, or null when not allowed. */
    public function permissionScope(string $key): ?string
    {
        return app(PermissionService::class)->for($this)->scope($key);
    }

    /** Where this person lands after login and on "/": the owner on the Dashboard, managers (who see everyone's orders)
     *  on Order activity, staff who work orders on Order management, packers on Packaging, anyone else on the Dashboard. */
    public function homeUrl(): string
    {
        return match (true) {
            $this->isOwner() => route('dashboard'),
            $this->can('orders.reassign') => route('orders.activity'),
            $this->can('orders.edit') => route('desk.index'),
            $this->can('packaging.view') => route('packaging.index'),
            default => route('dashboard'),
        };
    }

    public function isOwner(): bool
    {
        return app(PermissionService::class)->for($this)->isOwner;
    }

    public function canSeeField(string $field): bool
    {
        return ! app(PermissionService::class)->for($this)->hides($field);
    }
}
