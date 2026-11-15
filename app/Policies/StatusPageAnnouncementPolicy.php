<?php

namespace App\Policies;

use App\Models\StatusPage;
use Illuminate\Database\Eloquent\Model;

/**
 * Workspace role rules for the StatusPageAnnouncement model, which belongs to its workspace through its status page.
 */
class StatusPageAnnouncementPolicy extends WorkspaceResourcePolicy
{
    protected function workspaceIdOf(Model $record): ?int
    {
        $workspaceId = StatusPage::query()->whereKey($record->getAttribute('status_page_id'))->value('workspace_id');

        return $workspaceId === null ? null : (int) $workspaceId;
    }
}
