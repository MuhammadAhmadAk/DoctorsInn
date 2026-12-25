@extends('backend.layouts.master')

@section('title', 'Audit Logs')

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-title">Audit Logs</h1>
        <p class="page-subtitle">Append-only administrative activity trail. Records cannot be edited or deleted from the Admin Studio.</p>
    </div>
</div>

@foreach (['success' => '#10B981', 'error' => '#EF4444', 'warning' => '#F59E0B'] as $key => $color)
    @if (session($key))
        <div class="alert d-flex align-items-center gap-2 py-2 px-3 mb-3 border-0 rounded-3 text-white" style="background: {{ $color }}; font-size: 12.5px;">
            <i class="fa-solid fa-circle-info"></i>
            <span>{{ session($key) }}</span>
        </div>
    @endif
@endforeach

<div class="adm-card mb-4">
    <div class="adm-card-body">
        <form method="GET" action="{{ route('admin.audit-logs') }}" class="row g-2 align-items-end">
            <div class="col-md-4 col-lg-3">
                <label class="form-label small fw-semibold mb-1" for="search">Search</label>
                <input type="text" id="search" name="search" value="{{ $search }}" class="form-control form-control-sm" placeholder="Action, actor, target…">
            </div>
            <div class="col-6 col-md-3 col-lg-2">
                <label class="form-label small fw-semibold mb-1" for="action">Action</label>
                <select id="action" name="action" class="form-select form-select-sm">
                    <option value="">All actions</option>
                    @foreach ($actions as $act)
                        <option value="{{ $act }}" @selected($action === $act)>{{ $act }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-md-3 col-lg-2">
                <label class="form-label small fw-semibold mb-1" for="actor">Actor</label>
                <select id="actor" name="actor" class="form-select form-select-sm">
                    <option value="">All actors</option>
                    @foreach ($actors as $actorOption)
                        <option value="{{ $actorOption->id }}" @selected((int) $actorId === (int) $actorOption->id)>{{ $actorOption->name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-md-3 col-lg-2">
                <label class="form-label small fw-semibold mb-1" for="target_type">Target type</label>
                <select id="target_type" name="target_type" class="form-select form-select-sm">
                    <option value="">All types</option>
                    @foreach ($targetTypes as $type)
                        <option value="{{ $type }}" @selected($targetType === $type)>{{ $type }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-md-3 col-lg-1">
                <label class="form-label small fw-semibold mb-1" for="target_id">Target ID</label>
                <input type="text" id="target_id" name="target_id" value="{{ $targetId }}" class="form-control form-control-sm" placeholder="ID">
            </div>
            <div class="col-6 col-md-3 col-lg-1">
                <label class="form-label small fw-semibold mb-1" for="date_from">From</label>
                <input type="date" id="date_from" name="date_from" value="{{ $dateFrom }}" class="form-control form-control-sm">
            </div>
            <div class="col-6 col-md-3 col-lg-1">
                <label class="form-label small fw-semibold mb-1" for="date_to">To</label>
                <input type="date" id="date_to" name="date_to" value="{{ $dateTo }}" class="form-control form-control-sm">
            </div>
            <div class="col-md-3 col-lg-1 d-flex gap-1">
                <button type="submit" class="btn-adm btn-adm-primary btn-sm" title="Apply filters"><i class="fa-solid fa-filter"></i></button>
                @if ($search !== '' || $action !== '' || $actorId > 0 || $targetType !== '' || $targetId !== '' || $dateFrom !== '' || $dateTo !== '')
                    <a href="{{ route('admin.audit-logs') }}" class="btn-adm btn-adm-outline btn-sm" title="Clear filters"><i class="fa-solid fa-xmark"></i></a>
                @endif
            </div>
        </form>
    </div>
</div>

<div class="adm-card">
    <div class="adm-card-header">
        <h2 class="adm-card-title"><i class="fa-solid fa-list text-primary"></i> Activity Trail ({{ number_format($logs->total()) }})</h2>
        <span class="adm-badge adm-badge-success">Append-only</span>
    </div>
    <div class="table-responsive">
        <table class="adm-table">
            <thead>
                <tr>
                    <th>When (UTC)</th>
                    <th>Actor</th>
                    <th>Action</th>
                    <th>Target</th>
                    <th>IP</th>
                    <th>Details</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($logs as $log)
                    <tr>
                        <td class="text-nowrap">{{ $log->created_at?->format('d M Y, H:i:s') }}</td>
                        <td>
                            <div class="fw-semibold text-dark">{{ $log->actor_name ?: ($log->actor?->name ?? 'System / Unknown') }}</div>
                            <div class="small text-muted">{{ $log->actor_email ?: ($log->actor?->email ?? '') }}</div>
                        </td>
                        <td><span class="adm-badge adm-badge-primary" style="font-family: Consolas, monospace; font-size: 11px;">{{ $log->action }}</span></td>
                        <td>
                            @if ($log->target_type || $log->target_id)
                                <span class="fw-semibold">{{ $log->target_type ?: '—' }}</span>
                                @if ($log->target_id)
                                    <span class="text-muted">#{{ $log->target_id }}</span>
                                @endif
                            @else
                                <span class="text-muted">—</span>
                            @endif
                        </td>
                        <td class="small text-muted">{{ $log->ip_address ?: '—' }}</td>
                        <td>
                            <a href="{{ route('admin.audit-logs.show', $log) }}" class="btn-adm btn-adm-outline btn-sm" title="View details"><i class="fa-solid fa-eye"></i></a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="text-center py-4 text-muted">No audit records match the current filters.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="adm-card-body">
        {{ $logs->links() }}
    </div>
</div>
@endsection
