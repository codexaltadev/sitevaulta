<?php

namespace App\Services\Security;

use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Models\Workspace;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;

/**
 * Answers "what role does this user have in this workspace?". The workspace owner is always an Owner;
 * everyone else gets the role stored on their membership, or none when they are not a member.
 */
class WorkspacePermissions
{
    public static function roleOf(?User $user, Workspace|int|null $workspace): ?WorkspaceRole
    {
        if ($user === null || $workspace === null) {
            return null;
        }

        $userId = (int) $user->getKey();
        $workspaceId = (int) ($workspace instanceof Workspace ? $workspace->getKey() : $workspace);

        // Tables check the same few abilities for every row: look the role up once per request (keyed by the two ids).
        return once(fn (): ?WorkspaceRole => self::lookUpRole($userId, $workspaceId));
    }

    /**
     * The signed-in user's role in the workspace open in the app panel.
     */
    public static function currentRole(): ?WorkspaceRole
    {
        $user = auth()->user();
        $workspace = Filament::getTenant();

        return $user instanceof User && $workspace instanceof Workspace ? self::roleOf($user, $workspace) : null;
    }

    private static function lookUpRole(int $userId, int $workspaceId): ?WorkspaceRole
    {
        $ownerId = Workspace::query()->whereKey($workspaceId)->value('owner_id');

        if ($ownerId !== null && (int) $ownerId === $userId) {
            return WorkspaceRole::Owner;
        }

        $membership = DB::table('workspace_user')
            ->where('workspace_id', $workspaceId)
            ->where('user_id', $userId)
            ->first(['role']);

        if ($membership === null) {
            return null;
        }

        // A membership with a missing or unknown role gets the least access, never more.
        return WorkspaceRole::tryFrom((string) $membership->role) ?? WorkspaceRole::Viewer;
    }
}
