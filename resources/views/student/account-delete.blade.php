@extends('student.layouts.master')
@section('title', 'Delete Student Account — DoctorsInn Elite')

@section('content')

    {{-- Page Header --}}
    <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-3">
        <div>
            <h1 class="h5 fw-bold text-dark mb-1" style="letter-spacing: -0.015em;">Delete Student Account</h1>
            <p class="text-muted text-xs mb-0">Review exactly what will be removed, anonymized, or retained before confirming.</p>
        </div>
        <a href="{{ route('student.settings') }}" class="btn btn-sm btn-light border fw-semibold px-3 py-2 text-xs" style="border-radius: 6px;">
            Back to Settings
        </a>
    </div>

    {{-- Account Snapshot --}}
    <div class="std-card p-4 mb-4">
        <div class="d-flex align-items-center gap-3 flex-wrap">
            <img src="{{ asset($studentData['avatar']) }}" alt="{{ $studentData['name'] }}" style="width: 48px; height: 48px; border-radius: 50%; border: 1px solid var(--std-border); object-fit: cover;">
            <div class="flex-grow-1">
                <div class="fw-bold text-dark" style="font-size: 14px;">{{ $studentData['name'] }}</div>
                <div class="text-muted text-xs">{{ $studentData['email'] }}</div>
            </div>
            <div class="d-flex align-items-center gap-2 flex-wrap">
                <span class="badge-status badge-status-light">Orders: {{ $counts['orders'] }}</span>
                <span class="badge-status badge-status-light">Active Enrollments: {{ $counts['active_enrollments'] }}</span>
                <span class="badge-status badge-status-light">Test Attempts: {{ $counts['test_attempts'] }}</span>
            </div>
        </div>
    </div>

    <div class="row gy-4">
        <div class="col-lg-7">
            <div class="std-card p-4" style="border: 1px solid #FECACA;">
                <h2 class="h6 fw-bold text-danger mb-1">What happens when you delete your account</h2>
                <p class="text-muted text-xs mb-3">
                    This closes your student login and cannot be undone. It is not a full erasure of payment records required for academy accounting.
                </p>

                <div class="mb-3">
                    <div class="fw-semibold text-dark text-xs mb-2 text-uppercase" style="letter-spacing: 0.04em;">Removed or closed</div>
                    <ul class="text-muted text-xs mb-0 ps-3" style="line-height: 1.8;">
                        <li>Your profile details (name, email, phone, target exam, avatar, Google link) are cleared or replaced with anonymized values.</li>
                        <li>You will be signed out everywhere and your password / Google sign-in will no longer work for this account.</li>
                        <li>All active course access is revoked immediately and active enrollments are marked revoked.</li>
                        <li>Your mock-test attempts and results, lecture progress, notifications, and pending payment sessions are removed or cancelled.</li>
                        <li>Any completion certificates you earned are revoked and anonymized as “Deleted Student”; the certificate reference is preserved for verification history and can no longer be downloaded.</li>
                    </ul>
                </div>

                <div class="mb-3">
                    <div class="fw-semibold text-dark text-xs mb-2 text-uppercase" style="letter-spacing: 0.04em;">Retained for financial and sales records</div>
                    <ul class="text-muted text-xs mb-0 ps-3" style="line-height: 1.8;">
                        <li>Paid orders, payment references, receipt data, coupon usage, Sales Agent attribution, commissions, and payouts remain intact.</li>
                        <li>These records are linked to your anonymized account ID so financial history and referral accounting stay accurate.</li>
                        <li>Any course reviews you posted are anonymized as “Deleted Student”; the rating and comment remain unless removed by an admin.</li>
                    </ul>
                </div>

                <div class="alert alert-warning py-2 px-3 mb-0" role="alert" style="font-size: 12px; border-radius: 6px;">
                    If you signed in only with Google and have not set a password, set one in Profile &amp; Settings first so you can confirm this action.
                </div>
            </div>
        </div>

        <div class="col-lg-5">
            <div class="std-card p-4">
                <h2 class="h6 fw-bold text-dark mb-1">Final confirmation</h2>
                <p class="text-muted text-xs mb-3">Enter your current password and tick the confirmation box to delete this student account.</p>

                @if ($errors->any())
                    <div class="alert alert-danger py-2 px-3 mb-3" role="alert" style="font-size: 12px; border-radius: 6px;">
                        <ul class="mb-0 ps-3">
                            @foreach ($errors->all() as $error)
                                <li>{{ $error }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                <form action="{{ route('student.account.destroy') }}" method="POST">
                    @csrf
                    @method('DELETE')

                    <div class="mb-3">
                        <label for="deleteAccountPassword" class="form-label text-xs fw-semibold text-dark mb-1">Current Password</label>
                        <input type="password" name="password" id="deleteAccountPassword" class="form-control" autocomplete="current-password" required style="font-size: 13px; border-radius: 6px;">
                    </div>

                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="confirm_deletion" id="confirmDeletionCheck" value="1" {{ old('confirm_deletion') ? 'checked' : '' }} required>
                        <label class="form-check-label text-xs text-dark" for="confirmDeletionCheck">
                            I understand that my student account will be closed, my course access and learning history will be removed, my certificates will be revoked, and retained financial records will remain anonymized.
                        </label>
                    </div>

                    <button type="submit" class="btn btn-sm btn-danger w-100 py-2 fw-semibold" style="border-radius: 6px;">
                        Delete My Student Account
                    </button>
                </form>
            </div>
        </div>
    </div>

@endsection
