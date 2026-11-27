<?php

namespace App\Services\Backup;

use App\Enums\BackupRunStatus;
use App\Models\BackupRun;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Estimates how far a running backup is and when it will finish. The main signal is how long the
 * same policy's recent backups took; when there is no history yet, the speed of the run so far is
 * used instead.
 */
class BackupRunEstimator
{
    /**
     * Completed runs older than this are not used to learn how long a policy's backups take.
     */
    private const HISTORY_DAYS = 30;

    /**
     * A speed-based estimate needs at least this much progress and time to be worth showing.
     */
    private const MIN_PERCENT_FOR_SPEED_ESTIMATE = 10;

    private const MIN_SECONDS_FOR_SPEED_ESTIMATE = 15;

    /**
     * Average duration of recent completed runs, in one query for all the given runs' policies.
     * Keyed "policyId:backupType", with "policyId:*" as the fallback across both backup types.
     *
     * @param  Collection<int, BackupRun>  $runs
     * @return array<string, int>
     */
    public function typicalDurations(Collection $runs): array
    {
        $policyIds = $runs->pluck('backup_policy_id')->filter()->unique()->values();

        if ($policyIds->isEmpty()) {
            return [];
        }

        $groups = BackupRun::query()
            ->whereIn('backup_policy_id', $policyIds)
            ->whereIn('status', BackupRunStatus::successfulCases())
            ->where('duration_seconds', '>', 0)
            ->where('completed_at', '>=', now()->subDays(self::HISTORY_DAYS))
            ->groupBy('backup_policy_id', 'backup_type')
            ->selectRaw('backup_policy_id, backup_type, AVG(duration_seconds) as average_seconds, COUNT(*) as run_count')
            ->toBase()
            ->get();

        $durations = [];

        foreach ($groups->groupBy('backup_policy_id') as $policyId => $policyGroups) {
            foreach ($policyGroups as $group) {
                $durations["{$policyId}:{$group->backup_type}"] = (int) round((float) $group->average_seconds);
            }

            $totalRuns = $policyGroups->sum('run_count');
            $weightedSeconds = $policyGroups->sum(fn (object $group): float => (float) $group->average_seconds * (int) $group->run_count);
            $durations["{$policyId}:*"] = (int) round($weightedSeconds / max(1, $totalRuns));
        }

        return $durations;
    }

    /**
     * @param  array<string, int>  $typicalDurations  From typicalDurations().
     */
    public function typicalDurationFor(BackupRun $run, array $typicalDurations): ?int
    {
        return $typicalDurations["{$run->backup_policy_id}:{$run->backup_type}"]
            ?? $typicalDurations["{$run->backup_policy_id}:*"]
            ?? null;
    }

    /**
     * @return array{percent: int, eta_seconds: int|null, finishes_at: CarbonImmutable|null, is_overdue: bool, basis: 'history'|'speed'|null}
     */
    public function estimate(BackupRun $run, ?int $typicalSeconds): array
    {
        $countedPercent = $run->progressPercent();
        $estimate = ['percent' => $countedPercent, 'eta_seconds' => null, 'finishes_at' => null, 'is_overdue' => false, 'basis' => null];

        if (! $run->status?->isInProgress() || ! $run->started_at) {
            return $estimate;
        }

        $now = CarbonImmutable::now('UTC');
        $elapsedSeconds = max(0, (int) $run->started_at->diffInSeconds($now));
        [$stageStart, $stageEnd] = $run->status->progressRange();

        if ($typicalSeconds !== null && $typicalSeconds > 0) {
            // Stages without a counter (packaging, uploading) move the bar by time so they don't look
            // stuck, but time can't push the bar out of the current stage. A real counter always wins.
            if (! $run->progress_total) {
                $timePercent = (int) floor($elapsedSeconds / $typicalSeconds * 100);
                $estimate['percent'] = min(max($timePercent, $stageStart), max($stageStart, $stageEnd - 1));
            }

            $estimate['is_overdue'] = $elapsedSeconds > $typicalSeconds;

            if (! $estimate['is_overdue']) {
                $estimate['eta_seconds'] = $typicalSeconds - $elapsedSeconds;
                $estimate['basis'] = 'history';
            }
        }

        if ($estimate['eta_seconds'] === null
            && $countedPercent >= self::MIN_PERCENT_FOR_SPEED_ESTIMATE
            && $elapsedSeconds >= self::MIN_SECONDS_FOR_SPEED_ESTIMATE) {
            $estimate['eta_seconds'] = (int) round($elapsedSeconds * (100 - $countedPercent) / $countedPercent);
            $estimate['basis'] = 'speed';
        }

        if ($estimate['eta_seconds'] !== null) {
            $estimate['finishes_at'] = $now->addSeconds($estimate['eta_seconds']);
        }

        return $estimate;
    }

    /**
     * Short human duration such as "45 sec", "12 min" or "1 h 20 min".
     */
    public static function formatDuration(int $seconds): string
    {
        if ($seconds < 60) {
            return max(1, $seconds).' sec';
        }

        $minutes = (int) round($seconds / 60);

        if ($minutes < 60) {
            return "{$minutes} min";
        }

        $hours = intdiv($minutes, 60);
        $remainingMinutes = $minutes % 60;

        return $remainingMinutes > 0 ? "{$hours} h {$remainingMinutes} min" : "{$hours} h";
    }
}
