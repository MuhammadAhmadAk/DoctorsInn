<?php

namespace App\Services;

use App\Models\Certificate;
use App\Models\CourseReview;
use App\Models\Enrollment;
use App\Models\LectureProgress;
use App\Models\Notification;
use App\Models\Order;
use App\Models\TestAttempt;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class StudentAccountDeletionService
{
    public function __construct(protected PaymentService $payments)
    {
    }

    /**
     * Close a student account by tombstoning and anonymizing the user row,
     * revoking course access and removing learning activity while preserving
     * financial and sales attribution records needed for accounting/audit.
     *
     * @return array<string, int|bool>
     */
    public function delete(User $user): array
    {
        $userId = (int) $user->id;
        $avatar = null;
        $oldEmail = null;

        $result = DB::transaction(function () use ($userId, &$avatar, &$oldEmail) {
            $locked = User::query()->lockForUpdate()->find($userId);

            if (! $locked) {
                throw new DomainException('This student account no longer exists.');
            }

            if ($locked->role !== 'student') {
                throw new DomainException('Only student accounts can be deleted from the student portal.');
            }

            if ($locked->isDeletedAccount()) {
                throw new DomainException('This student account has already been deleted.');
            }

            $avatar = $locked->avatar;
            $oldEmail = $locked->email;

            $pendingOrdersCancelled = 0;
            $pendingOrders = Order::query()
                ->where('user_id', $locked->id)
                ->where('status', Order::STATUS_PENDING)
                ->get();

            foreach ($pendingOrders as $order) {
                $this->payments->markCancelled($order);
                if ($order->status === Order::STATUS_CANCELLED) {
                    $pendingOrdersCancelled++;
                }
            }

            $activeCourseIds = Enrollment::query()
                ->where('user_id', $locked->id)
                ->where('status', Enrollment::STATUS_ACTIVE)
                ->pluck('course_id')
                ->unique()
                ->values();

            $enrollmentsRevoked = Enrollment::query()
                ->where('user_id', $locked->id)
                ->where('status', Enrollment::STATUS_ACTIVE)
                ->update([
                    'status' => Enrollment::STATUS_REVOKED,
                    'updated_at' => now(),
                ]);

            foreach ($activeCourseIds as $courseId) {
                Cache::forget('lecture-access:' . $locked->id . ':' . (int) $courseId);
            }
            Cache::forget('lecture-access:' . $locked->id . ':0');

            $attemptsDeleted = TestAttempt::query()->where('user_id', $locked->id)->delete();
            $progressDeleted = LectureProgress::query()->where('user_id', $locked->id)->delete();
            $notificationsDeleted = Notification::query()->where('user_id', $locked->id)->delete();

            // Issued certificates are historical credentials: keep the record
            // and reference number, but revoke and anonymize personal fields.
            $certificatesRevoked = 0;
            if (Schema::hasTable('certificates')) {
                $certificatesRevoked = Certificate::query()
                    ->where('user_id', $locked->id)
                    ->where('status', Certificate::STATUS_VALID)
                    ->update([
                        'status' => Certificate::STATUS_REVOKED,
                        'revoked_at' => now(),
                        'revoked_reason' => Certificate::REASON_ACCOUNT_DELETED,
                        'revoked_by' => null,
                        'student_name' => 'Deleted Student',
                        'updated_at' => now(),
                    ]);
            }

            $reviewsAnonymized = 0;
            if (Schema::hasTable('course_reviews')) {
                $reviewsAnonymized = CourseReview::query()
                    ->where('user_id', $locked->id)
                    ->update([
                        'user_id' => null,
                        'name' => 'Deleted Student',
                        'email' => null,
                        'updated_at' => now(),
                    ]);
            }

            if ($oldEmail && Schema::hasTable('password_reset_tokens')) {
                DB::table('password_reset_tokens')
                    ->whereRaw('LOWER(email) = ?', [strtolower($oldEmail)])
                    ->delete();
            }

            if (Schema::hasTable('personal_access_tokens')) {
                DB::table('personal_access_tokens')
                    ->where('tokenable_type', (new User())->getMorphClass())
                    ->where('tokenable_id', $locked->id)
                    ->delete();
            }

            $locked->forceFill([
                'name' => 'Deleted Student',
                'email' => 'deleted+' . $locked->id . '-' . Str::lower(Str::random(12)) . '@deleted.invalid',
                'google_id' => null,
                'phone' => null,
                'target_exam' => null,
                'avatar' => null,
                'password' => Hash::make(Str::random(64)),
                'remember_token' => null,
                'email_verified_at' => null,
                'permissions' => null,
                'permission_denies' => null,
                'data_scope' => null,
                'is_active' => false,
                'session_epoch' => (int) ($locked->session_epoch ?? 0) + 1,
                'deleted_at' => now(),
                'last_login_at' => null,
            ])->save();

            return [
                'user_id' => (int) $locked->id,
                'pending_orders_cancelled' => $pendingOrdersCancelled,
                'enrollments_revoked' => $enrollmentsRevoked,
                'test_attempts_deleted' => $attemptsDeleted,
                'lecture_progress_deleted' => $progressDeleted,
                'notifications_deleted' => $notificationsDeleted,
                'reviews_anonymized' => $reviewsAnonymized,
                'certificates_revoked' => $certificatesRevoked,
            ];
        });

        $result['avatar_file_deleted'] = $this->deleteAvatarFile($userId, $avatar);

        SiteContentService::flushCache();

        return $result;
    }

    /**
     * Best-effort cleanup of a local avatar file inside a dedicated avatar
     * directory. External URLs, default/shared assets and missing files are
     * ignored safely outside the database transaction.
     */
    protected function deleteAvatarFile(int $userId, ?string $avatar): bool
    {
        $avatar = trim((string) $avatar);

        if ($avatar === '' || preg_match('#^(https?:)?//#i', $avatar) || str_starts_with($avatar, 'data:')) {
            return false;
        }

        $normalized = ltrim(str_replace('\\', '/', $avatar), '/');
        $directories = [
            'uploads/avatars/' => public_path('uploads/avatars'),
            'avatars/' => public_path('avatars'),
        ];

        foreach ($directories as $prefix => $base) {
            if (! str_starts_with($normalized, $prefix)) {
                continue;
            }

            $relative = substr($normalized, strlen($prefix));
            if ($relative === '' || str_contains($relative, "\0")) {
                return false;
            }

            if (! is_dir($base)) {
                return false;
            }

            $baseReal = realpath($base);
            $file = rtrim($base, '/\\') . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
            $fileReal = realpath($file);

            if (! $baseReal || ! $fileReal || ! is_file($fileReal)) {
                return false;
            }

            $basePrefix = rtrim($baseReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
            if (! Str::startsWith($fileReal, $basePrefix)) {
                return false;
            }

            try {
                if (@unlink($fileReal)) {
                    return true;
                }
            } catch (Throwable $e) {
                // Fall through to the safe warning log below.
            }

            Log::warning('Student avatar cleanup failed', ['user_id' => $userId]);

            return false;
        }

        return false;
    }
}
