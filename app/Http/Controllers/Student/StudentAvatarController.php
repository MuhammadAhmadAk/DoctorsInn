<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\StudentAvatarService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class StudentAvatarController extends Controller
{
    public function __construct(protected StudentAvatarService $avatars)
    {
    }

    public function store(Request $request)
    {
        $user = $this->authorizedStudent();

        $request->validate([
            'avatar' => ['required', 'file', 'max:2048', 'mimes:jpeg,jpg,png,webp'],
        ]);

        try {
            $this->avatars->replace($user, $request->file('avatar'));
        } catch (\RuntimeException $e) {
            return back()->withErrors(['avatar' => $e->getMessage()]);
        } catch (\Throwable $e) {
            Log::error('Student avatar upload failed', [
                'user_id' => $user->id,
                'exception' => get_class($e),
            ]);
            return back()->withErrors(['avatar' => 'Unable to update your profile photo right now. Please try again.']);
        }

        return back()->with('success', 'Profile photo updated.');
    }

    public function destroy(Request $request)
    {
        $user = $this->authorizedStudent();

        try {
            $this->avatars->remove($user);
        } catch (\Throwable $e) {
            Log::error('Student avatar removal failed', [
                'user_id' => $user->id,
                'exception' => get_class($e),
            ]);
            return back()->withErrors(['avatar' => 'Unable to remove your profile photo right now. Please try again.']);
        }

        return back()->with('success', 'Profile photo removed.');
    }

    protected function authorizedStudent(): User
    {
        $user = Auth::user();
        abort_unless($user && $user->role === 'student' && $user->isAccountActive(), 403);

        return $user;
    }
}
