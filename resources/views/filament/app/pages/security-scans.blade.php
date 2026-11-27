@php
    use App\Models\WebsiteScan;

    $running = $this->runningScans();
    $reports = $this->latestReportPerWebsite();
@endphp

<x-filament-panels::page>
    <style>
        .sv-scan-card { background: var(--sv-surface); border: 1px solid var(--sv-border); border-radius: 12px; overflow: hidden; }
        .sv-scan-row { padding: 16px; border-top: 1px solid var(--sv-border); }
        .sv-scan-row:first-child { border-top: 0; }
        .sv-scan-top { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 6px 16px; align-items: baseline; }
        .sv-scan-host { font-weight: 600; font-size: 15px; color: var(--sv-text); overflow-wrap: anywhere; }
        .sv-scan-sub { font-size: 12px; color: var(--sv-muted); }
        .sv-scan-pct { font-size: 20px; font-weight: 700; color: var(--sv-text); white-space: nowrap; }
        .sv-scan-bar { height: 10px; border-radius: 999px; background: var(--sv-bg); border: 1px solid var(--sv-border); margin: 10px 0 8px; overflow: hidden; }
        .sv-scan-bar > div { height: 100%; border-radius: inherit; background: var(--sv-primary); transition: width .8s ease; }
        .sv-scan-bar.is-unknown > div { width: 35%; animation: sv-scan-slide 1.6s ease-in-out infinite; }
        @keyframes sv-scan-slide { 0% { margin-left: -35%; } 100% { margin-left: 100%; } }
        .sv-scan-section { display: flex; align-items: center; gap: 8px; margin: 20px 0 8px; font-size: 12px; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--sv-muted); }
        .sv-scan-dot { width: 8px; height: 8px; border-radius: 50%; background: var(--sv-info); animation: sv-scan-pulse 1.4s ease-in-out infinite; }
        @keyframes sv-scan-pulse { 0%, 100% { opacity: 1; } 50% { opacity: .35; } }
        .sv-scan-live { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 10px; }
        .sv-scan-chip { padding: 4px 11px; border-radius: 999px; font-size: 12px; font-weight: 600; background: rgba(148,163,184,.15); color: var(--sv-muted); }
        .sv-scan-chip b { color: var(--sv-text); }
        .sv-scan-chip.bad { background: rgba(239,68,68,.18); color: #f87171; }
        .sv-scan-chip.bad b { color: #f87171; }
        .sv-scan-chip.warn { background: rgba(245,158,11,.18); color: #fbbf24; }
        .sv-scan-chip.warn b { color: #fbbf24; }
        .sv-scan-chip.ok { background: rgba(16,185,129,.18); color: #34d399; }
        .sv-scan-chip.ok b { color: #34d399; }
        .sv-scan-verdict { font-size: 14px; font-weight: 600; margin-top: 2px; }
        .sv-scan-verdict.bad { color: #f87171; }
        .sv-scan-verdict.warn { color: #fbbf24; }
        .sv-scan-verdict.ok { color: #34d399; }
        .sv-scan-report { margin-top: 12px; }
        .sv-scan-report > summary { cursor: pointer; font-size: 12.5px; font-weight: 600; color: var(--sv-text); padding: 6px 0; }
        .sv-scan-find { border-top: 1px solid var(--sv-border); padding: 10px 0; }
        .sv-scan-find:last-child { border-bottom: 0; }
        .sv-scan-find-head { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
        .sv-scan-sev { font-weight: 800; font-size: 10.5px; padding: 2px 7px; border-radius: 5px; }
        .sv-scan-sev.CRITICAL, .sv-scan-sev.HIGH { background: rgba(239,68,68,.18); color: #f87171; }
        .sv-scan-sev.MEDIUM { background: rgba(245,158,11,.18); color: #fbbf24; }
        .sv-scan-sev.LOW { background: rgba(56,189,248,.18); color: #38bdf8; }
        .sv-scan-conf { font-size: 10.5px; color: var(--sv-muted); border: 1px solid var(--sv-border); border-radius: 5px; padding: 1px 6px; }
        .sv-scan-where { font-family: ui-monospace, monospace; font-size: 12px; color: #38bdf8; overflow-wrap: anywhere; display: block; margin-top: 4px; }
        .sv-scan-ev { font-family: ui-monospace, monospace; font-size: 11.5px; color: var(--sv-muted); background: var(--sv-bg); border-radius: 6px; padding: 6px 8px; margin-top: 6px; overflow-wrap: anywhere; }
        .sv-scan-fix { font-size: 12px; color: var(--sv-muted); margin-top: 4px; }
        .sv-scan-gap { margin-top: 12px; font-size: 12px; color: var(--sv-muted); background: var(--sv-bg); border: 1px dashed var(--sv-border); border-radius: 8px; padding: 10px; }
        .sv-scan-gap strong { color: #fbbf24; }
        .sv-scan-empty { padding: 28px 16px; text-align: center; color: var(--sv-muted); font-size: 13px; }
    </style>

    <div wire:poll.{{ $this->getPollingInterval() }}>
        {{-- One bar per website being scanned right now --}}
        @if ($running->isNotEmpty())
            <div class="sv-scan-section"><span class="sv-scan-dot"></span> Scanning now</div>

            @foreach ($running as $scan)
                @php
                    $percent = $scan->percent();
                    $found = (int) $scan->critical_count;
                    $minor = (int) $scan->warnings_count;
                @endphp
                <div class="sv-scan-card" style="margin-bottom: 10px;">
                    <div class="sv-scan-row">
                        <div class="sv-scan-top">
                            <div>
                                <div class="sv-scan-host">{{ $scan->website?->domain ?? 'Unknown site' }}</div>
                                <div class="sv-scan-sub">{{ $scan->stage ?: 'Starting...' }}</div>
                            </div>
                            <div class="sv-scan-pct">
                                {{ $percent === null ? '—' : $percent.'%' }}
                            </div>
                        </div>

                        <div class="sv-scan-bar {{ $percent === null ? 'is-unknown' : '' }}">
                            <div @style(['width: '.$percent.'%' => $percent !== null])></div>
                        </div>

                        <div class="sv-scan-live">
                            @if ($scan->progress_total)
                                <span class="sv-scan-chip"><b>{{ number_format($scan->progress_done ?? 0) }}</b> / {{ number_format($scan->progress_total) }} files read</span>
                            @else
                                <span class="sv-scan-chip">Counting what there is to read</span>
                            @endif

                            @if ($scan->dirs_listed)
                                <span class="sv-scan-chip"><b>{{ number_format($scan->dirs_listed) }}</b> folders</span>
                            @endif

                            @if ($found > 0)
                                <span class="sv-scan-chip bad"><b>{{ $found }}</b> high-risk found so far</span>
                            @elseif ($minor > 0)
                                <span class="sv-scan-chip warn"><b>{{ $minor }}</b> worth reviewing so far</span>
                            @elseif ($scan->progress_done)
                                <span class="sv-scan-chip ok">Nothing found so far</span>
                            @endif
                        </div>

                        @if ($percent === null && $scan->status === WebsiteScan::STATUS_QUEUED)
                            <div class="sv-scan-sub" style="margin-top: 8px;">
                                Waiting for a worker. If this does not move within {{ WebsiteScan::QUEUED_STALE_MINUTES }} minutes it will be reported as failed.
                            </div>
                        @endif
                    </div>
                </div>
            @endforeach
        @endif

        {{-- The final report for each website --}}
        <div class="sv-scan-section">Latest report per website</div>

        @forelse ($reports as $scan)
            @php
                $tone = match (true) {
                    $scan->status === WebsiteScan::STATUS_FAILED => 'bad',
                    $scan->critical_count > 0 => 'bad',
                    $scan->warnings_count > 0 || $scan->status === WebsiteScan::STATUS_COMPLETED_WITH_WARNINGS => 'warn',
                    default => 'ok',
                };
                $findings = (array) $scan->findings;
                $gaps = (array) $scan->incomplete_reasons;
            @endphp

            <div class="sv-scan-card" style="margin-bottom: 10px;">
                <div class="sv-scan-row">
                    <div class="sv-scan-top">
                        <div>
                            <div class="sv-scan-host">{{ $scan->website?->domain ?? 'Unknown site' }}</div>
                            <div class="sv-scan-verdict {{ $tone }}">{{ $scan->resultSummary() }}</div>
                        </div>
                        <div class="sv-scan-sub" style="text-align: right;">
                            {{ $scan->trigger_type === 'manual' ? 'Started by hand' : 'Daily scan' }}<br>
                            {{ $scan->completed_at?->diffForHumans() ?? '—' }}
                            @if ($scan->duration_seconds)
                                &middot; took {{ $scan->duration_seconds < 60 ? $scan->duration_seconds.'s' : round($scan->duration_seconds / 60).' min' }}
                            @endif
                        </div>
                    </div>

                    <div class="sv-scan-live">
                        <span class="sv-scan-chip"><b>{{ number_format($scan->files_read) }}</b> files read</span>
                        <span class="sv-scan-chip"><b>{{ number_format($scan->files_seen) }}</b> files seen</span>
                        <span class="sv-scan-chip"><b>{{ number_format($scan->dirs_listed) }}</b> folders</span>
                        @if ($scan->files_skipped)
                            <span class="sv-scan-chip warn"><b>{{ number_format($scan->files_skipped) }}</b> not read</span>
                        @endif
                    </div>

                    @if ($findings !== [])
                        <details class="sv-scan-report" @if ($scan->critical_count > 0) open @endif>
                            <summary>Full report — {{ count($findings) }} {{ count($findings) === 1 ? 'finding' : 'findings' }}</summary>

                            @foreach ($findings as $finding)
                                <div class="sv-scan-find">
                                    <div class="sv-scan-find-head">
                                        <span class="sv-scan-sev {{ $finding['severity'] ?? 'LOW' }}">{{ $finding['severity'] ?? 'LOW' }}</span>
                                        <span style="font-size: 12.5px; color: var(--sv-text); font-weight: 600;">{{ $finding['label'] ?? 'Finding' }}</span>
                                        @if (! empty($finding['confidence']))
                                            <span class="sv-scan-conf">{{ $finding['confidence'] }} confidence</span>
                                        @endif
                                    </div>

                                    <span class="sv-scan-where">
                                        {{ $finding['location'] ?? '' }}@if (! empty($finding['line']) && (int) $finding['line'] > 0)<span class="sv-scan-sub"> &middot; line {{ (int) $finding['line'] }}</span>@endif
                                    </span>

                                    @if (! empty($finding['evidence']))
                                        <div class="sv-scan-ev">{{ $finding['evidence'] }}</div>
                                    @endif

                                    @if (! empty($finding['recommendation']))
                                        <div class="sv-scan-fix">{{ $finding['recommendation'] }}</div>
                                    @endif
                                </div>
                            @endforeach
                        </details>
                    @endif

                    @if ($gaps !== [])
                        <div class="sv-scan-gap">
                            <strong>This scan could not look at everything:</strong>
                            @foreach (array_slice($gaps, 0, 5) as $reason)
                                <div>&middot; {{ $reason }}</div>
                            @endforeach
                            @if (count($gaps) > 5)
                                <div>&middot; and {{ count($gaps) - 5 }} more</div>
                            @endif
                        </div>
                    @endif

                    @if ($scan->status === WebsiteScan::STATUS_FAILED && $scan->error_message)
                        <div class="sv-scan-gap"><strong>Failed:</strong> {{ $scan->error_message }}</div>
                    @endif
                </div>
            </div>
        @empty
            <div class="sv-scan-card">
                <div class="sv-scan-empty">
                    No scan has finished yet. Open <strong>Websites</strong> and use <strong>Scan Malware (Read-Only)</strong> on a site, or wait for its daily scan.
                </div>
            </div>
        @endforelse
    </div>
</x-filament-panels::page>
