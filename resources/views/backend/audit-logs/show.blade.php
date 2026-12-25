@extends('backend.layouts.master')

@section('title', 'Audit Log #' . $auditLog->id)

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-title">Audit Record</h1>
        <p class="page-subtitle">{{ $auditLog->action }} — {{ $auditLog->created_at?->format('d M Y, H:i:s') }} UTC</p>
    </div>
    <div class="page-actions">
        <a href="{{ route('admin.audit-logs') }}" class="btn-adm btn-adm-outline"><i class="fa-solid fa-arrow-left"></i> Back to Audit Logs</a>
    </div>
</div>

<div class="row g-4">
    <div class="col-lg-5">
        <div class="adm-card h-100">
            <div class="adm-card-header">
                <h2 class="adm-card-title"><i class="fa-solid fa-circle-info text-primary"></i> Event Details</h2>
                <span class="adm-badge adm-badge-success">Read-only</span>
            </div>
            <div class="adm-card-body small">
                <div class="mb-2"><span class="text-muted d-block">Action</span><strong style="font-family: Consolas, monospace;">{{ $auditLog->action }}</strong></div>
                <div class="mb-2"><span class="text-muted d-block">Timestamp (UTC)</span><strong>{{ $auditLog->created_at?->format('Y-m-d H:i:s') }}</strong></div>
                <div class="mb-2"><span class="text-muted d-block">Actor</span><strong>{{ $auditLog->actor_name ?: ($auditLog->actor?->name ?? 'System / Unknown') }}</strong> @if ($auditLog->actor_email || $auditLog->actor?->email)<span class="text-muted">({{ $auditLog->actor_email ?: $auditLog->actor?->email }})</span>@endif</div>
                <div class="mb-2"><span class="text-muted d-block">Actor Admin ID</span><strong>{{ $auditLog->actor_admin_id ?? '—' }}</strong></div>
                <div class="mb-2"><span class="text-muted d-block">Target</span><strong>{{ $auditLog->target_type ?: '—' }} {{ $auditLog->target_id ? '#' . $auditLog->target_id : '' }}</strong></div>
                <div class="mb-2"><span class="text-muted d-block">IP Address</span><strong>{{ $auditLog->ip_address ?: '—' }}</strong></div>
                <div class="mb-0"><span class="text-muted d-block">User Agent</span><span style="word-break: break-word;">{{ $auditLog->user_agent ?: '—' }}</span></div>
            </div>
        </div>
    </div>
    <div class="col-lg-7">
        @foreach (['before' => 'Before Values', 'after' => 'After Values', 'metadata' => 'Safe Metadata'] as $field => $label)
            <div class="adm-card mb-4">
                <div class="adm-card-header">
                    <h2 class="adm-card-title"><i class="fa-solid fa-file-lines text-primary"></i> {{ $label }}</h2>
                </div>
                <div class="adm-card-body">
                    @if (! empty($auditLog->{$field}))
                        <pre class="mb-0 p-3 bg-light border rounded-2" style="font-size: 11.5px; white-space: pre-wrap; word-break: break-word; max-height: 360px; overflow: auto;">{{ json_encode($auditLog->{$field}, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) }}</pre>
                    @else
                        <div class="text-muted small">No {{ strtolower($label) }} recorded.</div>
                    @endif
                </div>
            </div>
        @endforeach
    </div>
</div>
@endsection
