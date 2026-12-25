<?php

namespace App\Services;

use App\Models\Certificate;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\LectureProgress;
use App\Models\LectureVideo;
use App\Models\User;
use DomainException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CertificateService
{
    /**
     * Certificate progress counts only ready lectures for the course, and the
     * completion timestamp is the latest completion across those lectures.
     *
     * @return array{total: int, completed: int, percent: int, completed_at: ?Carbon}
     */
    public function progressForCourse(int $userId, int $courseId): array
    {
        $total = LectureVideo::query()
            ->where('course_id', $courseId)
            ->ready()
            ->count();

        $completedRecords = LectureProgress::query()
            ->where('user_id', $userId)
            ->where('completed', true)
            ->whereHas('lecture', function ($query) use ($courseId) {
                $query->where('course_id', $courseId)->ready();
            })
            ->get(['id', 'completed_at']);

        $completed = $completedRecords->count();
        $completedAt = $total > 0 && $completed === $total
            ? $this->resolveCompletedAt(
                $completedRecords
                    ->map(fn (LectureProgress $progress) => $progress->getRawOriginal('completed_at'))
                    ->all()
            )
            : null;

        return [
            'total' => (int) $total,
            'completed' => (int) $completed,
            'percent' => $total > 0 ? (int) round(($completed / $total) * 100) : 0,
            'completed_at' => $completedAt,
        ];
    }

    /**
     * @return array{eligible: bool, reason: ?string, message: ?string, total: int, completed: int, percent: int, completed_at: ?Carbon, certificate: ?Certificate, enrollment: ?Enrollment}
     */
    public function eligibility(User $user, Course $course): array
    {
        $progress = $this->progressForCourse((int) $user->id, (int) $course->id);
        $certificate = Certificate::query()
            ->where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->first();
        $enrollment = Enrollment::query()
            ->where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->first();

        $result = [
            'eligible' => false,
            'reason' => null,
            'message' => null,
            'total' => $progress['total'],
            'completed' => $progress['completed'],
            'percent' => $progress['percent'],
            'completed_at' => $progress['completed_at'],
            'certificate' => $certificate,
            'enrollment' => $enrollment,
        ];

        if ($certificate) {
            $result['reason'] = $certificate->isValid() ? 'already_issued' : 'revoked';
            $result['message'] = $certificate->isValid()
                ? 'Your certificate has already been issued.'
                : 'This certificate has been revoked and cannot be re-issued.';
            $result['eligible'] = $certificate->isValid();

            return $result;
        }

        if ($user->isDeletedAccount() || ! $user->isAccountActive()) {
            $result['reason'] = 'account_inactive';
            $result['message'] = 'Your student account is not active.';

            return $result;
        }

        if (! $enrollment || ! $enrollment->isActive()) {
            $result['reason'] = 'enrollment_inactive';
            $result['message'] = 'An active enrollment is required to claim a certificate.';

            return $result;
        }

        if ($progress['total'] <= 0) {
            $result['reason'] = 'no_lectures';
            $result['message'] = 'This course has no lectures available for completion.';

            return $result;
        }

        if ($progress['completed'] < $progress['total']) {
            $result['reason'] = 'incomplete';
            $result['message'] = 'Complete all lectures in this course to claim your certificate.';

            return $result;
        }

        $result['eligible'] = true;
        $result['reason'] = 'eligible';
        $result['message'] = 'You are eligible to claim this certificate.';

        return $result;
    }

    /**
     * Issue (or return) the single certificate for a student/course pair.
     * Eligibility is always evaluated server-side from persisted records.
     */
    public function issue(User $user, Course $course): Certificate
    {
        $certificate = DB::transaction(function () use ($user, $course) {
            $lockedUser = User::query()->whereKey($user->id)->lockForUpdate()->first();
            if (! $lockedUser) {
                throw new DomainException('Student account could not be found.');
            }

            $existing = Certificate::query()
                ->where('user_id', $lockedUser->id)
                ->where('course_id', $course->id)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                if ($existing->isRevoked()) {
                    throw new DomainException('This certificate has been revoked and cannot be re-issued.');
                }

                return $existing;
            }

            $eligibility = $this->eligibility($lockedUser, $course);
            if (! $eligibility['eligible']) {
                throw new DomainException($eligibility['message'] ?: 'You are not eligible for this certificate.');
            }

            $completedAt = $eligibility['completed_at'];
            $issuedAt = now();
            $studentName = trim((string) ($lockedUser->name ?: 'Student'));
            $courseTitle = trim((string) ($course->title ?: 'Course'));

            $number = $this->generateNumber($issuedAt);

            return Certificate::create([
                'user_id' => $lockedUser->id,
                'course_id' => $course->id,
                'certificate_number' => $number,
                'student_name' => Str::limit($studentName, 180, ''),
                'course_title' => Str::limit($courseTitle, 180, ''),
                'completed_at' => $completedAt,
                'issued_at' => $issuedAt,
                'status' => Certificate::STATUS_VALID,
                'lectures_total' => $eligibility['total'],
                'lectures_completed' => $eligibility['completed'],
            ]);
        });

        return $certificate->fresh();
    }

    public function revoke(Certificate $certificate, ?User $actor, string $reason = 'Revoked by administrator'): Certificate
    {
        if ($certificate->isRevoked()) {
            return $certificate;
        }

        $reason = trim($reason);
        if ($reason === '') {
            $reason = 'Revoked by administrator';
        }

        $certificate->forceFill([
            'status' => Certificate::STATUS_REVOKED,
            'revoked_at' => now(),
            'revoked_reason' => Str::limit($reason, 180, ''),
            'revoked_by' => $actor?->id,
        ])->save();

        return $certificate->fresh();
    }

    public function restore(Certificate $certificate, ?User $actor): Certificate
    {
        if ($certificate->isValid()) {
            return $certificate;
        }

        if ($certificate->revoked_reason === Certificate::REASON_ACCOUNT_DELETED) {
            throw new DomainException('Certificates revoked due to account deletion cannot be restored.');
        }

        $user = $certificate->user;
        if (! $user || $user->isDeletedAccount() || ! $user->isAccountActive()) {
            throw new DomainException('This certificate belongs to an inactive or deleted student account.');
        }

        $certificate->forceFill([
            'status' => Certificate::STATUS_VALID,
            'revoked_at' => null,
            'revoked_reason' => null,
            'revoked_by' => null,
        ])->save();

        return $certificate->fresh();
    }

    public function findByReference(string $reference): ?Certificate
    {
        $reference = strtoupper(trim($reference));
        if ($reference === '' || strlen($reference) > 64) {
            return null;
        }

        return Certificate::query()
            ->where('certificate_number', $reference)
            ->first();
    }

    /**
     * @return array<int, Certificate>
     */
    public function forUser(User $user): array
    {
        return Certificate::query()
            ->where('user_id', $user->id)
            ->with('course:id,title,slug')
            ->orderByDesc('issued_at')
            ->get()
            ->all();
    }

    protected function resolveCompletedAt(array $timestamps): ?Carbon
    {
        if ($timestamps === []) {
            return null;
        }

        $timezone = (string) (config('app.timezone') ?: 'UTC');
        $latest = null;

        foreach ($timestamps as $value) {
            if ($value === null) {
                return null;
            }

            $raw = trim((string) $value);
            if ($raw === '' || str_starts_with($raw, '0000-00-00')) {
                return null;
            }

            try {
                $parsed = Carbon::parse($raw, $timezone)->setTimezone($timezone);
            } catch (\Throwable $e) {
                return null;
            }

            if ($latest === null || $parsed->greaterThan($latest)) {
                $latest = $parsed;
            }
        }

        return $latest;
    }

    protected function generateNumber(Carbon $issuedAt): string
    {
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $number = 'DI-CERT-' . $issuedAt->format('Ymd') . '-' . strtoupper(Str::random(10));
            if (! Certificate::query()->where('certificate_number', $number)->exists()) {
                return $number;
            }
        }

        return 'DI-CERT-' . $issuedAt->format('Ymd') . '-' . strtoupper(bin2hex(random_bytes(8)));
    }
}
