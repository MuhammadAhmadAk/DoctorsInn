<?php

namespace App\Http\Controllers\Backend;

use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Services\AuditLogger;
use App\Services\CertificateService;
use App\Services\PermissionService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AdminCertificateController extends Controller
{
    public function __construct(
        protected PermissionService $rbac,
        protected AuditLogger $audit,
        protected CertificateService $certificates
    ) {
    }

    public function index(Request $request)
    {
        $actor = $this->rbac->actingAdmin();
        $search = trim((string) $request->query('search', ''));
        $status = (string) $request->query('status', '');
        if (! in_array($status, ['', Certificate::STATUS_VALID, Certificate::STATUS_REVOKED], true)) {
            $status = '';
        }

        $query = $this->scopedCertificates($actor)->with(['user', 'course', 'revokedBy']);

        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(function ($inner) use ($like) {
                $inner->where('certificate_number', 'like', $like)
                    ->orWhere('student_name', 'like', $like)
                    ->orWhere('course_title', 'like', $like);
            });
        }

        if ($status !== '') {
            $query->where('status', $status);
        }

        $certificates = $query->orderByDesc('issued_at')->paginate(20)->withQueryString();

        return view('backend.certificates.index', compact('certificates', 'search', 'status'));
    }

    public function revoke(Request $request, Certificate $certificate)
    {
        $certificate = $this->findManageable($certificate);
        $data = $request->validate([
            'reason' => 'nullable|string|max:180',
        ]);

        $reason = trim((string) ($data['reason'] ?? ''));
        if ($reason === '') {
            $reason = 'Revoked by administrator';
        }

        $before = $this->snapshot($certificate);
        $updated = DB::transaction(function () use ($certificate, $before, $reason) {
            $updated = $this->certificates->revoke($certificate, $this->rbac->actingAdmin(), $reason);
            $this->audit->record('certificate.revoked', $updated, $before, $this->snapshot($updated), [
                'certificate_id' => $updated->id,
                'certificate_number' => $updated->certificate_number,
                'student_id' => $updated->user_id,
                'course_id' => $updated->course_id,
            ]);
            return $updated;
        });

        return back()->with('success', 'Certificate ' . $updated->certificate_number . ' has been revoked.');
    }

    public function restore(Request $request, Certificate $certificate)
    {
        $certificate = $this->findManageable($certificate);

        $before = $this->snapshot($certificate);

        try {
            $updated = DB::transaction(function () use ($certificate, $before) {
                $updated = $this->certificates->restore($certificate, $this->rbac->actingAdmin());
                $this->audit->record('certificate.restored', $updated, $before, $this->snapshot($updated), [
                    'certificate_id' => $updated->id,
                    'certificate_number' => $updated->certificate_number,
                    'student_id' => $updated->user_id,
                    'course_id' => $updated->course_id,
                ]);
                return $updated;
            });
        } catch (DomainException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', 'Certificate ' . $updated->certificate_number . ' has been restored.');
    }

    protected function scopedCertificates($actor)
    {
        $query = Certificate::query();

        if (! $actor) {
            return $query->whereRaw('1 = 0');
        }

        if (! $this->rbac->hasFullDataScope($actor)) {
            $query->whereHas('course', function ($courseQuery) use ($actor) {
                $this->rbac->scopeQuery($courseQuery, $actor);
            });
        }

        return $query;
    }

    protected function findManageable(Certificate $certificate): Certificate
    {
        $actor = $this->rbac->actingAdmin();

        if (! $actor || ! $this->rbac->isActiveStaff($actor) || ! $this->rbac->can($actor, 'courses.edit')) {
            abort(403, 'You are not authorized to manage certificates.');
        }

        if (! $this->rbac->hasFullDataScope($actor)) {
            $course = $certificate->course;
            abort_unless($course && $this->rbac->canAccessRecord($course, $actor), 403, 'You do not have access to this certificate.');
        }

        return $certificate->loadMissing('course');
    }

    /**
     * @return array<string, mixed>
     */
    protected function snapshot(Certificate $certificate): array
    {
        return [
            'status' => $certificate->status,
            'revoked_at' => optional($certificate->revoked_at)->toIso8601String(),
            'revoked_reason' => $certificate->revoked_reason,
        ];
    }
}
