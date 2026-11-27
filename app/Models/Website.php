<?php

namespace App\Models;

use App\Enums\MonitorStatus;
use App\Enums\WebsiteVerificationStatus;
use App\Services\Monitoring\VerifiedDomainSync;
use App\Services\Monitoring\WebsiteMonitorSync;
use Carbon\CarbonInterface;
use Database\Factories\WebsiteFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

class Website extends Model
{
    /** @use HasFactory<WebsiteFactory> */
    use HasFactory;

    protected $fillable = [
        'uuid',
        'workspace_id',
        'name',
        'url',
        'domain',
        'environment',
        'webhook_secret_hash',
        'known_files_size_bytes',
        'known_db_size_bytes',
        'status',
        'uptime_monitoring_enabled',
        'server_live_status',
        'ssl_status',
        'ssl_issuer',
        'ssl_expires_at',
        'ssl_days_remaining',
        'uptime_alert_email',
        'uptime_email_provider_mode',
        'notify_on_downtime',
        'notify_on_recovery',
        'notify_on_malware_detected',
        'notify_on_ssl_expiry',
        'ssl_expiry_warning_days',
        'last_ssl_expiry_notified_at',
        'last_downtime_notified_at',
        'security_scan_status',
        'security_scan_enabled',
        'security_scan_hour',
        'security_threats_count',
        'security_scan_report',
        'last_security_scan_at',
    ];

    protected function casts(): array
    {
        return [
            'known_files_size_bytes' => 'integer',
            'known_db_size_bytes' => 'integer',
            'uptime_monitoring_enabled' => 'boolean',
            'ssl_expires_at' => 'datetime',
            'ssl_days_remaining' => 'integer',
            'notify_on_downtime' => 'boolean',
            'notify_on_recovery' => 'boolean',
            'notify_on_malware_detected' => 'boolean',
            'notify_on_ssl_expiry' => 'boolean',
            'ssl_expiry_warning_days' => 'integer',
            'last_ssl_expiry_notified_at' => 'datetime',
            'last_downtime_notified_at' => 'datetime',
            'security_scan_enabled' => 'boolean',
            'security_scan_hour' => 'integer',
            'security_threats_count' => 'integer',
            'security_scan_report' => 'array',
            'last_security_scan_at' => 'datetime',
        ];
    }

    /**
     * How long a scan's answer is still worth repeating on a new backup. Past this, the backup says
     * "not scanned" rather than quoting a result that may no longer describe the site.
     */
    public const SCAN_RESULT_VALID_DAYS = 7;

    /**
     * What this website's latest scan means for a backup taken now. A backup never re-scans the site: it
     * reports the last scan and when it was taken, and says nothing at all when there is no recent one.
     *
     * @return array{status: string, findings: array<int, array<string, mixed>>, warnings: list<string>}
     */
    public function latestScanForBackup(): array
    {
        $scannedAt = $this->last_security_scan_at;

        if (! $scannedAt || $scannedAt->lt(now()->subDays(self::SCAN_RESULT_VALID_DAYS))) {
            return ['status' => 'not_scanned', 'findings' => [], 'warnings' => []];
        }

        $findings = (array) (($this->security_scan_report ?? [])['findings'] ?? []);
        $serious = (int) ($this->security_threats_count ?? 0);
        $when = $scannedAt->diffForHumans();

        if ($this->security_scan_status === 'infected' || $serious > 0) {
            return [
                'status' => 'infected',
                'findings' => $findings,
                'warnings' => [sprintf(
                    'The security scan %s flagged %d high-risk %s on this site: %s. The backup was still taken, so you have a copy, but the site needs looking at.',
                    $when,
                    $serious,
                    $serious === 1 ? 'file' : 'files',
                    $this->scanFindingLocations($findings) ?: 'see the website\'s security report',
                )],
            ];
        }

        if ($this->security_scan_status === 'warning' || $findings !== []) {
            return [
                'status' => 'suspicious',
                'findings' => $findings,
                'warnings' => [sprintf(
                    'The security scan %s flagged %d %s worth reviewing on this site: %s. These are patterns that are often harmless, not confirmed infections.',
                    $when,
                    count($findings),
                    count($findings) === 1 ? 'file' : 'files',
                    $this->scanFindingLocations($findings) ?: 'see the website\'s security report',
                )],
            ];
        }

        return ['status' => 'clean', 'findings' => [], 'warnings' => []];
    }

    /**
     * The file paths a scan flagged, so a warning says where the problem is and not just that there is one.
     *
     * @param  array<int, array<string, mixed>>  $findings
     */
    public function scanFindingLocations(array $findings, int $limit = 3): string
    {
        $locations = collect($findings)
            ->pluck('location')
            ->filter()
            ->unique()
            ->values();

        if ($locations->isEmpty()) {
            return '';
        }

        $shown = $locations->take($limit)->implode(', ');
        $remaining = $locations->count() - $limit;

        return $remaining > 0 ? $shown." and {$remaining} more" : $shown;
    }

