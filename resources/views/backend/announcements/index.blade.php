@extends('backend.layouts.master')

@section('title', 'Announcements')

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-title">Announcements</h1>
        <p class="page-subtitle">Publish notices to all students or a specific course. Drafts, scheduled, expired and archived items stay hidden from students.</p>
    </div>
    <div class="page-actions d-flex flex-wrap gap-2 align-items-center">
        <form action="{{ route('admin.announcements') }}" method="GET" class="d-flex flex-wrap align-items-center gap-2">
            <input type="text" name="search" value="{{ $search }}" class="form-control form-control-sm" placeholder="Search title or content…" style="min-width: 200px;">
            <select name="status" class="form-select form-select-sm" style="min-width: 140px;">
                <option value="">All statuses</option>
                @foreach (['draft' => 'Draft', 'scheduled' => 'Scheduled', 'published' => 'Published', 'expired' => 'Expired', 'archived' => 'Archived'] as $key => $label)
                    <option value="{{ $key }}" @selected($statusFilter === $key)>{{ $label }}</option>
                @endforeach
            </select>
            <button type="submit" class="btn-adm btn-adm-outline"><i class="fa-solid fa-magnifying-glass"></i></button>
            @if ($search !== '' || $statusFilter !== '')
                <a href="{{ route('admin.announcements') }}" class="btn-adm btn-adm-outline" title="Clear filters"><i class="fa-solid fa-xmark"></i></a>
            @endif
        </form>
        @if (app(\App\Services\PermissionService::class)->can(app(\App\Services\PermissionService::class)->actingAdmin(), 'announcements.create'))
            <a href="{{ route('admin.announcements.create') }}" class="btn-adm btn-adm-primary"><i class="fa-solid fa-plus"></i> New Announcement</a>
        @endif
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

<div class="row g-3 mb-4">
    @foreach (['all' => 'Total', 'draft' => 'Drafts', 'published' => 'Published', 'archived' => 'Archived'] as $key => $label)
        <div class="col-6 col-xl-3">
            <div class="adm-card h-100">
                <div class="adm-card-body d-flex align-items-center gap-3">
                    <div class="stat-icon info" style="width: 44px; height: 44px; font-size: 18px;"><i class="fa-solid fa-bullhorn"></i></div>
                    <div>
                        <div class="fw-bold text-dark" style="font-size: 20px;">{{ number_format($counts[$key] ?? 0) }}</div>
                        <div class="small text-muted">{{ $label }}</div>
                    </div>
                </div>
            </div>
        </div>
    @endforeach
</div>

<div class="adm-card">
    <div class="adm-card-header">
        <h2 class="adm-card-title"><i class="fa-solid fa-bullhorn text-primary"></i> Announcement Library ({{ number_format($announcements->total()) }})</h2>
        <span class="adm-badge adm-badge-success">Live Database</span>
    </div>
    <div class="table-responsive">
        <table class="adm-table">
            <thead>
                <tr>
                    <th>Announcement</th>
                    <th>Audience</th>
                    <th>Status</th>
                    <th>Published</th>
                    <th>Expires</th>
                    <th>Updated By</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($announcements as $announcement)
                    @php
                        $effective = $announcement->effectiveStatus();
                        $badge = $announcement->statusBadgeClass();
                    @endphp
                    <tr>
                        <td>
                            <div class="fw-bold text-dark">{{ $announcement->title }}</div>
                            <div class="small text-muted">{{ Str::limit(strip_tags($announcement->content), 90) }}</div>
                        </td>
                        <td>
                            <span class="adm-badge adm-badge-primary">{{ $announcement->audienceLabel() }}</span>
                            @if ($announcement->audience_type === 'course' && $announcement->course)
                                <div class="small text-muted mt-1">{{ $announcement->course->title }}</div>
                            @endif
                        </td>
                        <td><span class="adm-badge {{ $badge }}">{{ ucfirst($effective) }}</span></td>
                        <td>{{ $announcement->published_at?->format('d M Y, H:i') ?? '—' }}</td>
                        <td>{{ $announcement->expires_at?->format('d M Y, H:i') ?? '—' }}</td>
                        <td>{{ $announcement->updater?->name ?? $announcement->creator?->name ?? '—' }}</td>
                        <td>
                            <div class="d-flex flex-wrap gap-1">
                                @if (app(\App\Services\PermissionService::class)->can(app(\App\Services\PermissionService::class)->actingAdmin(), 'announcements.edit'))
                                    <a href="{{ route('admin.announcements.edit', $announcement) }}" class="btn-adm btn-adm-outline btn-sm" title="Edit"><i class="fa-solid fa-pen"></i></a>
                                @endif
                                @if ($effective !== 'published' && app(\App\Services\PermissionService::class)->can(app(\App\Services\PermissionService::class)->actingAdmin(), 'announcements.publish'))
                                    <form method="POST" action="{{ route('admin.announcements.publish', $announcement) }}" class="d-inline">
                                        @csrf
                                        <button type="submit" class="btn-adm btn-adm-outline btn-sm text-success" title="Publish"><i class="fa-solid fa-cloud-arrow-up"></i></button>
                                    </form>
                                @endif
                                @if ($effective === 'published' && app(\App\Services\PermissionService::class)->can(app(\App\Services\PermissionService::class)->actingAdmin(), 'announcements.publish'))
                                    <form method="POST" action="{{ route('admin.announcements.unpublish', $announcement) }}" class="d-inline">
                                        @csrf
                                        <button type="submit" class="btn-adm btn-adm-outline btn-sm text-warning" title="Unpublish"><i class="fa-solid fa-eye-slash"></i></button>
                                    </form>
                                @endif
                                @if ($effective !== 'archived' && app(\App\Services\PermissionService::class)->can(app(\App\Services\PermissionService::class)->actingAdmin(), 'announcements.archive'))
                                    <form method="POST" action="{{ route('admin.announcements.archive', $announcement) }}" class="d-inline">
                                        @csrf
                                        <button type="submit" class="btn-adm btn-adm-outline btn-sm" title="Archive"><i class="fa-solid fa-folder-open"></i></button>
                                    </form>
                                @endif
                                @if (app(\App\Services\PermissionService::class)->can(app(\App\Services\PermissionService::class)->actingAdmin(), 'announcements.delete'))
                                    <form method="POST" action="{{ route('admin.announcements.delete', $announcement) }}" class="d-inline" onsubmit="return confirm('Delete this announcement permanently? This cannot be undone.');">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn-adm btn-adm-outline btn-sm text-danger" title="Delete"><i class="fa-solid fa-trash"></i></button>
                                    </form>
                                @endif
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="text-center py-4 text-muted">No announcements found. Create your first announcement to reach students.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="adm-card-body">
        {{ $announcements->links() }}
    </div>
</div>
@endsection
