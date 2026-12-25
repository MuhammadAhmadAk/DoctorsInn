@extends('backend.layouts.master')

@section('title', 'Student Profile — ' . $student->name)

@section('content')
@php
    $isDeleted = $student->isDeletedAccount();
    $isActive = $student->is_active !== false && ! $isDeleted;
@endphp

<div class="page-header">
    <div>
        <h1 class="page-title">{{ $student->name }}</h1>
        <p class="page-subtitle">{{ $student->email }} — manage account status, sessions, enrollments, and financial history.</p>
    </div>
    <div class="page-actions">
        <a href="{{ route('admin.students') }}" class="btn-adm btn-adm-outline"><i class="fa-solid fa-arrow-left"></i> Back to Students</a>
        @if ($canViewOrders)
            <a href="{{ route('admin.orders') }}?search={{ urlencode($student->email) }}" class="btn-adm btn-adm-outline"><i class="fa-solid fa-receipt"></i> Orders</a>
        @endif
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

<div class="row g-4">
    <div class="col-lg-4">
        <div class="adm-card mb-4">
            <div class="adm-card-header">
                <h2 class="adm-card-title"><i class="fa-solid fa-user text-primary"></i> Account Overview</h2>
                @if ($isDeleted)
                    <span class="adm-badge adm-badge-danger">Closed</span>
                @elseif ($isActive)
                    <span class="adm-badge adm-badge-success">Active</span>
                @else
                    <span class="adm-badge adm-badge-warning">Inactive</span>
                @endif
            </div>
            <div class="adm-card-body small">
                <div class="mb-2"><span class="text-muted d-block">Student ID</span><strong>#{{ $student->id }}</strong></div>
                <div class="mb-2"><span class="text-muted d-block">Email</span><strong>{{ $student->email }}</strong></div>
                <div class="mb-2"><span class="text-muted d-block">Phone</span><strong>{{ $student->phone ?: '—' }}</strong></div>
                <div class="mb-2"><span class="text-muted d-block">Target Exam</span><strong>{{ strtoupper($student->target_exam ?: 'MDCAT') }}</strong></div>
                <div class="mb-2"><span class="text-muted d-block">Joined</span><strong>{{ $student->created_at?->format('d M Y, H:i') ?? '—' }}</strong></div>
                <div class="mb-2"><span class="text-muted d-block">Last Login</span><strong>{{ $student->last_login_at?->format('d M Y, H:i') ?? '—' }}</strong></div>
                <div class="mb-2"><span class="text-muted d-block">Session Epoch</span><strong>{{ (int) ($student->session_epoch ?? 0) }}</strong></div>
                <div class="mb-0"><span class="text-muted d-block">Email Verified</span><strong>{{ $student->email_verified_at ? $student->email_verified_at->format('d M Y, H:i') : 'Not verified' }}</strong></div>

                @if ($isDeleted)
                    <div class="alert alert-light border mt-3 mb-0 py-2 px-3 small">
                        This account was closed through the account deletion workflow. Anonymized profile data and historical financial records are preserved and read-only.
                    </div>
                @endif
            </div>
        </div>

        <div class="adm-card mb-4">
            <div class="adm-card-header">
                <h2 class="adm-card-title"><i class="fa-solid fa-lock text-primary"></i> Account Actions</h2>
            </div>
            <div class="adm-card-body">
                @if ($isDeleted)
                    <div class="text-muted small">No account actions are available for closed accounts.</div>
                @else
                    @if ($canManageStatus)
                        @if ($isActive)
                            <form method="POST" action="{{ route('admin.students.status', $student) }}" onsubmit="return confirm('Deactivate this student and invalidate all active sessions? Financial records and enrollments are preserved.');" class="mb-3">
                                @csrf
                                <input type="hidden" name="action" value="deactivate">
                                <button type="submit" class="btn-adm btn-adm-outline w-100" style="color: #EF4444; border-color: #FCA5A5;"><i class="fa-solid fa-user-slash"></i> Deactivate Account</button>
                            </form>
                        @else
                            <form method="POST" action="{{ route('admin.students.status', $student) }}" onsubmit="return confirm('Reactivate this student account? The student must sign in again.');" class="mb-3">
                                @csrf
                                <input type="hidden" name="action" value="activate">
                                <button type="submit" class="btn-adm btn-adm-primary w-100"><i class="fa-solid fa-user-check"></i> Reactivate Account</button>
                            </form>
                        @endif
                    @endif

                    @if ($canManageSessions)
                        <form method="POST" action="{{ route('admin.students.logout-sessions', $student) }}" onsubmit="return confirm('Force sign-out this student from all active sessions?');" class="mb-3">
                            @csrf
                            <button type="submit" class="btn-adm btn-adm-outline w-100"><i class="fa-solid fa-arrow-right-from-bracket"></i> Force Logout All Sessions</button>
                        </form>
                    @endif

                    @if (! $canManageStatus && ! $canManageSessions)
                        <div class="text-muted small">You do not have permission to change account status or sessions.</div>
                    @endif

                    <div class="alert alert-light border mt-3 mb-0 py-2 px-3 small">
                        <i class="fa-solid fa-circle-info text-primary"></i>
                        Deactivation only blocks access and revokes sessions. Paid orders, commissions, coupon usage, payouts, and enrollments are never deleted here.
                    </div>
                @endif
            </div>
        </div>

        <div class="adm-card">
            <div class="adm-card-body d-flex flex-column gap-2">
                <div class="d-flex justify-content-between"><span class="text-muted small">Total Orders</span><strong>{{ number_format($totals['orders']) }}</strong></div>
                <div class="d-flex justify-content-between"><span class="text-muted small">Paid Total</span><strong>Rs {{ number_format($totals['paid'] / 100, 2) }}</strong></div>
                <div class="d-flex justify-content-between"><span class="text-muted small">Active Enrollments</span><strong>{{ number_format($totals['active_enrollments']) }}</strong></div>
            </div>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="adm-card mb-4">
            <div class="adm-card-header">
                <h2 class="adm-card-title"><i class="fa-solid fa-graduation-cap text-primary"></i> Enrollments ({{ $student->enrollments->count() }})</h2>
            </div>
            <div class="table-responsive">
                <table class="adm-table">
                    <thead>
                        <tr>
                            <th>Course</th>
                            <th>Status</th>
                            <th>Source</th>
                            <th>Enrolled</th>
                            <th>Expires</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($student->enrollments as $enrollment)
                            <tr>
                                <td>
                                    <div class="fw-semibold text-dark">{{ $enrollment->course?->title ?? 'Course #' . $enrollment->course_id }}</div>
                                    @if ($enrollment->order)
                                        <div class="small text-muted">Order {{ $enrollment->order->reference }}</div>
                                    @endif
                                </td>
                                <td>
                                    @php
                                        $enrollmentClass = $enrollment->isActive() ? 'adm-badge-success' : ($enrollment->isExpired() ? 'adm-badge-warning' : 'adm-badge-danger');
                                    @endphp
                                    <span class="adm-badge {{ $enrollmentClass }}">{{ $enrollment->statusLabel() }}</span>
                                </td>
                                <td><span class="small text-muted">{{ ucfirst((string) ($enrollment->source ?: '—')) }}</span></td>
                                <td class="small">{{ $enrollment->enrolled_at?->format('d M Y') ?? '—' }}</td>
                                <td class="small">{{ $enrollment->expires_at?->format('d M Y') ?? 'Lifetime' }}</td>
                                <td>
                                    <div class="d-flex gap-1 flex-wrap">
                                        @if ($canRevokeEnrollments && $enrollment->isActive())
                                            <form method="POST" action="{{ route('admin.enrollments.revoke', $enrollment) }}" onsubmit="return confirm('Revoke access to this course for the student?');">
                                                @csrf
                                                <button type="submit" class="btn-adm btn-adm-outline btn-sm" style="color: #EF4444; border-color: #FCA5A5;">Revoke</button>
                                            </form>
                                        @endif
                                        @if ($canRestoreEnrollments && $enrollment->status === \App\Models\Enrollment::STATUS_REVOKED)
                                            <form method="POST" action="{{ route('admin.enrollments.restore', $enrollment) }}" onsubmit="return confirm('Restore course access for the student?');">
                                                @csrf
                                                <button type="submit" class="btn-adm btn-adm-primary btn-sm">Restore</button>
                                            </form>
                                        @endif
                                        @if (($enrollment->isActive() && ! $canRevokeEnrollments) || ($enrollment->status === \App\Models\Enrollment::STATUS_REVOKED && ! $canRestoreEnrollments))
                                            <span class="text-muted small">—</span>
                                        @endif
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="text-center text-muted py-4 small">No enrollments recorded for this student.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        @if ($canViewCertificates)
            <div class="adm-card mb-4">
                <div class="adm-card-header">
                    <h2 class="adm-card-title"><i class="fa-solid fa-certificate text-primary"></i> Certificates ({{ $student->certificates->count() }})</h2>
                </div>
                <div class="table-responsive">
                    <table class="adm-table">
                        <thead>
                            <tr>
                                <th>Reference</th>
                                <th>Course</th>
                                <th>Completed</th>
                                <th>Issued</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($student->certificates as $certificate)
                                <tr>
                                    <td>
                                        <div class="fw-semibold" style="font-family: Consolas, monospace; font-size: 11.5px;">{{ $certificate->certificate_number }}</div>
                                        <a href="{{ route('certificates.verify', ['reference' => $certificate->certificate_number]) }}" target="_blank" class="small text-primary text-decoration-none">Verify page <i class="fa-solid fa-arrow-up-right-from-square" style="font-size: 10px;"></i></a>
                                    </td>
                                    <td class="small">{{ $certificate->course_title }}</td>
                                    <td class="small">{{ $certificate->completed_at?->format('d M Y') ?? '—' }}</td>
                                    <td class="small">{{ $certificate->issued_at?->format('d M Y') ?? '—' }}</td>
                                    <td>
                                        @if ($certificate->isValid())
                                            <span class="adm-badge adm-badge-success">Valid</span>
                                        @else
                                            <span class="adm-badge adm-badge-danger">Revoked</span>
                                            @if ($certificate->revoked_reason)
                                                <div class="small text-muted mt-1">{{ $certificate->revoked_reason }}</div>
                                            @endif
                                        @endif
                                    </td>
                                    <td>
                                        @if (! empty($certificateManagement[$certificate->id]))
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
                                        @else
                                            <span class="text-muted small">Read only</span>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="6" class="text-center text-muted py-4 small">No certificates issued to this student.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        <div class="adm-card mb-4">
            <div class="adm-card-header">
                <h2 class="adm-card-title"><i class="fa-solid fa-receipt text-primary"></i> Order &amp; Payment History ({{ $student->orders->count() }})</h2>
            </div>
            <div class="table-responsive">
                <table class="adm-table">
                    <thead>
                        <tr>
                            <th>Reference</th>
                            <th>Course</th>
                            <th>Amount</th>
                            <th>Status</th>
                            <th>Date</th>
                            <th>Receipt</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($student->orders as $order)
                            <tr>
                                <td>
                                    <div class="fw-semibold" style="font-family: Consolas, monospace; font-size: 12px;">{{ $order->reference }}</div>
                                    @if ($order->coupon_code)
                                        <div class="small text-muted">Coupon: {{ $order->coupon_code }}@if ($order->salesAgent?->user) · {{ $order->salesAgent->user->name }}@endif</div>
                                    @endif
                                </td>
                                <td class="small">{{ $order->course?->title ?? '—' }}</td>
                                <td>
                                    <div class="fw-semibold">{{ $order->finalAmountLabel() }}</div>
                                    @if ((int) $order->discount_amount > 0)
                                        <div class="small text-muted">Discount {{ $order->discountAmountLabel() }}</div>
                                    @endif
                                </td>
                                <td><span class="adm-badge {{ $order->isPaid() ? 'adm-badge-success' : ($order->status === \App\Models\Order::STATUS_PENDING ? 'adm-badge-warning' : 'adm-badge-danger') }}">{{ $order->statusLabel() }}</span></td>
                                <td class="small">{{ $order->created_at?->format('d M Y') ?? '—' }}</td>
                                <td>
                                    @if ($order->isPaid() && $canViewEnrollmentReceipts)
                                        <a href="{{ route('admin.enrollments.receipt', $order->reference) }}" target="_blank" class="btn-adm btn-adm-outline btn-sm" title="View receipt"><i class="fa-solid fa-receipt"></i></a>
                                    @elseif ($order->isPaid() && $canViewOrders)
                                        <a href="{{ route('admin.orders.receipt', $order->reference) }}" target="_blank" class="btn-adm btn-adm-outline btn-sm" title="View receipt"><i class="fa-solid fa-receipt"></i></a>
                                    @else
                                        <span class="text-muted small">—</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="6" class="text-center text-muted py-4 small">No orders recorded for this student.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>

        <div class="adm-card">
            <div class="adm-card-header">
                <h2 class="adm-card-title"><i class="fa-solid fa-clock-rotate-left text-primary"></i> Account Activity ({{ $activity->count() }})</h2>
            </div>
            <div class="table-responsive">
                <table class="adm-table">
                    <thead>
                        <tr>
                            <th>When (UTC)</th>
                            <th>Action</th>
                            <th>Actor</th>
                            <th>Summary</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($activity as $log)
                            <tr>
                                <td class="small text-nowrap">{{ $log->created_at?->format('d M Y, H:i:s') }}</td>
                                <td><span class="adm-badge adm-badge-primary" style="font-family: Consolas, monospace; font-size: 11px;">{{ $log->action }}</span></td>
                                <td class="small">{{ $log->actor_name ?: ($log->actor?->name ?? 'System') }}</td>
                                <td class="small text-muted">
                                    @if (! empty($log->after))
                                        {{ collect($log->after)->map(fn ($v, $k) => $k . ': ' . (is_scalar($v) ? (is_bool($v) ? ($v ? 'true' : 'false') : $v) : '—'))->implode(', ') }}
                                    @elseif (! empty($log->metadata))
                                        {{ collect($log->metadata)->map(fn ($v, $k) => $k . ': ' . (is_scalar($v) ? $v : '—'))->implode(', ') }}
                                    @else
                                        —
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="4" class="text-center text-muted py-4 small">No recorded administrative actions for this student yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>
@endsection
