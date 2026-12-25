@extends('student.layouts.master')
@section('title', $announcement->title)

@section('content')
<div class="d-flex align-items-center justify-content-between mb-3 flex-wrap gap-2">
    <a href="{{ route('student.announcements') }}" class="btn btn-sm btn-outline-secondary rounded-3">
        <i class="fa-solid fa-arrow-left me-1"></i> All Announcements
    </a>
    <span class="badge-status badge-status-primary"><i class="fa-solid fa-bullhorn me-1"></i> {{ $announcement->audienceLabel() }}</span>
</div>

<article class="std-card p-4">
    <h1 class="h5 fw-bold text-dark mb-2">{{ $announcement->title }}</h1>
    <div class="d-flex flex-wrap gap-3 text-muted mb-3" style="font-size: 12px;">
        <span><i class="fa-regular fa-clock me-1"></i>Published {{ $announcement->published_at?->format('d M Y, H:i') }}</span>
        @if ($announcement->course && $announcement->audience_type === 'course')
            <span><i class="fa-solid fa-book-open me-1"></i>{{ $announcement->course->title }}</span>
        @endif
        @if ($announcement->expires_at)
            <span><i class="fa-solid fa-hourglass-half me-1"></i>Visible until {{ $announcement->expires_at->format('d M Y, H:i') }}</span>
        @endif
        @if ($read)
            <span><i class="fa-solid fa-check me-1"></i>Read {{ $read->read_at?->format('d M Y, H:i') }}</span>
        @endif
    </div>
    <hr>
    <div class="text-dark" style="font-size: 14px; line-height: 1.7; overflow-wrap: anywhere;">
        {!! nl2br(e($announcement->content)) !!}
    </div>
</article>
@endsection
