@extends('frontend.layouts.main')
@section('title', 'Verify Certificate | DoctorsInnElite')
@section('meta_description', 'Verify the authenticity of a DoctorsInnElite course completion certificate using its reference number.')

@section('content')
    <div class="breadcumb-wrapper">
        <div class="container">
            <div class="row">
                <div class="col-lg-7">
                    <div class="breadcumb-content">
                        <h1 class="breadcumb-title">Verify Certificate</h1>
                        <ul class="breadcumb-menu">
                            <li><a href="{{ route('home') }}">Home</a></li>
                            <li>Verify Certificate</li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="space">
        <div class="container">
            <div class="row justify-content-center">
                <div class="col-lg-8">
                    <div class="card border-0 shadow-sm" style="border-radius: 8px;">
                        <div class="card-body p-4 p-md-5">
                            <h2 class="h4 fw-bold text-dark mb-2">Certificate Verification</h2>
                            <p class="text-muted mb-4" style="font-size: 13.5px;">
                                Enter the certificate reference number printed on the document to confirm that it was issued by DoctorsInnElite.
                            </p>

                            <form method="GET" action="{{ route('certificates.verify') }}" class="row g-2 align-items-end mb-4">
                                <div class="col-md-8">
                                    <label for="reference" class="form-label small fw-semibold">Certificate Reference</label>
                                    <input type="text" id="reference" name="reference" value="{{ $reference }}" maxlength="100"
                                           class="form-control" placeholder="e.g. DI-CERT-20261225-ABCDEFGHIJ" required>
                                </div>
                                <div class="col-md-4">
                                    <button type="submit" class="btn btn-primary w-100 py-2 fw-semibold" style="border-radius: 8px;">Verify Certificate</button>
                                </div>
                            </form>

                            @if ($searched)
                                @if ($certificate)
                                    <div class="border rounded-3 p-3 p-md-4" style="border-color: #e7e7ef; background: #fafaff;">
                                        <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
                                            <span class="h6 fw-bold text-dark mb-0">Certificate Record</span>
                                            @if ($certificate->isValid())
                                                <span class="badge bg-success-subtle text-success border border-success-subtle px-3 py-2">Valid Certificate</span>
                                            @else
                                                <span class="badge bg-danger-subtle text-danger border border-danger-subtle px-3 py-2">Revoked</span>
                                            @endif
                                        </div>
                                        <div class="row gy-3" style="font-size: 13.5px;">
                                            <div class="col-md-6">
                                                <div class="text-muted small text-uppercase fw-semibold mb-1" style="letter-spacing: 0.05em; font-size: 10.5px;">Student</div>
                                                <div class="fw-semibold text-dark">{{ $certificate->student_name }}</div>
                                            </div>
                                            <div class="col-md-6">
                                                <div class="text-muted small text-uppercase fw-semibold mb-1" style="letter-spacing: 0.05em; font-size: 10.5px;">Course</div>
                                                <div class="fw-semibold text-dark">{{ $certificate->course_title }}</div>
                                            </div>
                                            <div class="col-md-6">
                                                <div class="text-muted small text-uppercase fw-semibold mb-1" style="letter-spacing: 0.05em; font-size: 10.5px;">Certificate Reference</div>
                                                <div class="fw-semibold text-dark" style="font-family: Consolas, monospace; font-size: 12.5px;">{{ $certificate->certificate_number }}</div>
                                            </div>
                                            <div class="col-md-3">
                                                <div class="text-muted small text-uppercase fw-semibold mb-1" style="letter-spacing: 0.05em; font-size: 10.5px;">Completed</div>
                                                <div class="fw-semibold text-dark">{{ $certificate->completed_at?->format('d M Y') ?? '—' }}</div>
                                            </div>
                                            <div class="col-md-3">
                                                <div class="text-muted small text-uppercase fw-semibold mb-1" style="letter-spacing: 0.05em; font-size: 10.5px;">Issued</div>
                                                <div class="fw-semibold text-dark">{{ $certificate->issued_at?->format('d M Y') ?? '—' }}</div>
                                            </div>
                                            @if ($certificate->isRevoked())
                                                <div class="col-12">
                                                    <div class="alert alert-danger mb-0 py-2 px-3" style="font-size: 13px;">
                                                        This certificate was revoked @if ($certificate->revoked_at) on {{ $certificate->revoked_at->format('d M Y') }} @endif
                                                        @if ($certificate->revoked_reason) — {{ $certificate->revoked_reason }} @endif
                                                    </div>
                                                </div>
                                            @endif
                                        </div>
                                    </div>
                                @else
                                    <div class="alert alert-warning mb-0 py-3 px-3" style="font-size: 13.5px;">
                                        No certificate record was found for reference
                                        <strong style="font-family: Consolas, monospace;">{{ $reference }}</strong>.
                                        Please check the reference number and try again.
                                    </div>
                                @endif
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
