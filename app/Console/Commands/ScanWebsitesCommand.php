<?php

namespace App\Console\Commands;

use App\Jobs\Security\ScanWebsiteForMalwareJob;
use App\Models\Website;
use App\Services\Settings\WorkspaceSettingsService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class ScanWebsitesCommand extends Command
{
    protected $signature = 'sitevaulta:scan-websites {--website= : Scan only this website id, whatever its schedule says} {--sync : Run the scans now instead of queueing them}';

    protected $description = 'Queue the daily read-only security scan for each website whose chosen hour has come round, in the workspace\'s own timezone.';

    public function handle(): int
    {
        $websites = $this->websitesDueNow();

        if ($websites->isEmpty()) {
            $this->info('No website is due for a security scan right now.');

            return self::SUCCESS;
        }

        foreach ($websites as $website) {
            if ($this->option('sync')) {
                (new ScanWebsiteForMalwareJob($website->id))->handle();
            } else {
                ScanWebsiteForMalwareJob::dispatch($website->id);
            }

            $this->line("Security scan queued for [{$website->domain}].");
        }

        $this->info("Queued {$websites->count()} security scan(s).");

        return self::SUCCESS;
    }

    /**
     * @return Collection<int, Website>
     */
    protected function websitesDueNow(): Collection
    {
        $query = Website::with('workspace')
            ->ownershipVerified()
            ->where('status', 'active');

        if ($websiteId = $this->option('website')) {
            return $query->whereKey((int) $websiteId)->get();
        }

        return $query
            ->where('security_scan_enabled', true)
            ->get()
            ->filter(fn (Website $website): bool => $this->isDue($website));
    }

    /**
     * Due when the local hour the owner chose has arrived and today's scan has not run yet. Checking the
     * date rather than a 24-hour gap keeps the scan on its chosen hour instead of drifting later each day.
     */
    protected function isDue(Website $website): bool
    {
        $timezone = $website->workspace
            ? (string) WorkspaceSettingsService::get($website->workspace, 'regional', 'timezone', 'UTC')
            : 'UTC';

        $localNow = Carbon::now($timezone);

        if ($localNow->hour !== (int) $website->security_scan_hour) {
            return false;
        }

        $lastScan = $website->last_security_scan_at;

        return $lastScan === null || ! $lastScan->copy()->timezone($timezone)->isSameDay($localNow);
    }
}
