<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\Certificate;
use App\Models\Course;
use App\Models\Enrollment;
use App\Services\CertificateService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class StudentCertificateController extends Controller
{
    public function __construct(protected CertificateService $certificates)
    {
    }

    public function index()
    {
        $user = Auth::user();

        $certificates = Certificate::query()
            ->where('user_id', $user->id)
            ->with('course:id,title,slug')
            ->orderByDesc('issued_at')
            ->get();

        $claimable = [];
        $enrollments = Enrollment::query()
            ->where('user_id', $user->id)
            ->active()
            ->with('course')
            ->orderByDesc('enrolled_at')
            ->get();

        foreach ($enrollments as $enrollment) {
            $course = $enrollment->course;
            if (! $course) {
                continue;
            }

            $claimable[] = [
                'course' => $course,
                'eligibility' => $this->certificates->eligibility($user, $course),
            ];
        }

        return view('student.certificates.index', [
            'certificates' => $certificates,
            'claimable' => $claimable,
        ]);
    }

    public function issue(Request $request, Course $course)
    {
        try {
            $certificate = $this->certificates->issue(Auth::user(), $course);

            return redirect()
                ->route('student.certificates.show', $certificate)
                ->with('success', 'Your course completion certificate is ready.');
        } catch (DomainException $e) {
            return redirect()
                ->route('student.courses')
                ->with('warning', $e->getMessage());
        }
    }

    public function show(Certificate $certificate)
    {
        $certificate = $this->ownedCertificate($certificate);

        if ($certificate->isRevoked()) {
            return response()->view('student.certificates.revoked', [
                'certificate' => $certificate,
            ], 200, [
                'Cache-Control' => 'private, no-store, max-age=0',
            ]);
        }

        return response()->view('certificates.document', [
            'certificate' => $certificate,
            'download' => false,
            'backUrl' => route('student.certificates.index'),
        ], 200, [
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    public function download(Certificate $certificate)
    {
        $certificate = $this->ownedCertificate($certificate);

        abort_if($certificate->isRevoked(), 403, 'This certificate has been revoked and cannot be downloaded.');

        $html = view('certificates.document', [
            'certificate' => $certificate,
            'download' => true,
            'backUrl' => null,
        ])->render();

        $filename = 'DoctorsInnElite-Certificate-' . preg_replace('/[^A-Za-z0-9-]/', '', $certificate->certificate_number) . '.html';

        return response($html, 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="' . $filename . '"',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }

    protected function ownedCertificate(Certificate $certificate): Certificate
    {
        abort_unless((int) $certificate->user_id === (int) Auth::id(), 404);

        return $certificate->loadMissing('course');
    }
}
