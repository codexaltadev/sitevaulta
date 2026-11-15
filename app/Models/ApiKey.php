<?php

namespace App\Models;

use App\Enums\WorkspaceRole;
use Database\Factories\ApiKeyFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * A key a workspace gives to its own scripts and integrations for the /api/v1 endpoints.
 * It acts with the role it was created with (Viewer, Operator or Admin, never Owner).
 */
class ApiKey extends Model
{
    /** @use HasFactory<ApiKeyFactory> */
    use HasFactory;

    public const TOKEN_PREFIX = 'svk_';

    /**
     * Roles a key may carry: billing and team management stay with people.
     *
     * @var list<WorkspaceRole>
     */
    public const ASSIGNABLE_ROLES = [WorkspaceRole::Viewer, WorkspaceRole::Operator, WorkspaceRole::Admin];

    protected $fillable = [
        'workspace_id',
        'created_by_user_id',
        'name',
        'role',
        'token_hash',
        'token_prefix',
        'last_used_at',
        'revoked_at',
    ];

    protected $hidden = [
        'token_hash',
    ];

    protected function casts(): array
    {
        return [
            'role' => WorkspaceRole::class,
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * Creates a key and returns it with its plain-text token, which is not stored and cannot be shown again.
     *
     * @return array{0: self, 1: string}
     */
    public static function issue(Workspace $workspace, string $name, WorkspaceRole $role, ?User $createdBy = null): array
    {
        $plainToken = self::TOKEN_PREFIX.Str::random(40);

        $apiKey = self::query()->create([
            'workspace_id' => $workspace->id,
            'created_by_user_id' => $createdBy?->id,
            'name' => $name,
            'role' => $role,
            'token_hash' => self::hashToken($plainToken),
            'token_prefix' => substr($plainToken, 0, 12),
        ]);

        return [$apiKey, $plainToken];
    }

    /**
     * The active key matching a plain-text token, or null for an unknown or revoked one.
     */
    public static function findActiveByToken(string $plainToken): ?self
    {
        if (! str_starts_with($plainToken, self::TOKEN_PREFIX)) {
            return null;
        }

        return self::query()
            ->active()
            ->where('token_hash', self::hashToken($plainToken))
            ->with('workspace')
            ->first();
    }

    public static function hashToken(string $plainToken): string
    {
        return hash('sha256', $plainToken);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->whereNull('revoked_at');
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}
