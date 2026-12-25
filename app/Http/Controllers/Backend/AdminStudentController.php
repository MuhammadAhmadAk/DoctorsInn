<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\PermissionService;
use Illuminate\Http\Request;

class AdminStudentController extends Controller
{
    public function __construct(
        protected PermissionService $rbac,
        protected AuditLogger $audit
    ) {
    }

    public function show(User $student)
    {
        $this->ensureStudent($student);
        $this->authorizeStudent($student);

        $actor = $this->rbac->actingAdmin();

        $student->load([
            'enrollments' => fn ($q) => $q->with(['course', 'order'])->latest('enrolled_at'),
            'orders' => fn ($q) => $q->with(['course', 'enrollment', 'coupon', 'salesAgent.user', 'commission'])->latest('created_at'),
            'certificates' => fn ($q) => $q->with(['course', 'revokedBy'])->latest('issued_at'),
        ]);

        $canViewCertificates = $actor && $this->rbac->can($actor, 'courses.view');
        $certificateManagement = [];
        if ($canViewCertificates) {
            $canEditCertificates = $this->rbac->can($actor, 'courses.edit');
            foreach ($student->certificates as $certificate) {
                $course = $certificate->course;
                $certificateManagement[$certificate->id] = $canEditCertificates
                    && ($this->rbac->hasFullDataScope($actor) || ($course && $this->rbac->canAccessRecord($course, $actor)));
            }
        }

        $activity = AuditLog::query()
            ->where('target_type', 'User')
            ->where('target_id', $student->id)
            ->with('actor')
            ->latest('created_at')
            ->limit(50)
            ->get();

        $totals = [
            'orders' => $student->orders->count(),
            'paid' => $student->orders->where('status', Order::STATUS_PAID)->sum('amount'),
            'active_enrollments' => $student->enrollments->filter(fn ($e) => $e->isActive())->count(),
        ];

        return view('backend.students.show', [
            'student' => $student,
            'activity' => $activity,
            'totals' => $totals,
            'canManageStatus' => $actor && $this->rbac->can($actor, 'student_management.edit'),
            'canManageSessions' => $actor && $this->rbac->can($actor, 'student_management.manage_sessions'),
            'canRevokeEnrollments' => $actor && $this->rbac->can($actor, 'enrollments.revoke'),
            'canRestoreEnrollments' => $actor && $this->rbac->can($actor, 'enrollments.restore'),
            'canViewReceipts' => $actor && $this->rbac->can($actor, 'orders.view|enrollments.view'),
            'canViewOrders' => $actor && $this->rbac->can($actor, 'orders.view'),
            'canViewEnrollmentReceipts' => $actor && $this->rbac->can($actor, 'enrollments.view'),
            'canViewCertificates' => $canViewCertificates,
            'certificateManagement' => $certificateManagement,
        ]);
    }

    public function updateStatus(Request $request, User $student)
    {
        $this->ensureStudent($student);
        $this->authorizeStudent($student);

        $actor = $this->rbac->actingAdmin();
        abort_unless($actor && $this->rbac->can($actor, 'student_management.edit'), 403, 'You are not authorized to manage student account status.');

        $data = $request->validate([
            'action' => 'required|in:activate,deactivate',
        ]);

        if ($student->isDeletedAccount()) {
            return back()->with('error', 'Deleted student accounts cannot be reactivated or modified. This preserves anonymization and financial history.');
        }

        $before = [
            'is_active' => (bool) $student->is_active,
            'session_epoch' => (int) ($student->session_epoch ?? 0),
        ];

        if ($data['action'] === 'deactivate') {
            if ($student->is_active === false) {
                return back()->with('warning', 'This student account is already inactive.');
            }

            $student->forceFill([
                'is_active' => false,
                'session_epoch' => (int) ($student->session_epoch ?? 0) + 1,
                'remember_token' => null,
            ])->save();
            $message = 'Student account deactivated and active student sessions were invalidated.';
            $auditAction = 'student.deactivated';
        } else {
            if ($student->is_active !== false) {
                return back()->with('warning', 'This student account is already active.');
            }

            $student->forceFill(['is_active' => true])->save();
            $message = 'Student account reactivated. A fresh sign-in is required.';
            $auditAction = 'student.activated';
        }

        $this->audit->record($auditAction, $student, $before, [
            'is_active' => (bool) $student->is_active,
            'session_epoch' => (int) ($student->session_epoch ?? 0),
        ], [
            'student_id' => $student->id,
            'student_email' => $student->email,
        ]);

        return back()->with('success', $message);
    }

    public function revokeSessions(Request $request, User $student)
    {
        $this->ensureStudent($student);
        $this->authorizeStudent($student);

        $actor = $this->rbac->actingAdmin();
        abort_unless($actor && $this->rbac->can($actor, 'student_management.manage_sessions'), 403, 'You are not authorized to force student sign-out.');

        if ($student->isDeletedAccount()) {
            return back()->with('error', 'This student account has already been closed.');
        }

        $before = ['session_epoch' => (int) ($student->session_epoch ?? 0)];
        $student->forceFill([
            'session_epoch' => (int) ($student->session_epoch ?? 0) + 1,
            'remember_token' => null,
        ])->save();

        $this->audit->record('student.sessions_invalidated', $student, $before, [
            'session_epoch' => (int) $student->session_epoch,
        ], [
            'student_id' => $student->id,
            'student_email' => $student->email,
        ]);

        return back()->with('success', 'Active sessions for this student have been invalidated.');
    }

    protected function ensureStudent(User $user): void
    {
        if ($user->role !== 'student') {
            abort(404);
        }
    }

    protected function authorizeStudent(User $student): void
    {
        $actor = $this->rbac->actingAdmin();

        if (! $actor) {
            abort(403);
        }

        if ($this->rbac->hasFullDataScope($actor)) {
            return;
        }

        $allowed = User::query()
            ->whereKey($student->id)
            ->whereHas('enrollments.course', function ($courseQuery) use ($actor) {
                $this->rbac->scopeQuery($courseQuery, $actor);
            })
            ->exists();

        abort_unless($allowed, 403, 'You do not have access to this student.');
    }
}
