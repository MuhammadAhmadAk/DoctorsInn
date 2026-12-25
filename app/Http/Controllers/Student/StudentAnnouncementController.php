<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\AnnouncementRead;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class StudentAnnouncementController extends Controller
{
    protected function student()
    {
        $user = Auth::user();

        if (! $user) {
            return null;
        }

        if ($user->role !== 'student') {
            abort(403, 'Announcements are only available to student accounts.');
        }

        if (! $user->isAccountActive()) {
            abort(403, 'This student account is not active.');
        }

        return $user;
    }

    public function index(Request $request)
    {
        $user = $this->student();
        if (! $user) {
            return redirect()->route('login')->with('warning', 'Please sign in to view announcements.');
        }

        $visible = Announcement::query()->visibleTo($user);

        $unreadCount = (clone $visible)
            ->whereDoesntHave('reads', fn ($q) => $q->where('user_id', $user->id))
            ->count();

        $announcements = $visible
            ->with('course')
            ->withExists(['reads as is_read' => fn ($q) => $q->where('user_id', $user->id)])
            ->latest('published_at')
            ->latest('id')
            ->paginate(10)
            ->withQueryString();

        return view('student.announcements.index', compact('announcements', 'unreadCount'));
    }

    public function show(Announcement $announcement)
    {
        $user = $this->student();
        if (! $user) {
            return redirect()->route('login')->with('warning', 'Please sign in to view announcements.');
        }

        $announcement = Announcement::query()
            ->visibleTo($user)
            ->whereKey($announcement->id)
            ->with('course')
            ->firstOrFail();

        $read = AnnouncementRead::query()
            ->where('announcement_id', $announcement->id)
            ->where('user_id', $user->id)
            ->first();

        if (! $read) {
            $read = AnnouncementRead::create([
                'announcement_id' => $announcement->id,
                'user_id' => $user->id,
                'read_at' => now(),
            ]);
        }

        return view('student.announcements.show', compact('announcement', 'read'));
    }
}
