<?php

namespace App\Http\Controllers;

use App\Models\LectureProgress;
use App\Models\LectureSubtitle;
use App\Models\LectureVideo;
use App\Models\User;
use App\Services\LectureStreamService;
use App\Services\LectureSubtitleService;
use App\Services\PermissionService;
use App\Services\VideoProcessingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

class LectureStreamController extends Controller
{
    public function __construct(
        protected LectureStreamService $streams,
        protected LectureSubtitleService $subtitles,
        protected VideoProcessingService $videoProcessor
    ) {
    }

    /**
     * Signed endpoint serving both HLS playlists and media segments.
     */
    public function stream(Request $request, LectureVideo $video, string $file)
    {
        $this->authorizeView($request, $video);

        if ($video->status !== 'ready') {
            abort(404);
        }

        $path = $this->streams->resolveFile($video, $file);
        if (! $path) {
            abort(404);
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        if ($this->streams->isPlaylist($file)) {
            $expires = $this->streams->playbackExpiry();
            $content = @file_get_contents($path);
            if ($content === false) {
                abort(404);
            }

            $rewritten = $this->streams->rewritePlaylist($video, $file, $content, $expires);

            return response($rewritten, 200, [
                'Content-Type' => 'application/vnd.apple.mpegurl',
                'Cache-Control' => 'private, max-age=30',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        $mime = [
            'ts' => 'video/mp2t',
            'm4s' => 'video/iso.segment',
            'mp4' => 'video/mp4',
            'key' => 'application/octet-stream',
        ][$extension] ?? 'application/octet-stream';

        return response()->file($path, [
            'Content-Type' => $mime,
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, max-age=3600, immutable',
            'X-Content-Type-Options' => 'nosniff',
            'Accept-Ranges' => 'bytes',
        ]);
    }

    /**
     * Direct-progress fallback for lectures uploaded while FFmpeg is unavailable.
     */
    public function streamOriginal(Request $request, LectureVideo $video)
    {
        $this->authorizeView($request, $video);

        if ($video->status !== 'ready' || $video->hls_path || ! $this->videoProcessor->isDirectPlaybackPath($video->original_path)) {
            abort(404);
        }

        $path = $video->originalAbsolutePath();
        if (! $path) {
            abort(404);
        }

        return response()->file($path, [
            'Content-Type' => $video->mime_type ?: 'video/mp4',
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, max-age=3600',
            'X-Content-Type-Options' => 'nosniff',
            'Accept-Ranges' => 'bytes',
        ]);
    }

    public function playbackUrl(Request $request, LectureVideo $video): JsonResponse
    {
        $this->authorizeView($request, $video);

        if ($video->status !== 'ready' || (! $video->hls_path && ! $this->videoProcessor->isDirectPlaybackPath($video->original_path))) {
            $message = $video->status !== 'ready'
                ? ($video->error_message ?: 'This lecture is still being processed.')
                : ($video->error_message ?: 'This lecture video format is not supported for direct playback.');

            return response()->json([
                'ready' => false,
                'status' => $video->status,
                'message' => $message,
            ], 409);
        }

        return response()->json([
            'ready' => true,
            'url' => $this->streams->playbackUrl($video),
            'type' => $this->streams->playbackMime($video),
            'subtitles' => $this->subtitles->playbackTracks($video),
            'expires_in' => (int) config('video.playback_url_ttl_minutes', 180) * 60,
        ]);
    }

    /**
     * Signed, authorised WebVTT delivery for a lecture subtitle track.
     */
    public function streamSubtitle(Request $request, LectureVideo $video, LectureSubtitle $subtitle)
    {
        if ((int) $subtitle->lecture_video_id !== (int) $video->id) {
            abort(404);
        }

        $this->authorizeView($request, $video);

        if ($video->status !== 'ready') {
            abort(404);
        }

        $path = $this->subtitles->streamAbsolutePath($subtitle);
        if (! $path) {
            abort(404);
        }

        $content = @file_get_contents($path);
        if ($content === false) {
            abort(404);
        }

        return response($content, 200, [
            'Content-Type' => 'text/vtt; charset=UTF-8',
            'Content-Disposition' => 'inline; filename="' . $subtitle->language_code . '.vtt"',
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function saveProgress(Request $request, LectureVideo $video): JsonResponse
    {
        $user = Auth::user();
        $userId = (int) ($user?->id ?? 0);
        if (! $userId) {
            return response()->json(['saved' => false, 'message' => 'Authentication required.'], 401);
        }

        if (! $user->isAccountActive()) {
            return response()->json(['saved' => false, 'message' => 'Your student account is no longer active.'], 403);
        }

        if (! $this->streams->canView($video, false, true, $userId)) {
            return response()->json(['saved' => false, 'message' => 'You do not have access to this lecture.'], 403);
        }

        if ($video->status !== 'ready') {
            return response()->json(['saved' => false, 'message' => 'This lecture is not ready for playback yet.'], 409);
        }

        $data = $request->validate([
            'position' => 'nullable|numeric|min:0',
            'duration' => 'nullable|numeric|min:0',
        ]);

        $position = (int) floor((float) ($data['position'] ?? 0));
        $duration = (int) floor((float) ($data['duration'] ?? 0));
        if ($duration <= 0) {
            $duration = (int) ($video->duration_seconds ?? 0);
        }

        $percent = $duration > 0 ? (int) min(100, round(($position / $duration) * 100)) : 0;
        $threshold = (int) config('video.completion_threshold', 90);
        $isComplete = $duration > 0 && ($percent >= $threshold || $position >= $duration - 2);

        $userExists = User::whereKey($userId)->exists();
        if (! $userExists) {
            return response()->json(['saved' => false, 'completed' => false, 'percent' => $percent]);
        }

        $progress = LectureProgress::firstOrNew([
            'user_id' => $userId,
            'lecture_video_id' => $video->id,
        ]);

        $progress->fill([
            'course_id' => $video->course_id,
            'topic_id' => $video->topic_id,
            'position_seconds' => $position,
            'duration_seconds' => $duration,
            'percent' => $percent,
            'last_watched_at' => now(),
        ]);

        if ($isComplete && ! $progress->completed) {
            $progress->completed = true;
            $progress->completed_at = now();
            $progress->percent = max($percent, $threshold);
        }

        if ($progress->completed) {
            $progress->percent = max($percent, (int) $progress->percent);
        }

        $progress->save();

        return response()->json([
            'saved' => true,
            'completed' => (bool) $progress->completed,
            'percent' => (int) $progress->percent,
            'position' => $position,
        ]);
    }

    /**
     * Admin helper used by the studio preview (session-protected route group).
     */
    public function adminPlaybackUrl(LectureVideo $video): JsonResponse
    {
        if (! $this->adminCanAccessLecture($video)) {
            abort(403, 'Your staff account is not authorized for this lecture.');
        }

        if ($video->status !== 'ready' || (! $video->hls_path && ! $this->videoProcessor->isDirectPlaybackPath($video->original_path))) {
            $message = $video->error_message ?: ($video->status !== 'ready'
                ? 'Lecture is still being processed.'
                : 'This lecture video format is not supported for direct playback.');

            return response()->json([
                'ready' => false,
                'status' => $video->status,
                'progress' => $video->progress,
                'message' => $message,
            ], 409);
        }

        return response()->json([
            'ready' => true,
            'url' => $this->streams->playbackUrl($video),
            'type' => $this->streams->playbackMime($video),
            'subtitles' => $this->subtitles->playbackTracks($video),
            'expires_in' => (int) config('video.playback_url_ttl_minutes', 180) * 60,
        ]);
    }

    protected function authorizeView(Request $request, LectureVideo $video): void
    {
        if ($request->session()->has('admin_user')) {
            if ($this->adminCanAccessLecture($video)) {
                return;
            }

            abort(403, 'Your staff account is not authorized for this lecture.');
        }

        $user = Auth::user();

        if (! $user) {
            abort(403, 'You are not allowed to watch this lecture.');
        }

        if (! $user->isAccountActive()) {
            abort(403, 'Your student account is no longer active.');
        }

        $userId = (int) $user->id;

        // HLS players request dozens of segments per lecture; cache the
        // access decision together with the enrollment expiry so a cached
        // allow can never outlive the enrollment timestamp.
        $cacheKey = 'lecture-access:' . $userId . ':' . ($video->course_id ?? 0);
        $cached = Cache::get($cacheKey);
        $nowTimestamp = now()->getTimestamp();

        if (is_array($cached) && ! empty($cached['allowed'])) {
            $expiresAt = $cached['expires_at'] ?? null;
            if ($expiresAt === null || (int) $expiresAt > $nowTimestamp) {
                return;
            }
        }

        Cache::forget($cacheKey);

        $access = $this->streams->courseAccess($userId, $video->course_id);

        if (! $access['allowed'] || ($access['expires_at'] !== null && (int) $access['expires_at'] <= $nowTimestamp)) {
            abort(403, 'You are not allowed to watch this lecture.');
        }

        Cache::put($cacheKey, $access, now()->addMinutes(5));
    }

    protected function adminCanAccessLecture(LectureVideo $video): bool
    {
        $rbac = app(PermissionService::class);
        $rbac->flushCache();
        $actor = $rbac->actingAdmin();

        if (! $actor || ! $rbac->isActiveStaff($actor) || ! $rbac->can($actor, 'courses.view')) {
            return false;
        }

        if ($rbac->hasFullDataScope($actor)) {
            return true;
        }

        if ($rbac->canAccessRecord($video, $actor)) {
            return true;
        }

        return $video->course ? $rbac->canAccessRecord($video->course, $actor) : false;
    }
}
