<?php

namespace App\Policies;

use App\Enums\WorkspaceRole;
use App\Models\User;
use App\Services\Security\WorkspacePermissions;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;

/**
 * Role rules shared by everything that belongs to a workspace:
 * every member may look; Owners and Admins create, edit and delete; Operators also run backups,
 * downloads and checks ("operate"); Viewers only look.
 *
 * Super admins pass every check through the Gate::before hook in AppServiceProvider.
 */
abstract class WorkspaceResourcePolicy
{
    /**
     * The admin panel has its own access rule (User::canAccessPanel) and no workspace open.
     */
    public function before(User $user, string $ability): ?bool
    {
        return Filament::getCurrentPanel()?->getId() === 'admin' ? true : null;
    }

    public function viewAny(User $user): bool
    {
        return $this->role($user) !== null;
    }

    public function view(User $user, Model $record): bool
    {
        return $this->role($user, $record) !== null;
    }

    public function create(User $user): bool
    {
        return $this->role($user)?->canManageResources() ?? false;
    }

    public function update(User $user, Model $record): bool
    {
        return $this->role($user, $record)?->canManageResources() ?? false;
    }

    public function delete(User $user, Model $record): bool
    {
        return $this->update($user, $record);
    }

    public function deleteAny(User $user): bool
    {
        return $this->create($user);
    }

    public function replicate(User $user, Model $record): bool
    {
        return $this->update($user, $record);
    }

    public function reorder(User $user): bool
    {
        return $this->create($user);
    }

    /**
     * Run a backup, download one, run a check or send a test alert.
     */
    public function operate(User $user, ?Model $record = null): bool
    {
        return $this->role($user, $record)?->canOperate() ?? false;
    }

    /**
     * The workspace a record belongs to. Override for records that reach their workspace through a parent.
     */
    protected function workspaceIdOf(Model $record): ?int
    {
        $workspaceId = $record->getAttribute('workspace_id');

        return $workspaceId === null ? null : (int) $workspaceId;
    }

    /**
     * The user's role in the record's workspace, or in the open workspace when there is no record yet.
     */
    protected function role(User $user, ?Model $record = null): ?WorkspaceRole
    {
        if ($record === null) {
            return WorkspacePermissions::roleOf($user, Filament::getTenant()?->getKey());
        }

        return WorkspacePermissions::roleOf($user, $this->workspaceIdOf($record));
    }
}
