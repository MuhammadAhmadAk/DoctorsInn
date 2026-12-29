@php
    $navbarStreak = 0;
    $navbarUnread = 0;
    $navbarUser = auth()->user();
    if ($navbarUser) {
        try {
            $navbarMetrics = app(\App\Services\StudentMetricsService::class);
            $navbarStreak = $navbarMetrics->stats($navbarUser->id)['study_streak_days'];
            $navbarUnread = $navbarMetrics->unreadNotifications($navbarUser->id);
        } catch (\Throwable $e) {
            $navbarStreak = 0;
            $navbarUnread = 0;
        }
    }
@endphp
<header class="student-navbar">
    <!-- Left: Mobile Toggle & Study Streak -->
    <div class="d-flex align-items-center gap-3">
        <button type="button" class="btn btn-sm btn-light d-lg-none p-2 border rounded-3" id="sidebarToggleBtn" aria-label="Toggle Sidebar" aria-controls="studentSidebar" aria-expanded="false">
            <i class="fa-solid fa-bars" aria-hidden="true"></i>
        </button>

        <div class="d-none d-sm-flex align-items-center gap-2">
            <span class="navbar-streak-pill">
                <i class="fa-solid fa-fire text-warning" aria-hidden="true"></i>
                <span>{{ $navbarStreak }}-Day Study Streak</span>
            </span>
        </div>
    </div>

    <!-- Center: MDCAT Countdown Pill -->
    <div class="d-none d-md-flex align-items-center">
        @php
            $examDate = \Carbon\Carbon::create(2026, 8, 25);
            $daysLeft = max(1, (int) now()->diffInDays($examDate, false));
        @endphp
        <div class="navbar-countdown-pill">
            <i class="fa-solid fa-calendar-days text-primary" aria-hidden="true"></i>
            <span>MDCAT 2026: <b>{{ $daysLeft }} Days Left</b></span>
        </div>
    </div>

    <!-- Right Controls -->
    <div class="d-flex align-items-center gap-2 gap-sm-3">
        <!-- Quick Resume Classroom Button -->
        <a href="{{ route('student.classroom', 'mdcat-reboot-60-day') }}" class="btn btn-sm btn-primary d-none d-xl-inline-flex align-items-center gap-2 px-3 py-1 rounded-pill fw-semibold" style="font-size: 12.5px;">
            <i class="fa-solid fa-play" aria-hidden="true"></i>
            <span>Resume Study</span>
        </a>

        <!-- Notifications -->
        <a href="{{ route('notifications') }}" class="btn btn-sm position-relative rounded-circle border bg-white text-secondary" title="Notifications" style="width: 38px; height: 38px; display: flex; align-items: center; justify-content: center; border-color: var(--std-border) !important;">
            <i class="fa-regular fa-bell" aria-hidden="true"></i>
            @if ($navbarUnread > 0)
                <span class="position-absolute top-0 start-100 translate-middle p-1 bg-danger border border-light rounded-circle"></span>
            @endif
        </a>

        <!-- Profile Dropdown -->
        @php
            $user = auth()->user() ?? session('user');
            $studentName = is_array($user) ? ($user['name'] ?? 'Student') : ($user->name ?? 'Student');
            $studentEmail = is_array($user) ? ($user['email'] ?? 'student@doctorsinnelite.com') : ($user->email ?? 'student@doctorsinnelite.com');
            $studentAvatar = is_array($user) ? ($user['avatar'] ?? 'student/img/icons/avatar.png') : ($user->avatar ?? 'student/img/icons/avatar.png');
        @endphp
        <div class="dropdown">
            <button class="navbar-user-btn dropdown-toggle" type="button" id="userMenuBtn" data-bs-toggle="dropdown" aria-expanded="false">
                <img src="{{ asset($studentAvatar) }}" alt="{{ $studentName }}" class="navbar-user-avatar">
                <span class="d-none d-md-inline fw-bold text-dark" style="font-size: 13px;">{{ Str::limit($studentName, 16) }}</span>
            </button>
            <ul class="dropdown-menu dropdown-menu-end shadow-lg border py-2" aria-labelledby="userMenuBtn" style="border-radius: 14px; min-width: 215px; border-color: var(--std-border) !important;">
                <li class="px-3 py-2 border-bottom" style="border-color: var(--std-border-subtle) !important;">
                    <div class="fw-bold text-dark" style="font-size: 13.5px;">{{ $studentName }}</div>
                    <div class="text-muted text-xs" style="font-size: 11.5px;">{{ $studentEmail }}</div>
                </li>
                <li><a class="dropdown-item py-2 px-3 fw-semibold text-secondary d-flex align-items-center gap-2" style="font-size: 13px;" href="{{ route('student.dashboard') }}"><i class="fa-solid fa-chart-pie text-muted" style="width: 16px;" aria-hidden="true"></i> <span>Study Hub</span></a></li>
                <li><a class="dropdown-item py-2 px-3 fw-semibold text-secondary d-flex align-items-center gap-2" style="font-size: 13px;" href="{{ route('student.orders') }}"><i class="fa-solid fa-receipt text-muted" style="width: 16px;" aria-hidden="true"></i> <span>My Orders</span></a></li>
                <li><a class="dropdown-item py-2 px-3 fw-semibold text-secondary d-flex align-items-center gap-2" style="font-size: 13px;" href="{{ route('student.settings') }}"><i class="fa-solid fa-user-gear text-muted" style="width: 16px;" aria-hidden="true"></i> <span>Profile &amp; Settings</span></a></li>
                <li><a class="dropdown-item py-2 px-3 fw-semibold text-secondary d-flex align-items-center gap-2" style="font-size: 13px;" href="{{ route('home') }}"><i class="fa-solid fa-globe text-muted" style="width: 16px;" aria-hidden="true"></i> <span>Main Website</span></a></li>
                <li><hr class="dropdown-divider my-1"></li>
                <li>
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" class="dropdown-item py-2 px-3 fw-semibold text-danger border-0 bg-transparent w-100 text-start d-flex align-items-center gap-2" style="font-size: 13px;">
                            <i class="fa-solid fa-arrow-right-from-bracket" style="width: 16px;" aria-hidden="true"></i> <span>Logout</span>
                        </button>
                    </form>
                </li>
            </ul>
        </div>
    </div>
</header>
