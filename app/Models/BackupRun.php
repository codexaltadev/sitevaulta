<?php

namespace App\Models;

use App\Enums\BackupRunStatus;
use App\Enums\BackupScope;
use Database\Factories\BackupRunFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class BackupRun extends Model
{
    /** @use HasFactory<BackupRunFactory> */
    use HasFactory;

    protected $fillable = [
        'uuid',
        'workspace_id',
        'website_id',
        'backup_policy_id',
        'backup_chain_id',
        'parent_run_id',
        'trigger_type',
        'trigger_tag',
        'email_provider_mode',
        'notification_email',
        'notify_on_success',
        'notify_on_failure',
        'backup_type',
        'scope',
        'status',
        'integrity_status',
        'malware_status',
        'malware_findings',
        'malware_scanned_at',
        'warnings',
        'source_files_count',
        'changed_files_count',
        'raw_source_size_bytes',
        'archive_size_bytes',
        'is_anomaly',
        'anomaly_reason',
        'attempt_count',
        'started_at',
        'stage_started_at',
        'progress_done',
        'progress_total',
        'progress_updated_at',
        'server_profile',
        'completed_at',
        'duration_seconds',
        'retention_expires_at',
        'is_pruned',
        'error_code',
        'error_message',
        'notification_sent_at',
    ];

    protected function casts(): array
    {
        return [
            'scope' => BackupScope::class,
            'status' => BackupRunStatus::class,
            'malware_findings' => 'array',
            'malware_scanned_at' => 'datetime',
            'warnings' => 'array',
            'notify_on_success' => 'boolean',
            'notify_on_failure' => 'boolean',
            'source_files_count' => 'integer',
            'changed_files_count' => 'integer',
            'raw_source_size_bytes' => 'integer',
            'archive_size_bytes' => 'integer',
            'is_anomaly' => 'boolean',
            'attempt_count' => 'integer',
            'started_at' => 'datetime',
            'stage_started_at' => 'datetime',
            'progress_done' => 'integer',
            'progress_total' => 'integer',
            'progress_updated_at' => 'datetime',
            'server_profile' => 'array',
            'completed_at' => 'datetime',
            'duration_seconds' => 'integer',
            'retention_expires_at' => 'datetime',
            'is_pruned' => 'boolean',
            'notification_sent_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $run): void {
            if (empty($run->uuid)) {
                $run->uuid = (string) Str::uuid();
            }
        });
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }

    public function backupPolicy(): BelongsTo
    {
        return $this->belongsTo(BackupPolicy::class);
    }

    public function policy(): BelongsTo
    {
        return $this->belongsTo(BackupPolicy::class, 'backup_policy_id');
    }

    public function backupChain(): BelongsTo
    {
        return $this->belongsTo(BackupChain::class);
    }

    public function parentRun(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_run_id');
    }

    public function artifacts(): HasMany
    {
        return $this->hasMany(BackupArtifact::class);
    }

    public function formattedSize(): string
    {
        $bytes = (int) ($this->archive_size_bytes ?? 0);
        if ($bytes <= 0) {
            return '0 B';
        }
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $pow = min((int) floor(log($bytes, 1024)), count($units) - 1);

        return round($bytes / (1024 ** $pow), 2).' '.$units[$pow];
    }

    /**
     * Whether the archive itself was checked in the customer's storage. This says nothing about malware.
     */
    public function integrityLabel(): string
    {
        return match ($this->integrity_status) {
            'verified' => 'Verified',
            'verification_failed' => 'Check failed',
            default => 'Not checked',
        };
    }

    public function integrityColor(): string
    {
        return match ($this->integrity_status) {
            'verified' => 'success',
            'verification_failed' => 'danger',
            default => 'gray',
        };
    }

    /**
     * What the malware scan found. "Clean" means only that the scanner matched nothing it knows about,
     * and a backup that was never scanned is never described as clean.
     */
    public function malwareLabel(): string
    {
        return match ($this->malware_status) {
            'clean' => 'Clean',
            'suspicious' => 'Worth reviewing',
            'infected' => 'Threats found',
            'scan_failed' => 'Scan failed',
            default => 'Not scanned',
        };
    }

    public function malwareColor(): string
    {
        return match ($this->malware_status) {
            'clean' => 'success',
            'suspicious' => 'warning',
            'infected' => 'danger',
            'scan_failed' => 'warning',
            default => 'gray',
        };
    }

    /**
     * The warnings a finished run is carrying, as one readable line.
     */
    public function warningSummary(): ?string
    {
        $warnings = $this->warnings;

        return is_array($warnings) && $warnings !== [] ? implode(' ', $warnings) : null;
    }

    /**
     * Overall progress from the stage and, when the expected item count is known, how far the
     * stage's counter has got. Never reaches the end of a stage before the stage actually ends.
     */
    public function progressPercent(): int
    {
        if (! $this->status) {
            return 0;
        }

        [$stageStart, $stageEnd] = $this->status->progressRange();

        if (! $this->status->isInProgress() || ! $this->progress_total || $this->progress_done === null) {
            return $stageStart;
        }

        $stageFraction = min(0.99, $this->progress_done / $this->progress_total);

        return (int) floor($stageStart + ($stageEnd - $stageStart) * $stageFraction);
    }

    public function stageDescription(): string
    {
        return $this->status?->stageDescription() ?? 'Processing...';
    }
}
