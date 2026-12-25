<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\SafeRedirect;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Laravel\Socialite\Facades\Socialite;

class StudentAuthController extends Controller
{
    /**
     * Show Student Login Form
     */
    public function showLoginForm(Request $request)
    {
        $user = Auth::user();
        if ($user && $user->role === 'student' && ! $user->isAccountActive()) {
            $this->clearStudentSession();
        }

        if (Auth::check() || session()->has('user')) {
            $redirect = SafeRedirect::resolve($request->query('redirect'), $request, route('home'));
            return redirect($redirect);
        }

        return view('frontend.pages.authentication.login');
    }

    /**
     * Handle Student Login Submit
     */
    public function login(Request $request)
    {
        $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $email = trim(strtolower($request->email));
        $password = $request->password;
        $remember = $request->boolean('remember', true);

        // 1. Attempt Database Authentication
        $user = User::where('email', $email)->first();

        if ($user && $user->role === 'student' && ! $user->isAccountActive()) {
            return back()
                ->withInput($request->only('email'))
                ->with('error', 'This student account is inactive or has been deleted and can no longer sign in.');
        }

        if ($user && Hash::check($password, $user->password)) {
            Auth::login($user, $remember);

            // Sync session format for all frontend components
            session([
                'student_session_epoch' => (int) ($user->session_epoch ?? 0),
                'user' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'phone' => $user->phone,
                    'target_exam' => $user->target_exam ?? 'mdcat',
                    'avatar' => $user->avatar ?: 'student/img/icons/avatar.png',
                    'role' => $user->role,
                    'enrolled_date' => $user->created_at ? $user->created_at->format('M Y') : now()->format('M Y'),
                ],
            ]);

            if ($user->role === 'sales_agent') {
                $agent = \App\Models\SalesAgent::query()->where('user_id', $user->id)->first();
                if (! $agent || ! $agent->is_active || $user->is_active === false) {
                    Auth::logout();
                    session()->forget('user');

                    return back()->withInput($request->only('email'))
                        ->with('error', 'Your sales agent account is inactive. Contact the admin desk.');
                }

                return redirect()->route('agent.dashboard')
                    ->with('success', 'Welcome back, ' . $user->name . '!');
            }

            $redirectUrl = SafeRedirect::resolve($request->input('redirect'), $request, route('home'));

            return redirect($redirectUrl)->with('success', 'Welcome back, ' . $user->name . '!');
        }

        if ($user && $user->google_id && empty($user->password)) {
            return back()
                ->withInput($request->only('email'))
                ->with('error', 'This account uses Google Sign-In. Continue with Google below, or use "Forgot Password" to create a password for email sign-in.');
        }

