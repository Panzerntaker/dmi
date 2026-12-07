@extends('admin.layout')

@section('title', 'Jejak Audit Admin')
@section('tab_label', 'Jejak Audit')

@section('admin_content')
    <div class="admin-panel">
        <div class="admin-panel__head">
            <h2>Jejak Audit Aksi Admin ({{ $logs->count() }} terbaru)</h2>
        </div>

        <form method="GET" action="{{ route('admin.audit') }}"
              style="display:flex;flex-wrap:wrap;gap:8px;padding:14px 20px;border-bottom:1px solid var(--line)">
            <input type="search" name="q" value="{{ $q }}" placeholder="Cari email / target / aksi"
                   style="flex:1;min-width:200px;height:34px;padding:0 10px;font-size:12.5px">
            <select name="action" aria-label="Filter aksi" style="width:auto;height:34px;padding:0 10px;font-size:12.5px">
                <option value="">Semua aksi</option>
                @foreach($actions as $a)
                    <option value="{{ $a }}" @selected($action === $a)>{{ $a }}</option>
                @endforeach
            </select>
            <button type="submit" class="btn btn--soft btn--sm" style="height:34px">Cari</button>
            <a href="{{ route('admin.audit') }}" class="btn btn--ghost btn--sm" style="height:34px;display:inline-flex;align-items:center">Reset</a>
        </form>

        <div style="overflow:auto">
            <table class="data admin-og-table">
                <thead>
                    <tr>
                        <th>Waktu (WIB)</th>
                        <th>Aktor</th>
                        <th>IP</th>
                        <th>Aksi</th>
                        <th>Target</th>
                        <th>Perubahan</th>
                        <th>Detail</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($logs as $log)
                        <tr>
                            <td class="mono" style="white-space:nowrap">
                                {{ $log->created_at?->timezone('Asia/Jakarta')->format('d/m/Y H:i:s') }}
                            </td>
                            <td>
                                <div style="font-weight:600">{{ $log->actor_email ?: '—' }}</div>
                                <div class="muted mono" style="font-size:10.5px">{{ $log->actor_uid }}</div>
                            </td>
                            <td class="mono" style="font-size:11px">{{ $log->ip }}</td>
                            <td><span class="badge">{{ $log->action }}</span></td>
                            <td class="mono" style="font-size:11px">{{ $log->target_id ?: '—' }}</td>
                            <td>
                                @if($log->before || $log->after)
                                    <div class="mono" style="font-size:10.5px;line-height:1.5">
                                        <span style="color:var(--ink-muted)">{{ json_encode($log->before, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</span><br>
                                        <span style="color:var(--ok)">→ {{ json_encode($log->after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</span>
                                    </div>
                                @else
                                    <span class="muted">—</span>
                                @endif
                            </td>
                            <td>
                                @if($log->meta)
                                    <details>
                                        <summary class="mono" style="font-size:10.5px;cursor:pointer">lihat</summary>
                                        <pre class="mono" style="font-size:10px;white-space:pre-wrap;max-width:360px;margin:6px 0 0">{{ json_encode($log->meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
                                    </details>
                                @else
                                    <span class="muted">—</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="7" style="text-align:center;padding:28px;color:var(--ink-muted)">
                                Belum ada aksi admin yang tercatat.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div style="padding:12px 20px;border-top:1px solid var(--line);font-size:11.5px;color:var(--ink-muted)">
            Catatan append-only: entri tidak dapat diubah atau dihapus dari aplikasi.
            Aksi baca (GET) tidak dicatat, kecuali ekspor CSV.
        </div>
    </div>
@endsection
