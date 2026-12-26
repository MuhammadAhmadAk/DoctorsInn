@extends('backend.layouts.master')

@section('title', 'Course Handouts')

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-title">Course Handouts</h1>
        <p class="page-subtitle">Assign each handout file to its owning course. Students can download a handout only when actively enrolled in an owning course; unmapped files are denied.</p>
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

@if ($errors->any())
    <div class="alert alert-danger py-2 px-3 mb-3" style="font-size: 12.5px;">
        {{ $errors->first() }}
    </div>
@endif

<div class="adm-card mb-4">
    <div class="adm-card-header">
        <h2 class="adm-card-title"><i class="fa-solid fa-paperclip text-primary"></i> Assign Handout to Course</h2>
    </div>
    <div class="adm-card-body">
        @if ($courses->isEmpty())
            <p class="text-muted small mb-0">No courses are available for your account scope.</p>
        @elseif ($files->isEmpty())
            <p class="text-muted small mb-0">No handout files were found in private or legacy handout storage.</p>
        @else
            <form method="POST" action="{{ route('admin.handouts.assign') }}" class="row g-2 align-items-end">
                @csrf
                <div class="col-md-6">
                    <label class="form-label small fw-semibold mb-1" for="assign_file">Handout file</label>
                    <select name="file_name" id="assign_file" class="form-select form-select-sm" required>
                        <option value="">Select a stored handout…</option>
                        @foreach ($files as $file)
                            <option value="{{ $file['file_name'] }}" @selected(old('file_name') === $file['file_name'])>
                                {{ $file['file_name'] }} ({{ $file['disk'] === 'learning' ? 'private' : 'legacy' }})
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-4">
                    <label class="form-label small fw-semibold mb-1" for="assign_course">Owning course</label>
                    <select name="course_id" id="assign_course" class="form-select form-select-sm" required>
                        <option value="">Select a course…</option>
                        @foreach ($courses as $course)
                            <option value="{{ $course->id }}" @selected((string) old('course_id') === (string) $course->id)>{{ $course->title }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <button type="submit" class="btn-adm btn-adm-primary btn-sm w-100">Assign</button>
                </div>
            </form>
        @endif
    </div>
</div>

<div class="adm-card mb-4">
    <div class="adm-card-header">
        <h2 class="adm-card-title"><i class="fa-solid fa-link text-primary"></i> Ownership Mappings ({{ $mappings->count() }})</h2>
    </div>
    <div class="table-responsive">
        <table class="adm-table">
            <thead>
                <tr>
                    <th>Handout file</th>
                    <th>Owning course</th>
                    <th>Storage</th>
                    <th>Assigned by</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($mappings as $mapping)
                    <tr>
                        <td>
                            <div class="fw-semibold text-dark" style="font-family: Consolas, monospace; font-size: 11.5px;">{{ $mapping->file_name }}</div>
                            @if (! in_array($mapping->file_name, $existingNames, true))
                                <span class="adm-badge adm-badge-danger">File missing</span>
                            @endif
                        </td>
                        <td class="small">{{ $mapping->course?->title ?? '—' }}</td>
                        <td class="small">{{ $mapping->disk === 'learning' ? 'Private' : 'Legacy public' }}</td>
                        <td class="small">{{ $mapping->uploader?->name ?? 'System / backfill' }}</td>
                        <td>
                            <form method="POST" action="{{ route('admin.handouts.destroy', $mapping) }}" onsubmit="return confirm('Remove this handout ownership mapping? The stored file will not be deleted.');">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="btn-adm btn-adm-outline btn-sm" style="color: #EF4444; border-color: #FCA5A5;">Unassign</button>
                            </form>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="5" class="text-center text-muted py-4 small">No handout ownership mappings yet.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

<div class="adm-card">
    <div class="adm-card-header">
        <h2 class="adm-card-title"><i class="fa-solid fa-triangle-exclamation text-warning"></i> Unmapped Files ({{ $unmappedFiles->count() }})</h2>
    </div>
    <div class="table-responsive">
        <table class="adm-table">
            <thead>
                <tr>
                    <th>Handout file</th>
                    <th>Storage</th>
                    <th>Size</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($unmappedFiles as $file)
                    <tr>
                        <td style="font-family: Consolas, monospace; font-size: 11.5px;">{{ $file['file_name'] }}</td>
                        <td class="small">{{ $file['disk'] === 'learning' ? 'Private' : 'Legacy public' }}</td>
                        <td class="small">{{ $file['size_bytes'] ? number_format($file['size_bytes'] / 1024, 1) . ' KB' : '—' }}</td>
                        <td><span class="adm-badge adm-badge-danger">Unmapped — students denied</span></td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="4" class="text-center text-muted py-4 small">All stored handout files are mapped to a course.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>
@endsection
