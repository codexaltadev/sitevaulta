<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * One security scan of one website: what it is doing now, what it found, and what it could not reach.
 */
class WebsiteScan extends Model
{
    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_COMPLETED_WITH_WARNINGS = 'completed_with_warnings';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'uuid',
        'workspace_id',
        'website_id',
        'triggered_by_user_id',
        'trigger_type',
        'status',
        'stage',
        'progress_done',
        'progress_total',
        'progress_updated_at',
        'dirs_listed',
        'files_seen',
        'files_read',
        'files_skipped',
        'critical_count',
        'warnings_count',
        'findings',
        'incomplete_reasons',
        'started_at',
        'completed_at',
        'duration_seconds',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'progress_done' => 'integer',
            'progress_total' => 'integer',
            'progress_updated_at' => 'datetime',
            'dirs_listed' => 'integer',
            'files_seen' => 'integer',
            'files_read' => 'integer',
            'files_skipped' => 'integer',
            'critical_count' => 'integer',
            'warnings_count' => 'integer',
            'findings' => 'array',
            'incomplete_reasons' => 'array',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'duration_seconds' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $scan): void {
            if (empty($scan->uuid)) {
                $scan->uuid = (string) Str::uuid();
            }
        });
    }

    public function website(): BelongsTo
    {
        return $this->belongsTo(Website::class);
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by_user_id');
    }

    public function isInProgress(): bool
    {
        return in_array($this->status, [self::STATUS_QUEUED, self::STATUS_RUNNING], true);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_QUEUED => 'Waiting to start',
            self::STATUS_RUNNING => $this->stage ?: 'Scanning',
            self::STATUS_COMPLETED => 'Finished',
            self::STATUS_COMPLETED_WITH_WARNINGS => 'Finished, with gaps',
            self::STATUS_FAILED => 'Failed',
            default => (string) $this->status,
        };
    }

    public function statusColor(): string
    {
        return match ($this->status) {
            self::STATUS_QUEUED => 'gray',
            self::STATUS_RUNNING => 'info',
            self::STATUS_COMPLETED => $this->critical_count > 0 ? 'danger' : 'success',
            self::STATUS_COMPLETED_WITH_WARNINGS => 'warning',
            self::STATUS_FAILED => 'danger',
            default => 'gray',
        };
    }

    /**
     * How far along the scan is, as a whole number, or null while the amount of work is still unknown.
     * Never a made-up figure: it only exists once the files to read have actually been counted.
     */
    public function percent(): ?int
    {
        if (! $this->isInProgress()) {
            return $this->status === self::STATUS_FAILED ? null : 100;
        }

        if (! $this->progress_total || $this->progress_done === null) {
            return null;
        }

        return (int) min(99, floor(($this->progress_done / max(1, $this->progress_total)) * 100));
    }

    /**
     * What the scan found, in one line.
     */
    public function resultSummary(): string
    {
        if ($this->status === self::STATUS_FAILED) {
            return 'The scan could not finish: '.($this->error_message ?: 'unknown error');
        }

        if ($this->isInProgress()) {
            return $this->stage ?: 'Starting...';
        }

        if ($this->critical_count > 0) {
            return $this->critical_count.' high-risk '.($this->critical_count === 1 ? 'file' : 'files').' found';
        }

        if ($this->warnings_count > 0) {
            return $this->warnings_count.' '.($this->warnings_count === 1 ? 'file' : 'files').' worth reviewing';
        }

        return 'Nothing the scanner recognises was found';
    }
}
