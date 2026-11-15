@php
    use App\Enums\BackupRunStatus;
    use App\Filament\App\Resources\BackupPolicies\BackupPolicyResource;
    use App\Filament\App\Resources\BackupRuns\BackupRunResource;
    use App\Services\Backup\BackupRunEstimator;
    use App\Services\Forecast\StorageForecastService;
@endphp

<x-filament-panels::page>
    <style>
        .sv-live-stats { display: grid; grid-template-columns: repeat(5, minmax(0, 1fr)); gap: 12px; }
        @media (max-width: 900px) { .sv-live-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
        .sv-live-stat { background: var(--sv-surface); border: 1px solid var(--sv-border); border-radius: 12px; padding: 12px 16px; }
        .sv-live-stat strong { display: block; font-size: 22px; color: var(--sv-text); }
        .sv-live-stat span { font-size: 12px; color: var(--sv-muted); }
        .sv-live-stat.is-running strong { color: var(--sv-info); }
        .sv-live-stat.is-failed strong { color: var(--sv-danger); }
        .sv-live-section { display: flex; align-items: center; gap: 8px; margin: 8px 0 -4px; font-size: 12px; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--sv-muted); }
        .sv-live-dot { width: 8px; height: 8px; border-radius: 50%; background: var(--sv-info); animation: sv-live-pulse 1.4s ease-in-out infinite; }
        @keyframes sv-live-pulse { 0%, 100% { opacity: 1; } 50% { opacity: .35; } }
        .sv-live-card { background: var(--sv-surface); border: 1px solid var(--sv-border); border-radius: 12px; overflow: hidden; }
        .sv-live-run { padding: 14px 16px; border-top: 1px solid var(--sv-border); }
        .sv-live-run:first-child { border-top: 0; }
        .sv-live-top { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 6px 16px; align-items: baseline; }
        .sv-live-host { font-weight: 600; font-size: 14px; color: var(--sv-text); overflow-wrap: anywhere; }
        .sv-live-sub { font-size: 12px; color: var(--sv-muted); }
        .sv-live-eta { font-size: 13px; font-weight: 600; color: var(--sv-text); white-space: nowrap; }
        .sv-live-eta.is-overdue { color: var(--sv-warning); }
        .sv-live-bar { height: 8px; border-radius: 999px; background: var(--sv-bg); border: 1px solid var(--sv-border); margin: 10px 0 6px; overflow: hidden; }
        .sv-live-bar > div { height: 100%; border-radius: inherit; background: var(--sv-primary); transition: width .8s ease; }
        .sv-live-meta { display: flex; flex-wrap: wrap; gap: 4px 14px; font-size: 12px; color: var(--sv-muted); }
        .sv-live-meta b { color: var(--sv-text); font-weight: 600; }
        .sv-live-badge { display: inline-block; font-size: 11px; font-weight: 700; border-radius: 4px; padding: 1px 6px; border: 1px solid var(--sv-border-strong); color: var(--sv-muted); }
        .sv-live-badge.info { color: var(--sv-info); border-color: var(--sv-info); }
        .sv-live-badge.success { color: var(--sv-success); border-color: var(--sv-success); }
        .sv-live-badge.danger { color: var(--sv-danger); border-color: var(--sv-danger); }
        .sv-live-badge.warning { color: var(--sv-warning); border-color: var(--sv-warning); }
        .sv-live-row { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 4px 16px; padding: 10px 16px; border-top: 1px solid var(--sv-border); font-size: 13px; }
        .sv-live-row:first-child { border-top: 0; }
        .sv-live-row .sv-live-host { font-size: 13px; }
        .sv-live-grid { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 16px; }
        @media (max-width: 900px) { .sv-live-grid { grid-template-columns: minmax(0, 1fr); } }
        .sv-live-empty { padding: 28px 16px; text-align: center; color: var(--sv-muted); font-size: 13px; }
        .sv-live-link { font-size: 12px; font-weight: 600; color: var(--sv-primary); text-decoration: none; }
        .sv-live-link:hover { text-decoration: underline; }
        .sv-live-error { font-size: 12px; color: var(--sv-danger); overflow-wrap: anywhere; }
    </style>

    <div wire:poll.{{ $pollInterval }} style="display: grid; gap: 16px;">
        <div class="sv-live-stats">
            <div @class(['sv-live-stat', 'is-running' => $summary['running'] > 0])><strong>{{ $summary['running'] }}</strong><span>Running now</span></div>
            <div class="sv-live-stat"><strong>{{ $summary['waiting'] }}</strong><span>Waiting for a worker</span></div>
            <div class="sv-live-stat"><strong>{{ $summary['upcoming'] }}</strong><span>Starting in the next 6 h</span></div>
            <div class="sv-live-stat"><strong>{{ $summary['completed'] }}</strong><span>Completed (24 h)</span></div>
            <div @class(['sv-live-stat', 'is-failed' => $summary['failed'] > 0])><strong>{{ $summary['failed'] }}</strong><span>Failed (24 h)</span></div>
        </div>

        {{-- Running now --}}
        <div class="sv-live-section">
            @if ($running->isNotEmpty())<span class="sv-live-dot"></span>@endif
            Running now
        </div>
        <div class="sv-live-card">
            @forelse ($running as $item)
                @php
                    $run = $item['run'];
                    $estimate = $item['estimate'];
                    $elapsedSeconds = $run->started_at ? (int) $run->started_at->diffInSeconds(now()) : 0;
                @endphp
                <div class="sv-live-run" wire:key="running-{{ $run->id }}">
                    <div class="sv-live-top">
                        <div>
                            <span class="sv-live-host">{{ $run->website?->domain ?? 'Unknown website' }}</span>
                            <span class="sv-live-badge">{{ ucfirst($run->backup_type ?? 'full') }}</span>
                            <div class="sv-live-sub">{{ $run->backupPolicy?->name }}</div>
                        </div>
                        <div style="text-align: right;">
                            @if ($estimate['eta_seconds'] !== null)
                                <div class="sv-live-eta">~{{ BackupRunEstimator::formatDuration($estimate['eta_seconds']) }} left</div>
                                <div class="sv-live-sub">
                                    finishes around {{ $estimate['finishes_at']->setTimezone($timezone)->format('H:i') }}
                                    · {{ $estimate['basis'] === 'history' ? 'based on recent backups' : 'based on current speed' }}
                                </div>
                            @elseif ($estimate['is_overdue'])
                                <div class="sv-live-eta is-overdue">Taking longer than usual</div>
                            @else
                                <div class="sv-live-eta">Estimating…</div>
                                <div class="sv-live-sub">No recent backup of this policy to compare with</div>
                            @endif
                        </div>
                    </div>

                    <div class="sv-live-bar" role="progressbar" aria-valuenow="{{ $estimate['percent'] }}" aria-valuemin="0" aria-valuemax="100" aria-label="Backup progress for {{ $run->website?->domain }}">
                        <div style="width: {{ max(2, $estimate['percent']) }}%;"></div>
                    </div>

                    <div class="sv-live-meta">
                        <span><b>{{ $estimate['percent'] }}%</b></span>
                        <span><span class="sv-live-badge info">{{ $run->status->label() }}</span></span>
                        @if ($run->status === BackupRunStatus::Uploading && $run->progress_total)
                            <span><b>{{ StorageForecastService::formatBytes($run->progress_done ?? 0) }}</b> / {{ StorageForecastService::formatBytes($run->progress_total) }} uploaded</span>
                        @endif
                        @if ($run->status === BackupRunStatus::Extracting && $run->progress_done !== null)
                            <span>
                                <b>{{ number_format($run->progress_done) }}</b>
                                @if ($run->progress_total)
                                    / ~{{ number_format($run->progress_total) }}
                                @endif
                                files checked
                            </span>
                        @endif
                        <span>Running for {{ BackupRunEstimator::formatDuration($elapsedSeconds) }}</span>
                        @if ($run->trigger_type === 'manual')
                            <span>⚡ Manual</span>
                        @endif
                    </div>
                </div>
            @empty
                <div class="sv-live-empty">No backup is running right now.</div>
            @endforelse
        </div>

        {{-- Waiting for a worker --}}
        @if ($waiting->isNotEmpty())
            <div class="sv-live-section">Waiting for a worker</div>
            <div class="sv-live-card">
                @foreach ($waiting as $item)
                    @php($policy = $item['policy'])
                    <div class="sv-live-row" wire:key="waiting-{{ $policy->id }}">
                        <div>
                            <div class="sv-live-host">{{ $policy->website?->domain }}</div>
                            <div class="sv-live-sub">{{ $policy->name }}</div>
                        </div>
                        <div style="text-align: right;">
                            <div class="sv-live-eta">#{{ $item['position'] }} in line</div>
                            <div class="sv-live-sub">waiting {{ BackupRunEstimator::formatDuration((int) $policy->queued_at->diffInSeconds(now())) }}</div>
                        </div>
                    </div>
                @endforeach
            </div>
        @endif

        <div class="sv-live-grid">
            {{-- Up next --}}
            <div style="display: grid; gap: 12px; align-content: start;">
                <div class="sv-live-section">Up next</div>
                <div class="sv-live-card">
                    @forelse ($upcoming as $policy)
                        <div class="sv-live-row" wire:key="upcoming-{{ $policy->id }}">
                            <div>
                                <div class="sv-live-host">{{ $policy->website?->domain }}</div>
                                <div class="sv-live-sub">{{ $policy->name }}</div>
                            </div>
                            <div style="text-align: right;">
                                <div class="sv-live-eta">{{ $policy->next_run_at->setTimezone($timezone)->format('H:i') }}</div>
                                <div class="sv-live-sub">in {{ BackupRunEstimator::formatDuration((int) now()->diffInSeconds($policy->next_run_at)) }}</div>
                            </div>
                        </div>
                    @empty
                        <div class="sv-live-empty">
                            Nothing scheduled in the next 6 hours.
                            <div><a href="{{ BackupPolicyResource::getUrl('index') }}" class="sv-live-link">Backup policies →</a></div>
                        </div>
                    @endforelse
                </div>
            </div>

            {{-- Recently finished --}}
            <div style="display: grid; gap: 12px; align-content: start;">
                <div class="sv-live-section">Finished (last 24 h)</div>
                <div class="sv-live-card">
                    @forelse ($recentlyFinished as $run)
                        <div class="sv-live-row" wire:key="finished-{{ $run->id }}">
                            <div style="min-width: 0;">
                                <div class="sv-live-host">{{ $run->website?->domain ?? 'Unknown website' }}</div>
                                @if ($run->status === BackupRunStatus::Failed && $run->error_message)
                                    <div class="sv-live-error">{{ \Illuminate\Support\Str::limit($run->error_message, 120) }}</div>
                                @else
                                    <div class="sv-live-sub">
                                        {{ $run->formattedSize() }}
                                        @if ($run->duration_seconds) · took {{ BackupRunEstimator::formatDuration($run->duration_seconds) }} @endif
                                    </div>
                                @endif
                            </div>
                            <div style="text-align: right;">
                                <span @class(['sv-live-badge', $run->status->color() === 'gray' ? '' : $run->status->color()])>{{ $run->status === BackupRunStatus::Completed ? '✓ Completed' : $run->status->label() }}</span>
                                <div class="sv-live-sub">{{ $run->completed_at?->diffForHumans() }}</div>
                            </div>
                        </div>
                    @empty
                        <div class="sv-live-empty">No backup finished in the last 24 hours.</div>
                    @endforelse
                </div>
                <a href="{{ BackupRunResource::getUrl('index') }}" class="sv-live-link">All backup runs →</a>
            </div>
        </div>
    </div>
</x-filament-panels::page>
