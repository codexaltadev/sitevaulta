<?php

namespace App\Services\Backup;

use App\Enums\BackupRunStatus;
use App\Models\BackupRun;
use Carbon\CarbonImmutable;

/**
 * Writes the live progress of a running backup. Stage changes are saved at once; the item counter
 * is kept in memory and saved at most once every few seconds, so a site with 100k files costs a
 * handful of small UPDATEs instead of one per file.
 */
class BackupProgressReporter
{
    private int $itemsDone = 0;

    private ?CarbonImmutable $lastSavedAt = null;

    public function __construct(
        private BackupRun $run,
        private int $saveEverySeconds = 5,
    ) {}

    /**
     * Moves the run into a stage and resets the counter.
     *
     * @param  int|null  $expectedItems  How many items this stage is expected to process, null when unknown.
     * @param  array<string, mixed>  $attributes  Other run columns to save with the stage change.
     */
    public function enterStage(BackupRunStatus $status, ?int $expectedItems = null, array $attributes = []): void
    {
        $now = CarbonImmutable::now('UTC');
        $this->itemsDone = 0;
        $this->lastSavedAt = $now;

        $this->run->update([
            ...$attributes,
            'status' => $status,
            'stage_started_at' => $now,
            'progress_done' => 0,
            'progress_total' => $expectedItems !== null && $expectedItems > 0 ? $expectedItems : null,
            'progress_updated_at' => $now,
        ]);
    }

    /**
     * Counts processed items and saves the counter if the last save is old enough.
     */
    public function advance(int $items = 1): void
    {
        $this->reportDone($this->itemsDone + $items);
    }

    /**
     * Sets the counter to an absolute value, such as the bytes uploaded so far, with the same throttling.
     */
    public function reportDone(int $itemsDone): void
    {
        $this->itemsDone = $itemsDone;

        if ($this->lastSavedAt === null || $this->lastSavedAt->diffInSeconds(CarbonImmutable::now('UTC')) >= $this->saveEverySeconds) {
            $this->save();
        }
    }

    public function itemsDone(): int
    {
        return $this->itemsDone;
    }

    private function save(): void
    {
        $now = CarbonImmutable::now('UTC');
        $this->lastSavedAt = $now;

        BackupRun::query()->whereKey($this->run->getKey())->update([
            'progress_done' => $this->itemsDone,
            'progress_updated_at' => $now,
        ]);
    }
}
