@extends('student.layouts.master')
@section('title', 'Announcements')

@section('content')
<div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-3">
    <div>
        <h1 class="h5 fw-bold text-dark mb-1" style="letter-spacing: -0.015em;">Announcements</h1>
        <p class="text-muted text-xs mb-0">Important updates for your enrolled courses and the DoctorsInn community.</p>
    </div>
    <span class="badge-status badge-status-primary">
        <i class="fa-solid fa-bullhorn me-1"></i> {{ $unreadCount }} unread
    </span>
</div>

@if ($announcements->isEmpty())
    <div class="std-card p-4 text-center">
        <img src="{{ asset('student/img/icons/document.png') }}" alt="" width="42" height="42" class="mb-2 opacity-75">
        <h2 class="h6 fw-bold mb-1">No announcements yet</h2>
        <p class="text-muted small mb-0">New updates from your instructors and the DoctorsInn team will appear here.</p>
    </div>
@else
    <div class="d-flex flex-column gap-3">
        @foreach ($announcements as $announcement)
            <a href="{{ route('student.announcements.show', $announcement) }}" class="std-card p-3 text-decoration-none d-block announcement-row">
                <div class="d-flex align-items-start justify-content-between gap-3 flex-wrap">
                    <div class="flex-grow-1">
                        <div class="d-flex align-items-center gap-2 flex-wrap mb-1">
                            @if (! $announcement->is_read)
                                <span class="badge rounded-pill" style="background: #5C32FF; font-size: 10px;">New</span>
                            @endif
                            <span class="badge rounded-pill bg-light text-dark border" style="font-size: 10px;">
                                {{ $announcement->audienceLabel() }}
                            </span>
                        </div>
                        <h2 class="h6 fw-bold text-dark mb-1">{{ $announcement->title }}</h2>
                        <p class="text-muted small mb-1">{{ Str::limit(strip_tags($announcement->content), 160) }}</p>
                        <div class="text-muted" style="font-size: 11.5px;">
                            <i class="fa-regular fa-clock me-1"></i>{{ $announcement->published_at?->format('d M Y, H:i') }}
                            @if ($announcement->expires_at)
                                <span class="mx-1">•</span>Visible until {{ $announcement->expires_at->format('d M Y, H:i') }}
                            @endif
                        </div>
                    </div>
                    <span class="btn btn-sm btn-outline-primary rounded-3">{{ $announcement->is_read ? 'View' : 'Read' }}</span>
                </div>
            </a>
        @endforeach
    </div>

    <div class="mt-4">
        {{ $announcements->links() }}
    </div>
@endif
@endsection