    protected static function booted(): void
    {
        static::creating(function (self $website): void {
            if (empty($website->uuid)) {
                $website->uuid = (string) Str::uuid();
            }
            if (empty($website->domain) && ! empty($website->url)) {
                $website->domain = self::extractDomain($website->url);
            }
        });

        static::updating(function (self $website): void {
            if ($website->isDirty('url')) {
                $website->domain = self::extractDomain($website->url);
            }
        });

        static::created(function (self $website): void {
            app(VerifiedDomainSync::class)->linkWebsite($website);
            app(WebsiteMonitorSync::class)->ensureMonitorFor($website);
        });

        static::updated(function (self $website): void {
            if ($website->wasChanged('domain')) {
                app(VerifiedDomainSync::class)->linkWebsite($website);
                $website->unsetRelation('verifiedDomain');
            }

            app(WebsiteMonitorSync::class)->syncFromWebsite($website);
        });
    }

    public function monitors(): HasMany
    {
        return $this->hasMany(Monitor::class);
    }

    /**
     * The HTTP monitor that owns this website's uptime (its main monitor, not an extra check).
     */
    public function uptimeMonitor(): HasOne
    {
        return $this->hasOne(Monitor::class)->whereNull('parent_id');
    }

    /**
     * "online", "down" or "unknown", read from the linked monitor (the website keeps no copy).
     */
    protected function uptimeStatus(): Attribute
    {
        return Attribute::get(fn (): string => match ($this->uptimeMonitor?->status) {
            MonitorStatus::Up => 'online',
            MonitorStatus::Down => 'down',
            default => 'unknown',
        });
    }

    protected function lastHttpStatusCode(): Attribute
    {
        return Attribute::get(fn (): ?int => $this->uptimeMonitor?->last_http_status_code);
    }

    protected function lastResponseTimeMs(): Attribute
    {
        return Attribute::get(fn (): ?int => $this->uptimeMonitor?->last_response_time_ms);
    }

    protected function lastUptimeCheckedAt(): Attribute
    {
        return Attribute::get(fn (): ?CarbonInterface => $this->uptimeMonitor?->last_checked_at);
    }

    protected function lastDownReason(): Attribute
    {
        return Attribute::get(fn (): ?string => $this->uptimeMonitor?->status === MonitorStatus::Down ? $this->uptimeMonitor->last_error : null);
    }

    public static function extractDomain(string $url): string
    {
        if (! str_contains($url, '://')) {
            $url = 'https://'.$url;
        }
        $host = parse_url($url, PHP_URL_HOST) ?: $url;

        return Str::lower(trim($host, '/'));
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * The ownership record of this website's domain — the single source of its verification status.
     */
    public function verifiedDomain(): HasOne
    {
        return $this->hasOne(VerifiedDomain::class);
    }

    /**
     * Websites whose domain ownership is proven.
     */
    public function scopeOwnershipVerified(Builder $query): void
    {
        $query->whereHas('verifiedDomain', fn (Builder $verifiedDomain) => $verifiedDomain->whereNotNull('verified_at'));
    }

    public function verificationStatus(): WebsiteVerificationStatus
    {
        return $this->verifiedDomain?->status() ?? WebsiteVerificationStatus::Unverified;
    }

    public function serverConnections(): HasMany
    {
        return $this->hasMany(ServerConnection::class);
    }

    public function backupPolicies(): HasMany
    {
        return $this->hasMany(BackupPolicy::class);
    }

    public function backupRuns(): HasMany
    {
        return $this->hasMany(BackupRun::class);
    }

    public function latestBackupRun(): HasOne
    {
        return $this->hasOne(BackupRun::class)->latestOfMany();
    }

    public function scans(): HasMany
    {
        return $this->hasMany(WebsiteScan::class);
    }

    /**
     * The most recent scan that actually finished, which is the one worth reporting. Loaded as a relation
     * so a workspace with many websites costs one extra query rather than one per site.
     */
    public function latestFinishedScan(): HasOne
    {
        return $this->hasOne(WebsiteScan::class)
            ->whereNotIn('status', [WebsiteScan::STATUS_QUEUED, WebsiteScan::STATUS_RUNNING])
            ->latestOfMany();
    }

    /**
     * How urgently this website needs attention, lowest first, so an agency with many sites sees the ones
     * with threats at the top instead of hunting for them.
     */
    public function scanAttentionRank(): int
    {
        $scan = $this->latestFinishedScan;

        return match (true) {
            $scan === null => 3,
            $scan->status === WebsiteScan::STATUS_FAILED => 1,
            $scan->critical_count > 0 => 0,
            $scan->warnings_count > 0 || $scan->incomplete_reasons !== null => 2,
            default => 4,
        };
    }

    public function isVerified(): bool
    {
        return $this->verifiedDomain?->isVerified() ?? false;
    }
}
