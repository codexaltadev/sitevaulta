<?php

namespace App\Filament\App\Pages;

use App\Enums\BackupRunStatus;
use App\Models\BackupPolicy;
use App\Models\BackupRun;
use App\Models\Workspace;
use App\Services\Backup\BackupRunEstimator;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Every backup running in the workspace right now, each with its stage, how far it has got and
 * when it should finish, plus what starts next and what just finished. Refreshes itself: every
 * few seconds while something runs, rarely when nothing does.
 */
class LiveBackups extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSignal;

    protected static string|UnitEnum|null $navigationGroup = 'Backup Management';

    protected static ?string $navigationLabel = 'Live Backups';

    protected static ?string $title = 'Live Backups';

    protected static ?string $slug = 'live-backups';

    protected static ?int $navigationSort = 0;

    protected string $view = 'filament.app.pages.live-backups';

    /**
     * Policies starting within this window are listed under "Up next".
     */
    private const UPCOMING_WINDOW_HOURS = 6;

    private const LIST_LIMIT = 8;

    public static function getNavigationBadge(): ?string
    {
        $workspace = Filament::getTenant();

        if (! $workspace instanceof Workspace) {
            return null;
        }

        $runningCount = $workspace->backupRuns()->whereIn('status', BackupRunStatus::inProgressCases())->count();

        return $runningCount > 0 ? (string) $runningCount : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'info';
    }

    public function getSubheading(): ?string
    {
        return 'Backups running right now, how far each one has got and when it should finish. This page updates by itself.';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getViewData(): array
    {
        /** @var Workspace $workspace */
        $workspace = Filament::getTenant();
        $estimator = app(BackupRunEstimator::class);

        $runningRuns = $workspace->backupRuns()
            ->with(['website', 'backupPolicy'])
            ->whereIn('status', BackupRunStatus::inProgressCases())
            ->oldest('started_at')
            ->get();

        $typicalDurations = $estimator->typicalDurations($runningRuns);

        $running = $runningRuns->map(fn (BackupRun $run): array => [
            'run' => $run,
            'estimate' => $estimator->estimate($run, $estimator->typicalDurationFor($run, $typicalDurations)),
        ]);

        $runningPolicyIds = $runningRuns->pluck('backup_policy_id');

        $waiting = $workspace->backupPolicies()
            ->with('website')
            ->whereNotNull('queued_at')
            ->whereNotIn('id', $runningPolicyIds)
            ->orderBy('queued_at')
            ->limit(self::LIST_LIMIT)
            ->get()
            ->map(fn (BackupPolicy $policy): array => [
                'policy' => $policy,
                'position' => $this->queuePosition($policy),
            ]);

        $upcoming = $workspace->backupPolicies()
            ->with('website')
            ->where('status', 'active')
            ->whereNull('queued_at')
            ->whereBetween('next_run_at', [now(), now()->addHours(self::UPCOMING_WINDOW_HOURS)])
            ->whereNotIn('id', $runningPolicyIds)
            ->orderBy('next_run_at')
            ->limit(self::LIST_LIMIT)
            ->get();

        $finishedQuery = $workspace->backupRuns()
            ->whereIn('status', [BackupRunStatus::Completed, BackupRunStatus::Failed, BackupRunStatus::Canceled])
            ->where('completed_at', '>=', now()->subDay());

        return [
            'running' => $running,
            'waiting' => $waiting,
            'upcoming' => $upcoming,
            'recentlyFinished' => (clone $finishedQuery)->with('website')->latest('completed_at')->limit(self::LIST_LIMIT)->get(),
            'summary' => [
                'running' => $runningRuns->count(),
                'waiting' => $waiting->count(),
                'upcoming' => $upcoming->count(),
                'completed' => (clone $finishedQuery)->where('status', BackupRunStatus::Completed)->count(),
                'failed' => (clone $finishedQuery)->where('status', BackupRunStatus::Failed)->count(),
            ],
            'pollInterval' => $runningRuns->isNotEmpty() || $waiting->isNotEmpty() ? '3s' : '30s',
            'timezone' => $workspace->timezone ?: 'UTC',
        ];
    }

    /**
     * Place in the line of backups waiting for a worker, across all workspaces, since they share workers.
     * Only a count leaves this query, so lifting the panel's tenant scope exposes no other workspace's data.
     */
    private function queuePosition(BackupPolicy $policy): int
    {
        return BackupPolicy::query()
            ->withoutGlobalScope(Filament::getCurrentOrDefaultPanel()->getTenancyScopeName())
            ->whereNotNull('queued_at')
            ->where('queued_at', '<=', $policy->queued_at)
            ->count();
    }
}
