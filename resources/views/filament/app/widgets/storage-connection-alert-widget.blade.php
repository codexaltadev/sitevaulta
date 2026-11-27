<x-filament-widgets::widget>
    <div role="alert" style="background:rgba(239,68,68,0.08);border:1px solid rgba(239,68,68,0.45);border-radius:12px;padding:16px 18px;">
        <strong style="display:block;font-size:14px;color:#dc2626;margin-bottom:6px;">
            Backups are failing: {{ count($storages) === 1 ? 'a backup storage is' : count($storages).' backup storages are' }} not connected
        </strong>
        <p style="font-size:13px;color:var(--sv-muted);margin:0 0 10px 0;">
            Backups that go to {{ count($storages) === 1 ? 'it' : 'them' }} fail and are not saved anywhere until the connection is fixed.
        </p>
        <ul style="margin:0;padding:0;list-style:none;display:grid;gap:8px;">
            @foreach ($storages as $storage)
                <li style="font-size:13px;color:var(--sv-text);">
                    <a href="{{ $storage['url'] }}" style="font-weight:600;color:#dc2626;text-decoration:underline;">{{ $storage['name'] }}</a>
                    @if ($storage['error'])
                        <span style="color:var(--sv-muted);"> — {{ $storage['error'] }}</span>
                    @endif
                </li>
            @endforeach
        </ul>
    </div>
</x-filament-widgets::widget>
