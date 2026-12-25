@extends('backend.layouts.master')

@section('title', 'Blog & Articles Management')

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-title">Blog &amp; Medical Insights</h1>
        <p class="page-subtitle">Create drafts, schedule, publish, unpublish and archive MDCAT preparation articles.</p>
    </div>
    <div class="page-actions">
        <a href="{{ route('blog') }}" target="_blank" class="btn-adm btn-adm-outline">
            <i class="fa-solid fa-arrow-up-right-from-square"></i>
            <span>View Public Blog</span>
        </a>
        @if (app(\App\Services\PermissionService::class)->can(app(\App\Services\PermissionService::class)->actingAdmin(), 'blogs.create'))
            <a href="{{ route('admin.blogs.create') }}" class="btn-adm btn-adm-primary">
                <i class="fa-solid fa-pen-nib"></i>
                <span>Write New Article</span>
            </a>
        @endif
    </div>
</div>

@if(session('success'))
<div class="alert alert-success d-flex align-items-center gap-2 py-2 px-3 mb-3 border-0 rounded-3 text-white" style="background: #10B981; font-size: 12.5px;">
    <i class="fa-solid fa-circle-check"></i>
    <span>{{ session('success') }}</span>
</div>
@endif

@if($errors->any())
<div class="alert alert-danger py-2 px-3 mb-3 border-0 rounded-3" style="font-size: 12.5px;">
    <ul class="mb-0 ps-3">
        @foreach($errors->all() as $error)
            <li>{{ $error }}</li>
        @endforeach
    </ul>
</div>
@endif

