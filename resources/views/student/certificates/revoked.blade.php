@extends('student.layouts.master')
@section('title', 'Certificate Revoked — DoctorsInn Elite')

@section('content')
    <div class="std-card p-4 p-md-5 text-center">
        <div class="mb-3" style="width: 56px; height: 56px; margin: 0 auto; border-radius: 50%; background: #FEF2F2; display: flex; align-items: center; justify-content: center;">
            <i class="fa-solid fa-triangle-exclamation text-danger" style="font-size: 24px;" aria-hidden="true"></i>
        </div>
        <h1 class="h5 fw-bold text-dark mb-2">Certificate Revoked</h1>
        <p class="text-muted text-sm mb-1">
            Certificate <strong style="font-family: Consolas, monospace;">{{ $certificate->certificate_number }}</strong>
            for <strong>{{ $certificate->course_title }}</strong> is no longer valid.
        </p>
        @if ($certificate->revoked_reason)
            <p class="text-muted text-sm mb-3">Reason: {{ $certificate->revoked_reason }}</p>
        @endif
        @if ($certificate->revoked_at)
            <p class="text-muted text-xs mb-3">Revoked on {{ $certificate->revoked_at->format('d M Y, h:i A') }}</p>
        @endif
        <a href="{{ route('student.certificates.index') }}" class="btn btn-sm btn-primary px-3 py-2 mt-2" style="border-radius: 6px;">Back to My Certificates</a>
    </div>
@endsection
