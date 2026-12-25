@extends('backend.layouts.master')

@section('title', 'Certificates')

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-title">Certificates</h1>
        <p class="page-subtitle">Issued course completion certificates. Revoke or restore records without altering historical snapshots.</p>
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
        <form method="GET" action="{{ route('admin.certificates') }}" class="row g-2 align-items-end">
            <div class="col-md-5 col-lg-4">
                <label class="form-label small fw-semibold mb-1" for="search">Search</label>
                <input type="text" id="search" name="search" value="{{ $search }}" class="form-control form-control-sm" placeholder="Reference, student name, course…">
            </div>
            <div class="col-md-3 col-lg-3">
                <label class="form-label small fw-semibold mb-1" for="status">Status</label>
                <select id="status" name="status" class="form-select form-select-sm">
                    <option value="">All statuses</option>
                    <option value="valid" @selected($status === 'valid')>Valid</option>
                    <option value="revoked" @selected($status === 'revoked')>Revoked</option>
                </select>
            </div>
            <div class="col-md-2 col-lg-2 d-flex gap-1">
                <button type="submit" class="btn-adm btn-adm-primary btn-sm" title="Apply filters"><i class="fa-solid fa-filter"></i></button>
                <a href="{{ route('admin.certificates') }}" class="btn-adm btn-adm-outline btn-sm" title="Reset"><i class="fa-solid fa-rotate-left"></i></a>
            </div>
        </form>
    </div>
</div>

<div class="adm-card">
    <div class="adm-card-header">
        <h2 class="adm-card-title"><i class="fa-solid fa-certificate text-primary"></i> Certificates ({{ $certificates->total() }})</h2>
    </div>
    <div class="table-responsive">
        <table class="adm-table">
            <thead>
                <tr>
                    <th>Reference</th>
                    <th>Student</th>
                    <th>Course</th>
                    <th>Completed</th>
                    <th>Issued</th>
                    <th>Status</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($certificates as $certificate)
                    <tr>
                        <td>
                            <div class="fw-semibold" style="font-family: Consolas, monospace; font-size: 11.5px;">{{ $certificate->certificate_number }}</div>
                            <a href="{{ route('certificates.verify', ['reference' => $certificate->certificate_number]) }}" target="_blank" class="small text-primary text-decoration-none">Verify page <i class="fa-solid fa-arrow-up-right-from-square" style="font-size: 10px;"></i></a>
                        </td>
                        <td>
                            <div class="fw-semibold text-dark">{{ $certificate->student_name }}</div>
                            @if ($certificate->user)
                                <div class="small text-muted">{{ $certificate->user->email }}</div>
                            @endif
                        </td>
                        <td class="small">{{ $certificate->course_title }}</td>
                        <td class="small">{{ $certificate->completed_at?->format('d M Y') ?? '—' }}</td>
                        <td class="small">{{ $certificate->issued_at?->format('d M Y') ?? '—' }}</td>
                        <td>
                            @if ($certificate->isValid())
                                <span class="adm-badge adm-badge-success">Valid</span>
                            @else
                                <span class="adm-badge adm-badge-danger">Revoked</span>
                                <div class="small text-muted mt-1">{{ $certificate->revoked_reason }}</div>
                                @if ($certificate->revokedBy)
                                    <div class="small text-muted">by {{ $certificate->revokedBy->name }}</div>
                                @endif
                            @endif
                        </td>
                        <td>
                            @if ($certificate->isValid())
                                <form method="POST" action="{{ route('admin.certificates.revoke', $certificate) }}" onsubmit="return confirm('Revoke this certificate? The record and reference number are preserved but it will no longer verify as valid.');" class="d-flex gap-1 align-items-center">
                                    @csrf
                                    <input type="text" name="reason" maxlength="180" class="form-control form-control-sm" placeholder="Reason (optional)" style="min-width: 140px;">
                                    <button type="submit" class="btn-adm btn-adm-outline btn-sm" style="color: #EF4444; border-color: #FCA5A5;">Revoke</button>
                                </form>
                            @elseif ($certificate->revoked_reason !== \App\Models\Certificate::REASON_ACCOUNT_DELETED)
                                <form method="POST" action="{{ route('admin.certificates.restore', $certificate) }}" onsubmit="return confirm('Restore this certificate to valid status?');">
                                    @csrf
                                    <button type="submit" class="btn-adm btn-adm-primary btn-sm">Restore</button>
                                </form>
                            @else
                                <span class="text-muted small">Account deleted — cannot restore</span>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="7" class="text-center text-muted py-4 small">No certificates found.</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    @if ($certificates->hasPages())
        <div class="adm-card-body">{{ $certificates->links() }}</div>
    @endif
</div>
@endsection