        return back()
            ->withInput($request->only('email'))
            ->with('error', 'Invalid email or password. Please verify your credentials or register a free account.');
    }

    /**
     * Show Student Registration Form
     */
    public function showRegisterForm(Request $request)
    {
        if (Auth::check() || session()->has('user')) {
            return redirect()->route('home');
        }

        return view('frontend.pages.authentication.register');
    }

    /**
     * Handle Student Registration Submit
     */
    public function register(Request $request)
    {
        $fullName = trim($request->input('name') ?: trim($request->input('firstname', '') . ' ' . $request->input('lastname', '')));
        if (empty($fullName)) {
            $fullName = 'Student';
        }
        $request->merge(['name' => $fullName]);

        if ($request->filled('confirm_password') && !$request->filled('password_confirmation')) {
            $request->merge(['password_confirmation' => $request->input('confirm_password')]);
        }

        $request->validate([
            'name' => 'required|string|max:120',
            'email' => 'required|string|email|max:150|unique:users,email',
            'phone' => 'required|string|max:25',
            'target_exam' => 'nullable|string|in:mdcat,nums,army,other',
            'password' => 'required|string|min:6|confirmed',
        ], [
            'email.unique' => 'This email address is already registered. Please log in instead.',
            'password.confirmed' => 'The password confirmation does not match.',
            'password.min' => 'Password must be at least 6 characters long.',
            'phone.required' => 'Please provide your active WhatsApp or mobile number.',
        ]);

        // Clean name
        $name = trim($request->name);
        $email = strtolower(trim($request->email));
        $phone = trim($request->phone);
        $targetExam = $request->target_exam ?: 'mdcat';

        // Create new student in database
        $user = User::create([
            'name' => $name,
            'email' => $email,
            'phone' => $phone,
            'target_exam' => $targetExam,
            'role' => 'student',
            'password' => Hash::make($request->password),
            'email_verified_at' => now(),
        ]);

        // Auto-login newly registered student
        Auth::login($user, true);

        session([
            'student_session_epoch' => (int) ($user->session_epoch ?? 0),
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'target_exam' => $user->target_exam,
                'avatar' => $user->avatar ?: 'student/img/icons/avatar.png',
                'role' => $user->role,
                'enrolled_date' => now()->format('M Y'),
            ],
        ]);

        $redirectUrl = SafeRedirect::resolve($request->input('redirect'), $request, route('home'));

        return redirect($redirectUrl)->with('success', 'Account created successfully! Welcome to DoctorsInn, ' . $user->name . '.');
    }

    /**
     * Redirect to Google OAuth Provider
     */
    public function redirectToGoogle(Request $request)
    {
        $safeRedirect = SafeRedirect::resolve($request->input('redirect'), $request);
        if ($safeRedirect) {
            session(['auth_redirect' => $safeRedirect]);
        } else {
            session()->forget('auth_redirect');
        }

        $clientId = config('services.google.client_id');
        $clientSecret = config('services.google.client_secret');

        // Check if Google credentials are configured
        if (empty($clientId) || empty($clientSecret) || $clientId === 'your-google-client-id') {
            return redirect()->route('login')->with('warning', 'Google Sign-In is ready! To activate, add your GOOGLE_CLIENT_ID & GOOGLE_CLIENT_SECRET from Google Cloud Console into .env.');
        }

        try {
            return Socialite::driver('google')->redirect();
        } catch (\Throwable $e) {
            return redirect()->route('login')->with('error', 'Google Sign-In is temporarily unavailable. Please try again or use email login.');
        }
    }

    /**
     * Handle Google OAuth Callback
     */
    public function handleGoogleCallback(Request $request)
    {
        $redirectUrl = SafeRedirect::resolve(
            session()->pull('auth_redirect', route('home')),
            $request,
            route('home')
        );

        try {
            $googleUser = Socialite::driver('google')->user();
        } catch (\Throwable $e) {
            return redirect()->route('login')->with('error', 'Unable to authenticate with Google. Please try again or use email login.');
        }

        $googleId = $googleUser->getId();
        $email = strtolower(trim($googleUser->getEmail()));
        $name = $googleUser->getName() ?: 'Student';
        $avatar = $googleUser->getAvatar();

        // 1. Check if user exists by google_id OR by email
        $user = User::where('google_id', $googleId)
            ->orWhere('email', $email)
            ->first();

        if ($user) {
            if ($user->role === 'student' && ! $user->isAccountActive()) {
                return redirect()->route('login')
                    ->with('error', 'This student account is inactive or has been deleted and can no longer sign in.');
            }

            if ($user->role === 'sales_agent') {
                $agent = \App\Models\SalesAgent::query()->where('user_id', $user->id)->first();
                if (! $agent || ! $agent->is_active || $user->is_active === false) {
                    return redirect()->route('login')
                        ->with('error', 'Your sales agent account is inactive. Contact the admin desk.');
                }
            }

            // Existing user — link google_id & avatar if not set
            $user->google_id = $googleId;
            if (empty($user->avatar) && $avatar) {
                $user->avatar = $avatar;
            }
            $user->save();
        } else {
            // New user registration via Google
            $user = User::create([
                'name' => $name,
                'email' => $email,
                'google_id' => $googleId,
                'avatar' => $avatar,
                'role' => 'student',
                'target_exam' => 'mdcat',
                'email_verified_at' => now(),
            ]);
        }

        // Log the student in
        Auth::login($user, true);

        session([
            'student_session_epoch' => (int) ($user->session_epoch ?? 0),
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'phone' => $user->phone,
                'target_exam' => $user->target_exam ?? 'mdcat',
                'avatar' => $user->avatar ?: 'student/img/icons/avatar.png',
                'role' => $user->role,
                'enrolled_date' => $user->created_at ? $user->created_at->format('M Y') : now()->format('M Y'),
            ],
        ]);

        if ($user->role === 'sales_agent') {
            return redirect()->route('agent.dashboard')
                ->with('success', 'Signed in successfully with Google! Welcome, ' . $user->name . '.');
        }

        return redirect($redirectUrl)->with('success', 'Signed in successfully with Google! Welcome, ' . $user->name . '.');
    }

    /**
     * Student Logout
     */
    public function logout(Request $request)
    {
        Auth::logout();
        session()->forget('user');
        session()->invalidate();
        session()->regenerateToken();

        return redirect()->route('home')->with('success', 'You have been successfully logged out.');
    }

    protected function clearStudentSession(): void
    {
        $adminSession = session('admin_user');
        $userId = Auth::id();

        Auth::logout();
        if ($userId) {
            User::query()->whereKey($userId)->update(['remember_token' => null]);
        }
        session()->forget('user');
        session()->invalidate();
        session()->regenerateToken();

        if ($adminSession !== null) {
            session(['admin_user' => $adminSession]);
        }
    }
}
