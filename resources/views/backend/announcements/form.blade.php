@extends('backend.layouts.master')

@section('title', $announcement->exists ? 'Edit Announcement' : 'New Announcement')

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-title">{{ $announcement->exists ? 'Edit Announcement' : 'New Announcement' }}</h1>
        <p class="page-subtitle">Only published, currently active announcements are visible to their target audience.</p>
    </div>
    <div class="page-actions">
        <a href="{{ route('admin.announcements') }}" class="btn-adm btn-adm-outline"><i class="fa-solid fa-arrow-left"></i> Back</a>
    </div>
</div>

@if ($errors->any())
    <div class="alert alert-danger py-2 px-3 mb-3 rounded-3" style="font-size: 12.5px;">
        <ul class="mb-0 ps-3">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    </div>
@endif

@if (session('error'))
    <div class="alert alert-danger py-2 px-3 mb-3 rounded-3" style="font-size: 12.5px;">{{ session('error') }}</div>
@endif

<form method="POST" action="{{ $announcement->exists ? route('admin.announcements.update', $announcement) : route('admin.announcements.store') }}">
    @csrf
    @if ($announcement->exists)
        @method('PUT')
    @endif

    <div class="row g-4">
        <div class="col-lg-8">
            <div class="adm-card">
                <div class="adm-card-header">
                    <h2 class="adm-card-title"><i class="fa-solid fa-pen-nib text-primary"></i> Content</h2>
                </div>
                <div class="adm-card-body">
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="title">Title</label>
                        <input type="text" id="title" name="title" class="form-control" maxlength="180" value="{{ old('title', $announcement->title) }}" required>
                    </div>
                    <div class="mb-0">
                        <label class="form-label small fw-semibold" for="content">Content</label>
                        <textarea id="content" name="content" class="form-control" rows="10" maxlength="50000" required>{{ old('content', $announcement->content) }}</textarea>
                        <div class="form-text">Plain text is displayed safely with line breaks; HTML is not rendered.</div>
                    </div>
                </div>
            </div>
        </div>

        <div class="col-lg-4">
            <div class="adm-card mb-4">
                <div class="adm-card-header">
                    <h2 class="adm-card-title"><i class="fa-solid fa-sliders text-primary"></i> Publication</h2>
                </div>
                <div class="adm-card-body">
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="status">Status</label>
                        <select id="status" name="status" class="form-select" required>
                            @foreach (['draft' => 'Draft', 'scheduled' => 'Scheduled', 'published' => 'Published', 'archived' => 'Archived'] as $value => $label)
                                <option value="{{ $value }}" @selected(old('status', $announcement->status ?? 'draft') === $value)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="published_at">Publication date</label>
                        <input type="datetime-local" id="published_at" name="published_at" class="form-control" value="{{ old('published_at', optional($announcement->published_at)->format('Y-m-d\TH:i')) }}">
                        <div class="form-text">Leave empty to publish immediately. Future dates become scheduled.</div>
                    </div>
                    <div class="mb-0">
                        <label class="form-label small fw-semibold" for="expires_at">Expiry date (optional)</label>
                        <input type="datetime-local" id="expires_at" name="expires_at" class="form-control" value="{{ old('expires_at', optional($announcement->expires_at)->format('Y-m-d\TH:i')) }}">
                        <div class="form-text">After this date the announcement is hidden from students.</div>
                    </div>
                </div>
            </div>

            <div class="adm-card mb-4">
                <div class="adm-card-header">
                    <h2 class="adm-card-title"><i class="fa-solid fa-users text-primary"></i> Audience</h2>
                </div>
                <div class="adm-card-body">
                    <div class="mb-3">
                        <label class="form-label small fw-semibold" for="audience_type">Target audience</label>
                        <select id="audience_type" name="audience_type" class="form-select" required>
                            <option value="all" @selected(old('audience_type', $announcement->audience_type ?? 'all') === 'all')>All active students</option>
                            <option value="course" @selected(old('audience_type', $announcement->audience_type ?? 'all') === 'course')>Students enrolled in a course</option>
                        </select>
                    </div>
                    <div class="mb-0">
                        <label class="form-label small fw-semibold" for="course_id">Course (for course-specific announcements)</label>
                        <select id="course_id" name="course_id" class="form-select">
                            <option value="">— Select course —</option>
                            @foreach ($courses as $course)
                                <option value="{{ $course->id }}" @selected((string) old('course_id', $announcement->course_id) === (string) $course->id)>{{ $course->title }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
            </div>

            <div class="d-flex gap-2">
                <button type="submit" class="btn-adm btn-adm-primary"><i class="fa-solid fa-floppy-disk"></i> Save Announcement</button>
                <a href="{{ route('admin.announcements') }}" class="btn-adm btn-adm-outline">Cancel</a>
            </div>
        </div>
    </div>
</form>
@endsection
