@extends('student.layouts.master')
@section('title', 'My Certificates — DoctorsInn Elite')

@section('content')
    <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-3">
        <div>
            <h1 class="h5 fw-bold text-dark mb-1" style="letter-spacing: -0.015em;">My Certificates</h1>
            <p class="text-muted text-xs mb-0">View, print and download your course completion certificates</p>
        </div>
    </div>

    <div class="std-card mb-4">
        <div class="p-3 border-bottom">
            <h2 class="h6 fw-bold text-dark mb-0">Issued Certificates ({{ $certificates->count() }})</h2>
        </div>
        @if ($certificates->isEmpty())
            <div class="p-4 text-center">
                <p class="text-muted text-sm mb-0">You have not earned a certificate yet. Complete all lectures of an active course to claim yours.</p>
            </div>
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0" style="font-size: 13px;">
                    <thead style="background: #f8fafc;">
                        <tr>
                            <th class="ps-3">Course</th>
                            <th>Certificate Reference</th>
                            <th>Issued</th>
                            <th>Status</th>
                            <th class="text-end pe-3">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($certificates as $certificate)
                            <tr>
                                <td class="ps-3 fw-semibold text-dark">{{ $certificate->course_title }}</td>
                                <td><span style="font-family: Consolas, monospace; font-size: 12px;">{{ $certificate->certificate_number }}</span></td>
                                <td>{{ $certificate->issued_at?->format('d M Y') ?? '—' }}</td>
                                <td>
                                    @if ($certificate->isValid())
                                        <span class="badge bg-success-subtle text-success border border-success-subtle">Valid</span>
                                    @else
                                        <span class="badge bg-danger-subtle text-danger border border-danger-subtle">Revoked</span>
                                        @if ($certificate->revoked_reason)
                                            <div class="small text-muted mt-1">{{ $certificate->revoked_reason }}</div>
                                        @endif
                                    @endif
                                </td>
                                <td class="text-end pe-3">
                                    <div class="d-inline-flex gap-1">
                                        <a href="{{ route('student.certificates.show', $certificate) }}" class="btn btn-sm btn-light border" style="border-radius: 6px;">View</a>
                                        @if ($certificate->isValid())
                                            <a href="{{ route('student.certificates.download', $certificate) }}" class="btn btn-sm btn-primary" style="border-radius: 6px;">Download</a>
                                        @endif
                                        <a href="{{ route('certificates.verify', ['reference' => $certificate->certificate_number]) }}" target="_blank" class="btn btn-sm btn-light border" style="border-radius: 6px;" title="Public verification page">Verify</a>
                                    </div>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <div class="std-card">
        <div class="p-3 border-bottom">
            <h2 class="h6 fw-bold text-dark mb-0">Course Completion Status</h2>
        </div>
        @if (empty($claimable))
            <div class="p-4 text-center">
                <p class="text-muted text-sm mb-0">You have no active enrollments. <a href="{{ route('course') }}">Browse courses</a></p>
            </div>
        @else
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0" style="font-size: 13px;">
                    <thead style="background: #f8fafc;">
                        <tr>
                            <th class="ps-3">Course</th>
                            <th>Progress</th>
                            <th>Certificate</th>
                            <th class="text-end pe-3">Action</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($claimable as $item)
                            @php
                                $course = $item['course'];
                                $eligibility = $item['eligibility'];
                                $certificate = $eligibility['certificate'] ?? null;
                            @endphp
                            <tr>
                                <td class="ps-3 fw-semibold text-dark">{{ $course->title }}</td>
                                <td>{{ (int) ($eligibility['completed'] ?? 0) }}/{{ (int) ($eligibility['total'] ?? 0) }} lectures ({{ (int) ($eligibility['percent'] ?? 0) }}%)</td>
                                <td>
                                    @if ($certificate)
                                        @if ($certificate->isValid())
                                            <span class="badge bg-success-subtle text-success border border-success-subtle">Issued</span>
                                            <span class="ms-1" style="font-family: Consolas, monospace; font-size: 11.5px;">{{ $certificate->certificate_number }}</span>
                                        @else
                                            <span class="badge bg-danger-subtle text-danger border border-danger-subtle">Revoked</span>
                                        @endif
                                    @elseif (($eligibility['reason'] ?? '') === 'eligible')
                                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle">Ready to claim</span>
                                    @elseif (($eligibility['reason'] ?? '') === 'no_lectures')
                                        <span class="text-muted small">No lectures configured</span>
                                    @else
                                        <span class="text-muted small">{{ $eligibility['message'] ?? 'Not yet eligible' }}</span>
                                    @endif
                                </td>
                                <td class="text-end pe-3">
                                    @if ($certificate && $certificate->isValid())
                                        <a href="{{ route('student.certificates.show', $certificate) }}" class="btn btn-sm btn-primary" style="border-radius: 6px;">View Certificate</a>
                                    @elseif (! $certificate && ($eligibility['reason'] ?? '') === 'eligible')
                                        <form method="POST" action="{{ route('student.certificates.issue', $course) }}" class="d-inline">
                                            @csrf
                                            <button type="submit" class="btn btn-sm btn-primary" style="border-radius: 6px;">Claim Certificate</button>
                                        </form>
                                    @elseif ($certificate && $certificate->isRevoked())
                                        <a href="{{ route('student.certificates.show', $certificate) }}" class="btn btn-sm btn-light border" style="border-radius: 6px;">Details</a>
                                    @else
                                        <span class="text-muted small">—</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
@endsection
