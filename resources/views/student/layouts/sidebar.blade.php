<aside class="student-sidebar" id="studentSidebar">
    <!-- Brand Header (Full Color Student Identity) -->
    <div class="sidebar-brand">
        <a href="{{ route('student.dashboard') }}" class="d-flex align-items-center justify-content-between w-100 text-decoration-none">
            <img src="{{ asset('frontend/img/logo/logo.svg') }}" alt="DoctorsInn" style="height: 26px; width: auto; max-width: 130px; object-fit: contain; display: block;">
            <span class="brand-badge">Study Hub</span>
        </a>
    </div>

    @php
        $user = auth()->user() ?? session('user');
        $studentName = is_array($user) ? ($user['name'] ?? 'MDCAT Aspirant') : ($user->name ?? 'MDCAT Aspirant');
        $studentAvatar = is_array($user) ? ($user['avatar'] ?? 'student/img/icons/avatar.png') : ($user->avatar ?? 'student/img/icons/avatar.png');
        $targetExam = strtoupper(is_array($user) ? ($user['target_exam'] ?? 'MDCAT') : ($user->target_exam ?? 'MDCAT'));
        $coursesCount = count($courses ?? \App\Services\SiteContentService::getAllCourses());
        $testsCount = count(\App\Services\SiteContentService::getAllTests());
        $libraryCount = count(\App\Services\SiteContentService::getAllResources());
    @endphp

    <!-- Student Study Card -->
    <div class="sidebar-profile-card">
        <img src="{{ asset($studentAvatar) }}" alt="{{ $studentName }}">
        <div class="overflow-hidden">
            <div class="sidebar-profile-name" title="{{ $studentName }}">{{ $studentName }}</div>
            <div class="sidebar-profile-exam"><i class="fa-solid fa-bullseye me-1" aria-hidden="true"></i> {{ $targetExam }} 2026 Aspirant</div>
        </div>
    </div>

    <!-- Learning Navigation Menu -->
    <ul class="sidebar-menu">
        <li class="menu-label">My Learning</li>

        <li>
            <a href="{{ route('student.dashboard') }}" class="sidebar-link {{ request()->routeIs('student.dashboard') ? 'active' : '' }}">
                <i class="fa-solid fa-chart-pie ic-primary" aria-hidden="true"></i>
                <span>Study Hub</span>
            </a>
        </li>

        <li>
            <a href="{{ route('student.courses') }}" class="sidebar-link {{ request()->routeIs('student.courses*') || request()->routeIs('student.classroom*') ? 'active' : '' }}">
                <i class="fa-solid fa-graduation-cap ic-blue" aria-hidden="true"></i>
                <span>Enroll Courses</span>
                <span class="badge-counter">{{ $coursesCount }}</span>
            </a>
        </li>

        <li>
            <a href="{{ route('student.tests') }}" class="sidebar-link {{ request()->routeIs('student.tests*') ? 'active' : '' }}">
                <i class="fa-solid fa-clipboard-check ic-purple" aria-hidden="true"></i>
                <span>Practice &amp; Mocks</span>
                <span class="badge-counter">{{ $testsCount }}</span>
            </a>
        </li>

        <li>
            <a href="{{ route('student.elibrary') }}" class="sidebar-link {{ request()->routeIs('student.elibrary*') ? 'active' : '' }}">
                <i class="fa-solid fa-book-open ic-teal" aria-hidden="true"></i>
                <span>Notes &amp; E-Library</span>
                <span class="badge-counter">{{ $libraryCount }}</span>
            </a>
        </li>

        <li>
            <a href="{{ route('student.analytics') }}" class="sidebar-link {{ request()->routeIs('student.analytics*') ? 'active' : '' }}">
                <i class="fa-solid fa-chart-line ic-emerald" aria-hidden="true"></i>
                <span>My Progress</span>
            </a>
        </li>

        <li>
            <a href="{{ route('student.certificates.index') }}" class="sidebar-link {{ request()->routeIs('student.certificates*') ? 'active' : '' }}">
                <i class="fa-solid fa-award ic-amber" aria-hidden="true"></i>
                <span>Certificates</span>
            </a>
        </li>

        <li>
            <a href="{{ route('student.announcements') }}" class="sidebar-link {{ request()->routeIs('student.announcements*') ? 'active' : '' }}">
                <i class="fa-solid fa-bullhorn ic-orange" aria-hidden="true"></i>
                <span>Announcements</span>
            </a>
        </li>

        <li class="menu-label">Account &amp; Help</li>

        <li>
            <a href="{{ route('student.orders') }}" class="sidebar-link {{ request()->routeIs('student.orders*') || request()->routeIs('student.receipt*') ? 'active' : '' }}">
                <i class="fa-solid fa-receipt ic-indigo" aria-hidden="true"></i>
                <span>Order History</span>
            </a>
        </li>

        <li>
            <a href="{{ route('student.settings') }}" class="sidebar-link {{ request()->routeIs('student.settings*') || request()->routeIs('student.account.*') ? 'active' : '' }}">
                <i class="fa-solid fa-user-gear ic-sky" aria-hidden="true"></i>
                <span>Profile &amp; Settings</span>
            </a>
        </li>

        <li>
            <a href="https://wa.me/923001234567?text=Hello%20DoctorsInn%2C%20I%20am%20a%20student%20and%20need%20academic%20assistance." target="_blank" class="sidebar-link">
                <i class="fa-brands fa-whatsapp ic-whatsapp" aria-hidden="true"></i>
                <span>Ask a Mentor</span>
            </a>
        </li>

        <li>
            <a href="{{ route('home') }}" class="sidebar-link">
                <i class="fa-solid fa-globe ic-blue" aria-hidden="true"></i>
                <span>Back to Website</span>
            </a>
        </li>

        <li class="mt-auto pt-3" style="border-top: 1px solid var(--std-border-subtle);">
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="sidebar-link text-danger border-0 bg-transparent w-100 text-start">
                    <i class="fa-solid fa-arrow-right-from-bracket" aria-hidden="true"></i>
                    <span>Logout</span>
                </button>
            </form>
        </li>
    </ul>
</aside>
