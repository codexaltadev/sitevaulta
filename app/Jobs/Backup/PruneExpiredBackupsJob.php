<?php

namespace App\Jobs\Backup;

use App\Enums\BackupRunStatus;
use App\Models\BackupChain;
use App\Models\BackupRun;
use App\Services\Notifications\WorkspaceAlertDispatcher;
use App\Services\Security\AuditLogService;
use App\Services\Storage\StorageAdapterManager;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Unique: one pruning pass waiting in the queue already covers everything, so more are dropped.
 */
class PruneExpiredBackupsJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Release the uniqueness lock after an hour even if the job was lost without running.
     */
    public int $uniqueFor = 3600;

    public function __construct()
    {
        // Deleting expired archives means a round trip to the customer's storage per file, so it belongs
        // with the other slow work rather than in front of a password reset.
        $this->onQueue((string) config('sitevaulta.queues.backups', 'backups'));
    }

    public function handle(): int
    {
        $prunedCount = 0;

        // Inspect chains where all runs have passed retention_expires_at
        $chains = BackupChain::with(['workspace', 'backupRuns.artifacts.storageConnection'])
            ->whereIn('status', ['sealed', 'active'])
            ->get();

        foreach ($chains as $chain) {
            // Never automatically delete files from customer storage if their trial/subscription is expired
            if (! $chain->workspace || ! $chain->workspace->hasActiveEntitlement()) {
                continue;
            }

            $unprunedRuns = $chain->backupRuns->where('is_pruned', false);
            if ($unprunedRuns->isEmpty()) {
                continue;
            }

            // Chain-Safe Dependency Rule:
            // If ANY incremental run in this chain has NOT yet expired, we CANNOT prune its Parent Full Backup or earlier incrementals!
            $hasActiveDependentRun = $unprunedRuns->contains(function (BackupRun $run): bool {
                return $run->retention_expires_at === null || $run->retention_expires_at->isFuture();
            });

            if ($hasActiveDependentRun) {
                continue;
            }

            // Also ensure there is at least one newer completed chain for the policy before deleting the last full backup
            $hasNewerCompletedFull = BackupRun::where('backup_policy_id', $chain->backup_policy_id)
                ->where('backup_chain_id', '>', $chain->id)
                ->where('backup_type', 'full')
                ->whereIn('status', BackupRunStatus::successfulCases())
                ->where('is_pruned', false)
                ->exists();

            if (! $hasNewerCompletedFull) {
                continue;
            }

            // Safe to prune entire expired chain
            $failures = [];

            foreach ($unprunedRuns as $run) {
                $runFullyDeleted = true;

                foreach ($run->artifacts as $artifact) {
                    $result = StorageAdapterManager::deleteArtifactFromStorage($artifact);

                    if (! $result['deleted']) {
                        // The file is still in the customer's storage, so the record has to stay and be retried.
                        $runFullyDeleted = false;
                        $failures[] = "{$artifact->file_name}: {$result['reason']}";
                        $artifact->update([
                            'verification_status' => 'deletion_failed',
                            'deletion_error' => $result['reason'],
                        ]);

                        continue;
                    }

                    $artifact->update(['verification_status' => 'deleted', 'deletion_error' => null]);
                }

                if (! $runFullyDeleted) {
                    continue;
                }

                $run->update(['is_pruned' => true]);
                $prunedCount++;
            }

            if ($failures !== []) {
                AuditLogService::log(
                    event: 'backup.chain.prune_failed',
                    auditable: $chain,
                    metadata: ['failures' => $failures],
                    workspaceId: $chain->workspace_id
                );

                WorkspaceAlertDispatcher::sendDatabaseNotificationToWorkspace(
                    workspace: $chain->workspace,
                    title: 'Expired backups could not be deleted from your storage',
                    body: 'They still take up space and will be retried: '.implode('; ', $failures),
                    status: 'warning'
                );

                continue;
            }

            $chain->update(['status' => 'expired']);

            AuditLogService::log(
                event: 'backup.chain.pruned',
                auditable: $chain,
                metadata: ['runs_pruned' => $unprunedRuns->count()],
                workspaceId: $chain->workspace_id
            );
        }

        return $prunedCount;
    }
}
