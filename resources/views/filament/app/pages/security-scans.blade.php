@php
    use App\Models\WebsiteScan;

    $running = $this->runningScans();
    $finished = $this->finishedScans();
    $websites = $this->scannedWebsites();
@endphp

<x-filament-panels::page>
    <style>
        .sv-scan-card { background: var(--sv-surface); border: 1px solid var(--sv-border); border-radius: 12px; overflow: hidden; }
        .sv-scan-row { padding: 14px 16px; border-top: 1px solid var(--sv-border); }
        .sv-scan-row:first-child { border-top: 0; }
        .sv-scan-top { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 6px 16px; align-items: baseline; }
        .sv-scan-host { font-weight: 600; font-size: 14px; color: var(--sv-text); overflow-wrap: anywhere; }
        .sv-scan-sub { font-size: 12px; color: var(--sv-muted); }
        .sv-scan-bar { height: 8px; border-radius: 999px; background: var(--sv-bg); border: 1px solid var(--sv-border); margin: 10px 0 6px; overflow: hidden; }
        .sv-scan-bar > div { height: 100%; border-radius: inherit; background: var(--sv-primary); transition: width .8s ease; }
        .sv-scan-bar.is-unknown > div { width: 35%; animation: sv-scan-slide 1.6s ease-in-out infinite; }
        @keyframes sv-scan-slide { 0% { margin-left: -35%; } 100% { margin-left: 100%; } }
        .sv-scan-section { display: flex; align-items: center; gap: 8px; margin: 18px 0 8px; font-size: 12px; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--sv-muted); }
        .sv-scan-dot { width: 8px; height: 8px; border-radius: 50%; background: var(--sv-info); animation: sv-scan-pulse 1.4s ease-in-out infinite; }
        @keyframes sv-scan-pulse { 0%, 100% { opacity: 1; } 50% { opacity: .35; } }
        .sv-scan-pill { display: inline-block; padding: 2px 10px; border-radius: 999px; font-size: 11px; font-weight: 700; }
        .sv-scan-pill.ok { background: rgba(16,185,129,.18); color: #34d399; }
        .sv-scan-pill.warn { background: rgba(245,158,11,.18); color: #fbbf24; }
        .sv-scan-pill.bad { background: rgba(239,68,68,.18); color: #f87171; }
        .sv-scan-pill.idle { background: rgba(148,163,184,.18); color: var(--sv-muted); }
        .sv-scan-counts { display: flex; flex-wrap: wrap; gap: 14px; margin-top: 8px; font-size: 12px; color: var(--sv-muted); }
        .sv-scan-counts b { color: var(--sv-text); font-weight: 600; }
        .sv-scan-find { margin-top: 10px; border-top: 1px dashed var(--sv-border); padding-top: 10px; }
        .sv-scan-find-row { display: flex; gap: 10px; align-items: flex-start; font-size: 12.5px; padding: 4px 0; }
        .sv-scan-sev { flex: 0 0 auto; font-weight: 800; font-size: 10.5px; padding: 2px 7px; border-radius: 5px; }
        .sv-scan-sev.CRITICAL, .sv-scan-sev.HIGH { background: rgba(239,68,68,.18); color: #f87171; }
        .sv-scan-sev.MEDIUM { background: rgba(245,158,11,.18); color: #fbbf24; }
        .sv-scan-sev.LOW { background: rgba(56,189,248,.18); color: #38bdf8; }
        .sv-scan-where { font-family: ui-monospace, monospace; color: #38bdf8; overflow-wrap: anywhere; }
        .sv-scan-gap { margin-top: 10px; font-size: 12px; color: var(--sv-muted); background: var(--sv-bg); border: 1px dashed var(--sv-border); border-radius: 8px; padding: 8px 10px; }
        .sv-scan-gap b { color: var(--sv-warning, #fbbf24); }
        .sv-scan-empty { padding: 24px 16px; text-align: center; color: var(--sv-muted); font-size: 13px; }
    </style>

    <div wire:poll.{{ $this->getPollingInterval() }}>
        {{-- Scans happening right now --}}
        @if ($running->isNotEmpty())
            <div class="sv-scan-section"><span class="sv-scan-dot"></span> Scanning now</div>
            <div class="sv-scan-card">
                @foreach ($running as $scan)
                    @php $percent = $scan->percent(); @endphp
                    <div class="sv-scan-row">
                        <div class="sv-scan-top">
                            <span class="sv-scan-host">{{ $scan->website?->domain ?? 'Unknown site' }}</span>
                            <span class="sv-scan-sub">
                                {{ $percent === null ? 'Working out how much there is to read' : $percent.'%' }}
                            </span>
                        </div>

                        <div class="sv-scan-bar {{ $percent === null ? 'is-unknown' : '' }}">
                            <div @style(['width: '.$percent.'%' => $percent !== null])></div>
                        </div>

                        <div class="sv-scan-sub">{{ $scan->stage ?: 'Starting...' }}</div>

                        @if ($scan->progress_total)
                            <div class="sv-scan-counts">
                                <span><b>{{ number_format($scan->progress_done ?? 0) }}</b> / {{ number_format($scan->progress_total) }} files read</span>
                                @if ($scan->dirs_listed)
                                    <span><b>{{ number_format($scan->dirs_listed) }}</b> folders looked through</span>
                                @endif
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif

        {{-- What each website's scan setting is --}}
        <div class="sv-scan-section">Websites</div>
        <div class="sv-scan-card">
            @forelse ($websites as $website)
                <div class="sv-scan-row">
                    <div class="sv-scan-top">
                        <span class="sv-scan-host">{{ $website->domain }}</span>
                        <span>
                            @if ($website->security_scan_enabled)
                                <span class="sv-scan-pill ok">Daily at {{ sprintf('%02d:00', (int) $website->security_scan_hour) }}</span>
                            @else
                                <span class="sv-scan-pill idle">Daily scan off</span>
                            @endif
                        </span>
                    </div>
                    <div class="sv-scan-sub">
                        @if ($website->last_security_scan_at)
                            Last scanned {{ $website->last_security_scan_at->diffForHumans() }}
                        @else
                            Never scanned yet
                        @endif
                    </div>
                </div>
            @empty
                <div class="sv-scan-empty">No websites in this workspace yet.</div>
            @endforelse
        </div>

        {{-- Recent results --}}
        <div class="sv-scan-section">Recent scans</div>
        <div class="sv-scan-card">
            @forelse ($finished as $scan)
                @php
                    $pill = match (true) {
                        $scan->status === WebsiteScan::STATUS_FAILED => 'bad',
                        $scan->critical_count > 0 => 'bad',
                        $scan->status === WebsiteScan::STATUS_COMPLETED_WITH_WARNINGS || $scan->warnings_count > 0 => 'warn',
                        default => 'ok',
                    };
                @endphp
                <div class="sv-scan-row">
                    <div class="sv-scan-top">
                        <span class="sv-scan-host">{{ $scan->website?->domain ?? 'Unknown site' }}</span>
                        <span class="sv-scan-pill {{ $pill }}">{{ $scan->resultSummary() }}</span>
                    </div>

                    <div class="sv-scan-sub">
                        {{ $scan->trigger_type === 'manual' ? 'Started by hand' : 'Daily scan' }}
                        &middot; {{ $scan->completed_at?->diffForHumans() ?? '-' }}
                        @if ($scan->duration_seconds)
                            &middot; took {{ $scan->duration_seconds < 60 ? $scan->duration_seconds.'s' : round($scan->duration_seconds / 60).' min' }}
                        @endif
                    </div>

                    <div class="sv-scan-counts">
                        <span><b>{{ number_format($scan->files_read) }}</b> files read</span>
                        <span><b>{{ number_format($scan->files_seen) }}</b> files seen</span>
                        <span><b>{{ number_format($scan->dirs_listed) }}</b> folders</span>
                    </div>

                    @if (! empty($scan->findings))
                        <div class="sv-scan-find">
                            @foreach (array_slice($scan->findings, 0, 6) as $finding)
                                <div class="sv-scan-find-row">
                                    <span class="sv-scan-sev {{ $finding['severity'] ?? 'LOW' }}">{{ $finding['severity'] ?? 'LOW' }}</span>
                                    <span>
                                        {{ $finding['label'] ?? 'Finding' }}<br>
                                        <span class="sv-scan-where">{{ $finding['location'] ?? '' }}</span>
                                        @if (! empty($finding['line']) && (int) $finding['line'] > 0)
                                            <span class="sv-scan-sub">line {{ (int) $finding['line'] }}</span>
                                        @endif
                                    </span>
                                </div>
                            @endforeach
                            @if (count($scan->findings) > 6)
                                <div class="sv-scan-sub">and {{ count($scan->findings) - 6 }} more — open the website's View panel for the full report.</div>
                            @endif
                        </div>
                    @endif

                    @if (! empty($scan->incomplete_reasons))
                        <div class="sv-scan-gap">
                            <b>This scan could not look at everything:</b>
                            @foreach (array_slice($scan->incomplete_reasons, 0, 4) as $reason)
                                <div>&middot; {{ $reason }}</div>
                            @endforeach
                            @if (count($scan->incomplete_reasons) > 4)
                                <div>&middot; and {{ count($scan->incomplete_reasons) - 4 }} more</div>
                            @endif
                        </div>
                    @endif

                    @if ($scan->status === WebsiteScan::STATUS_FAILED && $scan->error_message)
                        <div class="sv-scan-gap"><b>Failed:</b> {{ $scan->error_message }}</div>
                    @endif
                </div>
            @empty
                <div class="sv-scan-empty">
                    No scan has run yet. Open Websites and use <strong>Scan Malware (Read-Only)</strong> on a site, or wait for its daily scan.
                </div>
            @endforelse
        </div>
    </div>
</x-filament-panels::page>
