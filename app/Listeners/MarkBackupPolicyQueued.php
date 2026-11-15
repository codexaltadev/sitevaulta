<?php

namespace App\Listeners;

use App\Jobs\Backup\ExecuteBackupRunJob;
use App\Models\BackupPolicy;
use Illuminate\Queue\Events\JobQueued;

/**
 * Remembers when a backup was pushed to the queue, whoever dispatched it (scheduler, "Run now",
 * deploy webhook, admin retry), so the Live Backups page can show it while it waits for a worker.
 */
class MarkBackupPolicyQueued
{
    public function handle(JobQueued $event): void
    {
        if (! $event->job instanceof ExecuteBackupRunJob) {
            return;
        }

        BackupPolicy::query()
            ->whereKey($event->job->backupPolicyId)
            ->whereNull('queued_at')
            ->update(['queued_at' => now()->utc()]);
    }
}