<div class="adm-card mb-4">
    <div class="adm-card-header">
        <h2 class="adm-card-title"><i class="fa-solid fa-newspaper text-primary"></i> Articles ({{ $paginator->total() }})</h2>
        <span class="adm-badge adm-badge-success">Database Synced</span>
    </div>
    <div class="adm-card-body">
        <form method="GET" action="{{ route('admin.blogs') }}" class="row g-2 align-items-end mb-3">
            <div class="col-md-4">
                <label class="form-label small fw-bold" for="blogAdminSearch">Search</label>
                <input id="blogAdminSearch" type="search" name="search" value="{{ $search }}" class="form-control form-control-sm" placeholder="Title, slug or category">
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-bold" for="blogAdminStatus">Status</label>
                <select id="blogAdminStatus" name="status" class="form-select form-select-sm">
                    <option value="">All statuses</option>
                    @foreach (['draft' => 'Draft', 'published' => 'Published', 'scheduled' => 'Scheduled', 'archived' => 'Archived'] as $value => $label)
                        <option value="{{ $value }}" {{ $status === $value ? 'selected' : '' }}>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-3">
                <label class="form-label small fw-bold" for="blogAdminCategory">Category</label>
                <select id="blogAdminCategory" name="category" class="form-select form-select-sm">
                    <option value="">All categories</option>
                    @foreach ($categories as $cat)
                        <option value="{{ $cat }}" {{ $category === $cat ? 'selected' : '' }}>{{ $cat }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-md-2 d-flex gap-2">
                <button type="submit" class="btn-adm btn-adm-primary btn-sm">Filter</button>
                <a href="{{ route('admin.blogs') }}" class="btn-adm btn-adm-outline btn-sm">Reset</a>
            </div>
        </form>
    </div>
    <div class="table-responsive">
        <table class="adm-table">
            <thead>
                <tr>
                    <th>Article Details</th>
                    <th>Category</th>
                    <th>Author</th>
                    <th>Publication</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse($blogs as $slug => $b)
                    @php
                        $blogStatus = $b['status'] ?? 'draft';
                        $statusClass = match ($blogStatus) {
                            'published' => 'adm-badge-success',
                            'scheduled' => 'adm-badge-warning',
                            'archived' => 'adm-badge-danger',
                            default => 'adm-badge-primary',
                        };
                    @endphp
                <tr>
                    <td>
                        <div class="item-thumb-box">
                            <img src="{{ asset($b['image'] ?? 'frontend/img/blog/blog_1_1.jpg') }}" alt="Post Thumb">
                            <div>
                                <a href="{{ route('admin.blogs.edit', $slug) }}" class="title text-decoration-none hover-primary">
                                    {{ Str::limit($b['title'] ?? 'Blog Title', 45) }}
                                </a>
                                <div class="subtitle">{{ Str::limit($b['short_description'] ?? 'Article excerpt...', 55) }}</div>
                                <div class="small text-muted">/{{ $b['slug'] ?? $slug }}</div>
                            </div>
                        </div>
                    </td>
                    <td>
                        <span class="adm-badge adm-badge-primary">{{ $b['category'] ?? 'Preparation' }}</span>
                    </td>
                    <td>
                        <div class="fw-bold text-dark">{{ is_array($b['author'] ?? null) ? ($b['author']['name'] ?? 'Faculty') : ($b['author'] ?? 'Faculty') }}</div>
                    </td>
                    <td>
                        @if (!empty($b['published_at_display']))
                            <div class="fw-bold text-dark">{{ $b['published_at_display'] }}</div>
                        @else
                            <div class="text-muted">Not published</div>
                        @endif
                        <div class="small text-muted">{{ $b['read_time'] ?? '5 min read' }}</div>
                    </td>
                    <td>
                        <span class="adm-badge {{ $statusClass }}">{{ ucfirst($blogStatus) }}</span>
                    </td>
                    <td>
                        <div class="table-actions flex-wrap">
                            <a href="{{ route('admin.blogs.edit', $slug) }}" class="action-btn" title="Edit Article">
                                <i class="fa-solid fa-pen-to-square"></i>
                            </a>
                            <a href="{{ route('admin.blogs.preview', $slug) }}" target="_blank" class="action-btn" title="Preview Article">
                                <i class="fa-solid fa-eye"></i>
                            </a>
                            @if ($blogStatus === 'published')
                                <a href="{{ route('blog-details', $slug) }}" target="_blank" class="action-btn" title="View Live Article">
                                    <i class="fa-solid fa-arrow-up-right-from-square"></i>
                                </a>
                                <form action="{{ route('admin.blogs.unpublish', $slug) }}" method="POST">
                                    @csrf
                                    <button type="submit" class="action-btn" title="Unpublish"><i class="fa-solid fa-eye-slash"></i></button>
                                </form>
                            @elseif ($blogStatus === 'draft' || $blogStatus === 'scheduled' || $blogStatus === 'archived')
                                <form action="{{ route('admin.blogs.publish', $slug) }}" method="POST">
                                    @csrf
                                    <button type="submit" class="action-btn" title="Publish Now"><i class="fa-solid fa-circle-check"></i></button>
                                </form>
                            @endif
                            @if ($blogStatus !== 'archived')
                                <form action="{{ route('admin.blogs.archive', $slug) }}" method="POST" onsubmit="return confirm('Archive this article? It will no longer appear publicly.')">
                                    @csrf
                                    <button type="submit" class="action-btn" title="Archive"><i class="fa-solid fa-box-archive"></i></button>
                                </form>
                            @endif
                            <form action="{{ route('admin.blogs.delete', $slug) }}" method="POST" onsubmit="return confirm('Delete this article? This cannot be undone.')">
                                @csrf @method('DELETE')
                                <button type="submit" class="action-btn delete" title="Delete"><i class="fa-solid fa-trash-can"></i></button>
                            </form>
                        </div>
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="6" class="text-center text-muted py-4">No articles found. Adjust filters or write a new article.</td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($paginator->hasPages())
        <div class="adm-card-body d-flex justify-content-center">
            {{ $paginator->links('pagination::bootstrap-5') }}
        </div>
    @endif
</div>
@endsection
