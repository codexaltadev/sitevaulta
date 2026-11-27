<?php

namespace App\Services\Security;

use App\Models\WebsiteScan;
use Carbon\CarbonImmutable;

/**
 * Writes a running scan's progress so the browser can show it. Stage changes are saved at once; the file
 * counter is kept in memory and saved at most once every few seconds, so a site with thousands of files
 * costs a handful of small UPDATEs instead of one per file.
 *
 * Mirrors BackupProgressReporter, and like it reports only real counts: no figure is shown until the work
 * has actually been counted.
 */
class ScanProgressReporter
{
    private int $filesDone = 0;

    private int $criticalSoFar = 0;

    private int $warningsSoFar = 0;

    private ?CarbonImmutable $lastSavedAt = null;

    public function __construct(
        private WebsiteScan $scan,
        private int $saveEverySeconds = 2,
    ) {}

    public function stage(string $stage): void
    {
        $this->scan->update([
            'status' => WebsiteScan::STATUS_RUNNING,
            'stage' => $stage,
            'progress_updated_at' => CarbonImmutable::now('UTC'),
        ]);
    }

    /**
     * How many files this scan will read, once that is actually known.
     */
    public function total(int $files): void
    {
        $this->filesDone = 0;
        $this->lastSavedAt = CarbonImmutable::now('UTC');

        $this->scan->update([
            'progress_total' => $files > 0 ? $files : null,
            'progress_done' => 0,
            'progress_updated_at' => $this->lastSavedAt,
        ]);
    }

    /**
     * How many files have been read, and what has been found so far, so the page can show a count rising
     * while the scan is still working rather than only at the end.
     */
    public function done(int $files, int $criticalSoFar = 0, int $warningsSoFar = 0): void
    {
        $this->filesDone = $files;
        $this->criticalSoFar = $criticalSoFar;
        $this->warningsSoFar = $warningsSoFar;

        if ($this->lastSavedAt === null || $this->lastSavedAt->diffInSeconds(CarbonImmutable::now('UTC')) >= $this->saveEverySeconds) {
            $this->save();
        }
    }

    public function flush(): void
    {
        $this->save();
    }

    private function save(): void
    {
        $now = CarbonImmutable::now('UTC');
        $this->lastSavedAt = $now;

        WebsiteScan::query()->whereKey($this->scan->getKey())->update([
            'progress_done' => $this->filesDone,
            'critical_count' => $this->criticalSoFar,
            'warnings_count' => $this->warningsSoFar,
            'progress_updated_at' => $now,
        ]);
    }
}
