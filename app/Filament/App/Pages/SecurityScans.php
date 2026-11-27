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

    /**
     * Held for the duration of one render: the list and the counts above it are the same query.
     *
     * @var Collection<int, Website>|null
     */
    private ?Collection $websiteReports = null;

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
     * Every website with its latest finished scan, worst first, so a workspace holding dozens of sites
     * shows the ones needing attention at the top. Sites never scanned are listed too, as themselves.
     *
     * @return Collection<int, Website>
     */
    public function websiteReports(): Collection
    {
        if ($this->websiteReports !== null) {
            return $this->websiteReports;
        }

        $workspace = Filament::getTenant();

        if (! $workspace instanceof Workspace) {
            return $this->websiteReports = collect();
        }

        return $this->websiteReports = Website::query()
            ->with('latestFinishedScan')
            ->where('workspace_id', $workspace->id)
            ->where('status', 'active')
            ->get()
            ->sortBy([
                fn (Website $a, Website $b): int => $a->scanAttentionRank() <=> $b->scanAttentionRank(),
                fn (Website $a, Website $b): int => strcmp((string) $a->domain, (string) $b->domain),
            ])
            ->values();
    }

    /**
     * Counts for the strip above the list, so the state of a whole portfolio reads at a glance.
     *
     * @return array{threats: int, attention: int, clean: int, never: int, failed: int}
     */
    public function portfolioSummary(): array
    {
        $summary = ['threats' => 0, 'attention' => 0, 'clean' => 0, 'never' => 0, 'failed' => 0];

        foreach ($this->websiteReports() as $website) {
            $key = match ($website->scanAttentionRank()) {
                0 => 'threats',
                1 => 'failed',
                2 => 'attention',
                3 => 'never',
                default => 'clean',
            };

            $summary[$key]++;
        }

        return $summary;
    }
}
