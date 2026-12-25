<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\Enrollment;
use App\Models\Order;
use App\Models\TestAttempt;
use App\Models\User;
use App\Services\StudentAccountDeletionService;
use DomainException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Throwable;

class StudentAccountController extends Controller
{
    public function __construct(protected StudentAccountDeletionService $deletion)
    {
    }

    public function confirm()
    {
        $user = Auth::user();

        abort_unless($user && $user->role === 'student', 403);

        $studentData = [
            'name' => $user->name ?: 'MDCAT Aspirant',
            'email' => $user->email,
            'avatar' => $user->avatar ?: 'student/img/icons/avatar.png',
            'target_exam' => strtoupper($user->target_exam ?? 'MDCAT'),
        ];

        $counts = [
            'orders' => Order::query()->where('user_id', $user->id)->count(),
            'active_enrollments' => Enrollment::query()
                ->where('user_id', $user->id)
                ->where('status', Enrollment::STATUS_ACTIVE)
                ->count(),
            'test_attempts' => TestAttempt::query()->where('user_id', $user->id)->count(),
        ];

        return view('student.account-delete', compact('studentData', 'counts'));
    }

    public function destroy(Request $request)
    {
        $user = Auth::user();

        abort_unless($user && $user->role === 'student', 403);

        $validated = $request->validate([
            'password' => ['required', 'string'],
            'confirm_deletion' => ['accepted'],
        ], [
            'password.required' => 'Please enter your current password to confirm account deletion.',
            'confirm_deletion.accepted' => 'Please confirm that you understand the consequences before deleting your account.',
        ]);

        if (! $user->password || ! Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages([
                'password' => 'The password you entered is incorrect.',
            ]);
        }

        try {
            $this->deletion->delete($user);
        } catch (DomainException $e) {
            return redirect()->route('login')->with('error', $e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return back()->with('warning', 'We could not complete account deletion right now. No changes were made; please try again.');
        }

        $adminSession = session('admin_user');

        Auth::logout();
        User::query()->whereKey($user->id)->update(['remember_token' => null]);
        session()->forget('user');
        session()->invalidate();
        session()->regenerateToken();

        if ($adminSession !== null) {
            session(['admin_user' => $adminSession]);
        }

        return redirect()->route('home')
            ->with('success', 'Your student account has been deleted, your profile was anonymized, and your course access has been closed. Financial records required for academy accounting were retained in anonymized form.');
    }
}
