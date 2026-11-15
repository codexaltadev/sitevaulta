<?php

namespace App\Console\Commands;

use App\Enums\BackupRunStatus;
use App\Enums\SubscriptionStatus;
use App\Jobs\Backup\ExecuteBackupRunJob;
use App\Jobs\Backup\PruneExpiredBackupsJob;
use App\Models\BackupPolicy;
use App\Models\BackupRun;
use App\Models\Subscription;
use App\Services\Billing\EntitlementService;
use Illuminate\Console\Command;

class DispatchScheduledBackupsCommand extends Command
{
    protected $signature = 'sitevaulta:dispatch-scheduled-backups {--sync : Execute jobs synchronously}';

    protected $description = 'Enforce 7-day trial expirations, dispatch due scheduled backups, and run chain-safe retention pruning.';

    /**
     * A run still "in progress" this long after it started outlived its job: the worker stopped (restart, crash,
     * deploy) without recording an end. Job timeout plus a margin for the worker to notice.
     */
    public const ABANDONED_AFTER_SECONDS = 7200 + 900;

    public function handle(): int
    {
        $now = now()->utc();

        // 0. Close runs a stopped worker left behind; otherwise they show as running forever and block "Run now".
        $abandonedRuns = BackupRun::query()
            ->whereIn('status', BackupRunStatus::inProgressCases())
            ->where('started_at', '<', $now->copy()->subSeconds(self::ABANDONED_AFTER_SECONDS))
            ->update([
                'status' => BackupRunStatus::Failed,
                'completed_at' => $now,
                'error_code' => 'WORKER_STOPPED',
                'error_message' => 'The backup worker stopped before this backup finished (restart or crash). The next scheduled run starts a new backup.',
            ]);

        // 1. Enforce 7-Day Free Trial Expirations
        $expiredTrials = Subscription::query()
            ->where('status', SubscriptionStatus::Trialing)
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '<=', $now)
            ->get();

        foreach ($expiredTrials as $subscription) {
            if ($subscription->workspace) {
                EntitlementService::checkAndExpireSubscription($subscription->workspace);
            }
        }

        // 2. Dispatch Due Active Backup Policies
        $duePolicies = BackupPolicy::query()
            ->with(['workspace', 'website'])
            ->where('status', 'active')
            ->where(function ($q) use ($now) {
                $q->whereNull('next_run_at')->orWhere('next_run_at', '<=', $now);
            })
            ->get();

        $dispatchedCount = 0;

        foreach ($duePolicies as $policy) {
            if (! EntitlementService::canExecutePolicy($policy)) {
                continue;
            }

            // Move the schedule forward when dispatching, not only when a run succeeds. Otherwise a
            // failing policy stays due and is dispatched again (and emails a failure) every minute.
            $policy->update(['next_run_at' => $now->copy()->addMinutes($policy->interval_minutes ?: 1440)]);

            if ($this->option('sync')) {
                ExecuteBackupRunJob::dispatchSync($policy->id, 'scheduled');
            } else {
                ExecuteBackupRunJob::dispatch($policy->id, 'scheduled');
            }

            $dispatchedCount++;
        }

        // One pruning pass per scheduler tick is enough; it covers every policy.
        if ($dispatchedCount > 0) {
            $this->option('sync') ? PruneExpiredBackupsJob::dispatchSync() : PruneExpiredBackupsJob::dispatch();
        }

        $this->info("Abandoned runs closed: {$abandonedRuns} | Expired trials enforced: {$expiredTrials->count()} | Dispatched backup policies: {$dispatchedCount}");

        return self::SUCCESS;
    }
}
