<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\EnrollmentService;
use App\Services\PaymentReceiptService;
use App\Services\PermissionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminEnrollmentController extends Controller
{
    public function __construct(
        protected EnrollmentService $enrollments,
        protected PermissionService $rbac,
        protected PaymentReceiptService $receipts,
        protected AuditLogger $audit
    ) {
    }

    public function index(Request $request)
    {
        $search = trim((string) $request->query('search', ''));
        $status = in_array($request->query('status'), ['active', 'expired', 'revoked'], true)
            ? $request->query('status')
            : '';

        $actor = $this->rbac->actingAdmin();
        $canSeeAll = $actor && $this->rbac->hasFullDataScope($actor);
        $courseScope = function ($courseQuery) use ($actor) {
            $this->rbac->scopeQuery($courseQuery, $actor);
        };

        $enrollmentBase = Enrollment::query();
        $orderBase = Order::query();
        if (! $canSeeAll) {
            $enrollmentBase->whereHas('course', $courseScope);
            $orderBase->whereHas('course', $courseScope);
        }

        $query = (clone $enrollmentBase)->with(['user', 'course', 'order'])->latest('enrolled_at');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->whereHas('user', function ($u) use ($search) {
                    $u->where('name', 'like', '%' . $search . '%')
                        ->orWhere('email', 'like', '%' . $search . '%');
                })->orWhereHas('course', function ($c) use ($search) {
                    $c->where('title', 'like', '%' . $search . '%');
                });
            });
        }

        if ($status === 'active') {
            $query->active();
        } elseif ($status === 'expired') {
            $query->expired();
        } elseif ($status === 'revoked') {
            $query->where('status', Enrollment::STATUS_REVOKED);
        }

        $enrollments = $query->paginate(15)->withQueryString();

        $stats = [
            'active' => (clone $enrollmentBase)->active()->count(),
            'expired' => (clone $enrollmentBase)->expired()->count(),
            'revoked' => (clone $enrollmentBase)->where('status', Enrollment::STATUS_REVOKED)->count(),
            'paid_total' => (int) (clone $orderBase)->where('status', Order::STATUS_PAID)->sum('amount'),
            'pending_orders' => (int) (clone $orderBase)->where('status', Order::STATUS_PENDING)->count(),
        ];

        $orders = (clone $orderBase)->with(['user', 'course'])->latest()->limit(12)->get();

        $coursesQuery = Course::query()
            ->where('is_active', true)
            ->orderBy('title');
        if (! $canSeeAll) {
            $this->rbac->scopeQuery($coursesQuery, $actor);
        }
        $courses = $coursesQuery->get(['id', 'title', 'price']);

        return view('backend.enrollments.index', compact(
            'enrollments',
            'orders',
            'courses',
            'stats',
            'search',
            'status'
        ));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'email' => 'required|email',
            'course_id' => 'required|integer|exists:courses,id',
            'notes' => 'nullable|string|max:255',
        ]);

        $user = User::query()->where('email', strtolower(trim($data['email'])))->first();

        if (! $user || $user->role !== 'student' || ! $user->isAccountActive()) {
            return back()->withInput()->with('error', 'Manual enrollments are only available for active student accounts.');
        }

        $course = Course::findOrFail($data['course_id']);
        abort_unless($this->rbac->canAccessRecord($course), 403, 'You do not have access to this course.');

        if ($user->hasAccessToCourse($course->id)) {
            return back()->with('warning', $user->name . ' already has active access to ' . $course->title . '.');
        }

        $enrollment = DB::transaction(function () use ($user, $course, $data) {
            $enrollment = $this->enrollments->enroll($user, $course, 'manual', null, $data['notes'] ?? null);

            $this->audit->record('enrollment.created', $enrollment, [], [
                'user_id' => $user->id,
                'course_id' => $course->id,
                'status' => $enrollment->status,
                'source' => 'manual',
            ], [
                'student_email' => $user->email,
                'course' => $course->title,
            ]);

            return $enrollment;
        });

        return back()->with('success', $user->name . ' enrolled in ' . $course->title . '.');
    }

    public function revoke(Enrollment $enrollment)
    {
        $enrollment->loadMissing('course');
        abort_unless($this->rbac->canAccessCourseRecord($enrollment), 403, 'You do not have access to this enrollment.');

        if (! $enrollment->isActive()) {
            return back()->with('warning', 'This enrollment is already inactive.');
        }

        $before = ['status' => $enrollment->status, 'expires_at' => $enrollment->expires_at?->toDateTimeString()];

        DB::transaction(function () use ($enrollment, $before) {
            $this->enrollments->revoke($enrollment);
            $enrollment->refresh();

            $this->audit->record('enrollment.revoked', $enrollment, $before, [
                'status' => $enrollment->status,
                'expires_at' => $enrollment->expires_at?->toDateTimeString(),
            ], [
                'user_id' => $enrollment->user_id,
                'course_id' => $enrollment->course_id,
            ]);
        });

        return back()->with('success', 'Enrollment revoked. The student can no longer open this classroom.');
    }

    public function restore(Enrollment $enrollment)
    {
        $enrollment->loadMissing(['user', 'course']);
        abort_unless($this->rbac->canAccessCourseRecord($enrollment), 403, 'You do not have access to this enrollment.');

        $user = $enrollment->user;
        $course = $enrollment->course;

        if (! $user || ! $course) {
            return back()->with('error', 'The student or course linked to this enrollment no longer exists.');
        }

        if ($user->role !== 'student' || ! $user->isAccountActive()) {
            return back()->with('error', 'Enrollments can only be restored for active student accounts.');
        }

        $before = ['status' => $enrollment->status, 'expires_at' => $enrollment->expires_at?->toDateTimeString()];

        $restored = DB::transaction(function () use ($user, $course, $enrollment, $before) {
            $restored = $this->enrollments->enroll($user, $course, 'manual', $enrollment->order, $enrollment->notes);

            $this->audit->record('enrollment.restored', $restored, $before, [
                'status' => $restored->status,
                'expires_at' => $restored->expires_at?->toDateTimeString(),
            ], [
                'user_id' => $user->id,
                'course_id' => $course->id,
                'student_email' => $user->email,
            ]);

            return $restored;
        });

        return back()->with('success', 'Enrollment restored for ' . $user->name . '.');
    }

    public function receipt(string $reference)
    {
        $order = $this->receiptOrder($reference);
        $response = $this->receipts->view($order, true);
        $this->audit->record('order.receipt_viewed', $order, [], [], ['reference' => $order->reference]);

        return $response;
    }

    public function downloadReceipt(string $reference)
    {
        $order = $this->receiptOrder($reference);
        $response = $this->receipts->download($order, true);
        $this->audit->record('order.receipt_downloaded', $order, [], [], ['reference' => $order->reference]);

        return $response;
    }

    protected function receiptOrder(string $reference): Order
    {
        $order = Order::query()
            ->where('reference', $reference)
            ->with(['user', 'course'])
            ->firstOrFail();

        abort_unless($order->isPaid(), 404);
        abort_unless($this->rbac->canAccessCourseRecord($order), 403, 'You do not have access to this receipt.');

        return $order;
    }
}
