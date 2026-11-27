<?php

namespace App\Filament\App\Pages;

use App\Models\Website;
use App\Models\WebsiteScan;
use App\Models\Workspace;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use UnitEnum;

/**
 * Every security scan in the workspace: the ones running right now with how far they have got, and what
 * recent ones found. Refreshes itself quickly while a scan runs and rarely when none does.
 */
class SecurityScans extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Security';

    protected static ?string $navigationLabel = 'Security Scans';

    protected static ?string $title = 'Security Scans';

    protected static ?string $slug = 'security-scans';

    protected static ?int $navigationSort = 0;

    protected string $view = 'filament.app.pages.security-scans';

    private const HISTORY_LIMIT = 12;

    public static function getNavigationBadge(): ?string
    {
        $running = self::runningCountFor(Filament::getTenant());

        return $running > 0 ? (string) $running : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'info';
    }

    private static function runningCountFor(mixed $workspace): int
    {
        if (! $workspace instanceof Workspace) {
            return 0;
        }

        return WebsiteScan::query()
            ->where('workspace_id', $workspace->id)
            ->whereIn('status', [WebsiteScan::STATUS_QUEUED, WebsiteScan::STATUS_RUNNING])
            ->count();
    }

    /**
     * Poll quickly while something is running so the bar actually moves, and back off when nothing is.
     */
    public function getPollingInterval(): string
    {
        return $this->runningScans()->isNotEmpty() ? '3s' : '30s';
    }

    /**
     * @return Collection<int, WebsiteScan>
     */
    public function runningScans(): Collection
    {
        $workspace = Filament::getTenant();

        if (! $workspace instanceof Workspace) {
            return collect();
        }

        // A scan whose job died would otherwise sit here with its bar animating for ever.
        WebsiteScan::failStaleScans();

        return WebsiteScan::with('website')
            ->where('workspace_id', $workspace->id)
            ->whereIn('status', [WebsiteScan::STATUS_QUEUED, WebsiteScan::STATUS_RUNNING])
            ->orderBy('id')
            ->get();
    }

    /**
     * The newest finished scan per website, which is the report worth showing.
     *
     * @return Collection<int, WebsiteScan>
     */
    public function latestReportPerWebsite(): Collection
    {
        return $this->finishedScans()->unique('website_id')->values();
    }

    /**
     * @return Collection<int, WebsiteScan>
     */
    public function finishedScans(): Collection
    {
        $workspace = Filament::getTenant();

        if (! $workspace instanceof Workspace) {
            return collect();
        }

        return WebsiteScan::with('website')
            ->where('workspace_id', $workspace->id)
            ->whereNotIn('status', [WebsiteScan::STATUS_QUEUED, WebsiteScan::STATUS_RUNNING])
            ->latest('id')
            ->limit(self::HISTORY_LIMIT)
            ->get();
    }

    /**
     * Websites whose daily scan is switched on, with when each was last looked at.
     *
     * @return Collection<int, Website>
     */
    public function scannedWebsites(): Collection
    {
        $workspace = Filament::getTenant();

        if (! $workspace instanceof Workspace) {
            return collect();
        }

        return Website::query()
            ->where('workspace_id', $workspace->id)
            ->where('status', 'active')
            ->orderBy('domain')
            ->get();
    }
}
