@php
    use App\Models\WebsiteScan;

    $running = $this->runningScans();
    $websites = $this->websiteReports();
    $summary = $this->portfolioSummary();
    $autoOpen = $websites->count() === 1;
@endphp

<x-filament-panels::page>
    <style>
        .sv-scan-panel { background: var(--sv-surface); border: 1px solid var(--sv-border); border-radius: 12px; overflow: hidden; }
        .sv-scan-panel.is-live { border-color: color-mix(in srgb, var(--sv-info) 45%, var(--sv-border)); }
        .sv-scan-section { display: flex; align-items: center; gap: 8px; margin: 22px 0 8px; font-size: 12px; font-weight: 700; letter-spacing: .05em; text-transform: uppercase; color: var(--sv-muted); }
        .sv-scan-section:first-child { margin-top: 0; }
        .sv-scan-dot { width: 8px; height: 8px; border-radius: 50%; background: var(--sv-info); animation: sv-scan-pulse 1.4s ease-in-out infinite; }
        @keyframes sv-scan-pulse { 0%, 100% { opacity: 1; } 50% { opacity: .35; } }

        /* Running scans */
        .sv-scan-live-row { padding: 14px 16px; border-top: 1px solid var(--sv-border); }
        .sv-scan-live-row:first-child { border-top: 0; }
        .sv-scan-top { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 4px 16px; align-items: baseline; }
        .sv-scan-host { font-weight: 600; font-size: 14px; color: var(--sv-text); overflow-wrap: anywhere; }
        .sv-scan-sub { font-size: 12px; color: var(--sv-muted); }
        .sv-scan-pct { font-size: 19px; font-weight: 700; color: var(--sv-text); white-space: nowrap; }
        .sv-scan-bar { height: 9px; border-radius: 999px; background: var(--sv-bg); border: 1px solid var(--sv-border); margin: 9px 0 8px; overflow: hidden; }
        .sv-scan-bar > div { height: 100%; border-radius: inherit; background: var(--sv-primary); transition: width .8s ease; }
        .sv-scan-bar.is-unknown > div { width: 35%; animation: sv-scan-slide 1.6s ease-in-out infinite; }
        @keyframes sv-scan-slide { 0% { margin-left: -35%; } 100% { margin-left: 100%; } }

        /* Chips */
        .sv-scan-chips { display: flex; flex-wrap: wrap; gap: 7px; }
        .sv-scan-chip { padding: 3px 10px; border-radius: 999px; font-size: 11.5px; font-weight: 600; background: rgba(148,163,184,.15); color: var(--sv-muted); white-space: nowrap; }
        .sv-scan-chip b { color: var(--sv-text); }
        .sv-scan-chip.bad { background: rgba(239,68,68,.18); color: #f87171; } .sv-scan-chip.bad b { color: #f87171; }
        .sv-scan-chip.warn { background: rgba(245,158,11,.18); color: #fbbf24; } .sv-scan-chip.warn b { color: #fbbf24; }
        .sv-scan-chip.ok { background: rgba(16,185,129,.18); color: #34d399; } .sv-scan-chip.ok b { color: #34d399; }

        /* Portfolio strip */
        .sv-scan-strip { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 10px; }

        /* Accordion */
        .sv-scan-acc { border-top: 1px solid var(--sv-border); }
        .sv-scan-acc:first-child { border-top: 0; }
        .sv-scan-acc > summary { cursor: pointer; padding: 13px 16px; display: flex; flex-wrap: wrap; gap: 6px 14px; align-items: center; justify-content: space-between; list-style: none; }
        .sv-scan-acc > summary::-webkit-details-marker { display: none; }
        .sv-scan-acc > summary:hover { background: var(--sv-bg); }
        .sv-scan-acc[open] > summary { background: var(--sv-bg); border-bottom: 1px solid var(--sv-border); }
        .sv-scan-acc-left { display: flex; align-items: center; gap: 10px; min-width: 0; }
        .sv-scan-caret { flex: 0 0 auto; color: var(--sv-muted); font-size: 11px; transition: transform .2s ease; }
        .sv-scan-acc[open] .sv-scan-caret { transform: rotate(90deg); }
        .sv-scan-verdict { font-size: 12.5px; font-weight: 600; }
        .sv-scan-verdict.bad { color: #f87171; }
        .sv-scan-verdict.warn { color: #fbbf24; }
        .sv-scan-verdict.ok { color: #34d399; }
        .sv-scan-verdict.idle { color: var(--sv-muted); }
        .sv-scan-body { padding: 14px 16px; }

        /* Findings */
        .sv-scan-find { border-top: 1px solid var(--sv-border); padding: 11px 0; }
        .sv-scan-find:first-of-type { border-top: 0; padding-top: 4px; }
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
        .sv-scan-empty { padding: 26px 16px; text-align: center; color: var(--sv-muted); font-size: 13px; }
    </style>

    <div wire:poll.{{ $this->getPollingInterval() }}>

        {{-- Panel at the top: only what is running, one bar each --}}
        @if ($running->isNotEmpty())
            <div class="sv-scan-section"><span class="sv-scan-dot"></span> Scanning now ({{ $running->count() }})</div>

            <div class="sv-scan-panel is-live">
                @foreach ($running as $scan)
                    @php
                        $percent = $scan->percent();
                        $found = (int) $scan->critical_count;
                        $minor = (int) $scan->warnings_count;
                    @endphp
                    <div class="sv-scan-live-row">
                        <div class="sv-scan-top">
                            <div style="min-width: 0;">
                                <div class="sv-scan-host">{{ $scan->website?->domain ?? 'Unknown site' }}</div>
                                <div class="sv-scan-sub">{{ $scan->stage ?: 'Starting...' }}</div>
                            </div>
                            <div class="sv-scan-pct">{{ $percent === null ? '—' : $percent.'%' }}</div>
                        </div>

                        <div class="sv-scan-bar {{ $percent === null ? 'is-unknown' : '' }}">
                            <div @style(['width: '.$percent.'%' => $percent !== null])></div>
                        </div>

                        <div class="sv-scan-chips">
                            @if ($scan->progress_total)
                                <span class="sv-scan-chip"><b>{{ number_format($scan->progress_done ?? 0) }}</b> / {{ number_format($scan->progress_total) }} files read</span>
                            @else
                                <span class="sv-scan-chip">Counting what there is to read</span>
                            @endif

                            @if ($scan->dirs_listed)
                                <span class="sv-scan-chip"><b>{{ number_format($scan->dirs_listed) }}</b> folders</span>
                            @endif

                            @if ($found > 0)
                                <span class="sv-scan-chip bad"><b>{{ $found }}</b> high-risk so far</span>
                            @elseif ($minor > 0)
                                <span class="sv-scan-chip warn"><b>{{ $minor }}</b> to review so far</span>
                            @elseif ($scan->progress_done)
                                <span class="sv-scan-chip ok">Nothing found so far</span>
                            @endif
                        </div>

                        @if ($scan->status === WebsiteScan::STATUS_QUEUED)
                            <div class="sv-scan-sub" style="margin-top: 8px;">
                                Waiting for a worker. If it does not start within {{ WebsiteScan::QUEUED_STALE_MINUTES }} minutes it will be reported as failed.
                            </div>
                        @endif
                    </div>
                @endforeach
            </div>
        @endif

        {{-- One collapsed row per website, worst first --}}
        <div class="sv-scan-section">Reports ({{ $websites->count() }} {{ $websites->count() === 1 ? 'website' : 'websites' }})</div>

        @if ($websites->isNotEmpty())
            <div class="sv-scan-strip">
                @if ($summary['threats'])
                    <span class="sv-scan-chip bad"><b>{{ $summary['threats'] }}</b> with threats</span>
                @endif
                @if ($summary['attention'])
                    <span class="sv-scan-chip warn"><b>{{ $summary['attention'] }}</b> needing a look</span>
                @endif
                @if ($summary['failed'])
                    <span class="sv-scan-chip bad"><b>{{ $summary['failed'] }}</b> scan failed</span>
                @endif
                @if ($summary['clean'])
                    <span class="sv-scan-chip ok"><b>{{ $summary['clean'] }}</b> nothing found</span>
                @endif
                @if ($summary['never'])
                    <span class="sv-scan-chip"><b>{{ $summary['never'] }}</b> never scanned</span>
                @endif
            </div>
        @endif

        <div class="sv-scan-panel">
            @forelse ($websites as $website)
                @php
                    $scan = $website->latestFinishedScan;
                    $rank = $website->scanAttentionRank();
                    $tone = match ($rank) {
                        0, 1 => 'bad',
                        2 => 'warn',
                        3 => 'idle',
                        default => 'ok',
                    };
                    $findings = $scan ? (array) $scan->findings : [];
                    $gaps = $scan ? (array) $scan->incomplete_reasons : [];
                @endphp

                <details class="sv-scan-acc" @if ($autoOpen && $rank <= 2) open @endif>
                    <summary>
                        <span class="sv-scan-acc-left">
                            <span class="sv-scan-caret">&#9654;</span>
                            <span style="min-width: 0;">
                                <span class="sv-scan-host">{{ $website->domain }}</span>
                                <span class="sv-scan-verdict {{ $tone }}" style="display: block;">
                                    {{ $scan ? $scan->resultSummary() : 'Never scanned' }}
                                </span>
                            </span>
                        </span>
                        <span class="sv-scan-sub" style="text-align: right;">
                            @if ($scan)
                                {{ $scan->trigger_type === 'manual' ? 'By hand' : 'Daily scan' }}
                                &middot; {{ $scan->completed_at?->diffForHumans() ?? '—' }}
                            @elseif ($website->security_scan_enabled)
                                Daily scan at {{ sprintf('%02d:00', (int) $website->security_scan_hour) }}
                            @else
                                Daily scan is off
                            @endif
                        </span>
                    </summary>

                    <div class="sv-scan-body">
                        @if (! $scan)
                            <div class="sv-scan-sub">
                                This website has not been scanned yet. Use <strong>Scan Malware (Read-Only)</strong> on the Websites page,
                                @if ($website->security_scan_enabled)
                                    or wait for its daily scan at {{ sprintf('%02d:00', (int) $website->security_scan_hour) }}.
                                @else
                                    or switch its daily scan on in the website's settings.
                                @endif
                            </div>
                        @else
                            <div class="sv-scan-chips">
                                <span class="sv-scan-chip"><b>{{ number_format($scan->files_read) }}</b> files read</span>
                                <span class="sv-scan-chip"><b>{{ number_format($scan->files_seen) }}</b> files seen</span>
                                <span class="sv-scan-chip"><b>{{ number_format($scan->dirs_listed) }}</b> folders</span>
                                @if ($scan->files_skipped)
                                    <span class="sv-scan-chip warn"><b>{{ number_format($scan->files_skipped) }}</b> not read</span>
                                @endif
                                @if ($scan->duration_seconds)
                                    <span class="sv-scan-chip">took {{ $scan->duration_seconds < 60 ? $scan->duration_seconds.'s' : round($scan->duration_seconds / 60).' min' }}</span>
                                @endif
                            </div>

                            @if ($findings !== [])
                                <div style="margin-top: 12px;">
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
                                </div>
                            @else
                                <div class="sv-scan-sub" style="margin-top: 10px;">
                                    Nothing the scanner recognises was found in the files it read.
                                </div>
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
                        @endif
                    </div>
                </details>
            @empty
                <div class="sv-scan-empty">No active websites in this workspace yet.</div>
            @endforelse
        </div>
    </div>
</x-filament-panels::page>
