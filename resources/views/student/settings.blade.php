@extends('student.layouts.master')
@section('title', 'Student Profile & Settings — DoctorsInn Elite')

@section('content')

    {{-- Page Header --}}
    <div class="d-flex align-items-center justify-content-between mb-4 flex-wrap gap-3">
        <div>
            <h1 class="h5 fw-bold text-dark mb-1" style="letter-spacing: -0.015em;">Profile &amp; Settings</h1>
            <p class="text-muted text-xs mb-0">Contact details, target medical entrance exam, and account security.</p>
        </div>
        <div class="d-flex align-items-center gap-2">
            <span class="badge-status badge-status-success">
                <img src="{{ asset('student/img/icons/check-circle.png') }}" class="pill-ic" alt="" width="14" height="14"> Enrolled Medical Aspirant
            </span>
        </div>
    </div>

    {{-- Profile Overview Card --}}
    <div class="std-card p-4 mb-4">
        <div class="row align-items-center gy-3">
            <div class="col-md-8 d-flex align-items-center gap-3">
                <img src="{{ asset($studentData['avatar']) }}" alt="{{ $studentData['name'] }}" style="width: 54px; height: 54px; border-radius: 50%; border: 1px solid var(--std-border); object-fit: cover;">
                <div>
                    <div class="d-flex align-items-center gap-2 mb-1 flex-wrap">
                        <h2 class="h6 fw-bold text-dark mb-0">{{ $studentData['name'] }}</h2>
                        <span class="badge-status badge-status-primary">{{ $studentData['target_exam'] }} 2026</span>
                    </div>
                    <div class="text-muted text-xs mb-1">
                        <img src="{{ asset('student/img/icons/mail.png') }}" class="meta-ic me-1" alt="" width="14" height="14"> {{ $studentData['email'] }}
                    </div>
                    <div class="text-muted text-xs">
                        <img src="{{ asset('student/img/icons/calendar.png') }}" class="meta-ic me-1" alt="" width="14" height="14"> Enrolled since {{ $studentData['joined_date'] }}
                    </div>
                </div>
            </div>
            <div class="col-md-4 text-md-end">
                <a href="https://wa.me/923001234567?text=Hello%20DoctorsInn%2C%20I%20am%20contacting%20regarding%20my%20student%20profile." target="_blank" class="btn btn-sm btn-outline-success fw-semibold px-3 py-2 text-xs d-inline-flex align-items-center gap-1" style="border-radius: 6px;">
                    <img src="{{ asset('student/img/icons/whatsapp.png') }}" class="btn-ic" alt="" width="15" height="15"> Coordinator Desk
                </a>
            </div>
        </div>
    </div>

    @php
        $hasCustomAvatar = is_string($studentData['avatar'] ?? null) && str_starts_with($studentData['avatar'], 'uploads/avatars/');
    @endphp
    {{-- Profile Photo Card --}}
    <div class="std-card p-4 mb-4">
        <div class="d-flex align-items-start justify-content-between gap-3 flex-wrap mb-3">
            <div>
                <h2 class="h6 fw-bold text-dark mb-1">Profile Photo</h2>
                <p class="text-muted text-xs mb-0">Upload a clear photo (JPEG, PNG or WebP, maximum 2 MB). It appears across your student portal.</p>
            </div>
            @if ($hasCustomAvatar)
                <span class="badge-status badge-status-primary">Custom Photo</span>
            @else
                <span class="badge-status badge-status-primary">Default Photo</span>
            @endif
        </div>

        @if ($errors->has('avatar'))
            <div class="alert alert-danger py-2 px-3 mb-3" role="alert" style="font-size: 12px; border-radius: 8px;">
                {{ $errors->first('avatar') }}
            </div>
        @endif

        <div class="d-flex align-items-center gap-4 flex-wrap">
            <img id="avatarCurrentPreview" src="{{ asset($studentData['avatar']) }}" alt="{{ $studentData['name'] }} profile photo" style="width: 84px; height: 84px; border-radius: 50%; border: 2px solid var(--std-border); object-fit: cover; background: #F8FAFC;">
            <div class="flex-grow-1" style="min-width: 240px;">
                <form action="{{ route('student.avatar.update') }}" method="POST" enctype="multipart/form-data" class="d-flex flex-column gap-2">
                    @csrf
                    <label for="studentAvatarInput" class="form-label text-xs fw-semibold text-dark mb-0">Choose New Photo</label>
                    <input id="studentAvatarInput" type="file" name="avatar" accept="image/jpeg,image/png,image/webp" class="form-control form-control-sm" required style="font-size: 12.5px; border-radius: 8px;">
                    <div class="d-flex align-items-center gap-2 flex-wrap">
                        <button type="submit" class="btn btn-sm btn-primary px-3 py-2 fw-semibold text-xs" style="border-radius: 8px;">
                            {{ $hasCustomAvatar ? 'Replace Photo' : 'Upload Photo' }}
                        </button>
                        <span class="text-muted" style="font-size: 11px;">Your previous photo is removed safely after the new one is saved.</span>
                    </div>
                </form>

                @if ($hasCustomAvatar)
                    <form action="{{ route('student.avatar.destroy') }}" method="POST" class="mt-2" onsubmit="return confirm('Remove your profile photo and return to the default avatar?')">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="btn btn-sm btn-outline-danger px-3 py-2 fw-semibold text-xs" style="border-radius: 8px;">
                            Remove Photo
                        </button>
                    </form>
                @endif
            </div>
        </div>
    </div>

    <script>
        (function () {
            const input = document.getElementById('studentAvatarInput');
            const preview = document.getElementById('avatarCurrentPreview');
            if (!input || !preview) return;
            input.addEventListener('change', function () {
                const file = this.files && this.files[0];
                if (!file || !file.type.startsWith('image/')) return;
                const reader = new FileReader();
                reader.onload = function (e) {
                    preview.src = e.target.result;
                };
                reader.readAsDataURL(file);
            });
        })();
    </script>

    <div class="row gy-4">

        {{-- Left Column: Personal Information Form --}}
        <div class="col-lg-7">
            <div class="std-card h-100">
                <div class="std-card-header">
                    <div>
                        <h3 class="h6 fw-bold text-dark mb-0">Personal Information</h3>
                        <span class="text-muted text-xs">Update your display name, phone, and target exam</span>
                    </div>
                    <img src="{{ asset('student/img/icons/id-card.png') }}" class="btn-ic" alt="" width="17" height="17" style="width: 17px; height: 17px;">
                </div>

                <form action="{{ route('student.settings.update') }}" method="POST">
                    @csrf

                    <div class="mb-3">
                        <label for="studentNameInput" class="form-label text-xs fw-semibold text-dark mb-1">Full Name</label>
                        <input type="text" name="name" id="studentNameInput" class="form-control" value="{{ old('name', $studentData['name']) }}" required style="font-size: 13px; border-radius: 6px;">
                    </div>

                    <div class="mb-3">
                        <label for="studentEmailInput" class="form-label text-xs fw-semibold text-dark mb-1">Email Address</label>
                        <input type="email" id="studentEmailInput" class="form-control bg-light text-muted" value="{{ $studentData['email'] }}" readonly style="font-size: 13px; border-radius: 6px;">
                        <span class="text-muted text-xs mt-1 d-block" style="font-size: 11px;">
                            Email is linked to your Google enrollment and cannot be modified directly.
                        </span>
                    </div>

                    <div class="mb-3">
                        <label for="studentPhoneInput" class="form-label text-xs fw-semibold text-dark mb-1">WhatsApp / Phone</label>
                        <input type="text" name="phone" id="studentPhoneInput" class="form-control" value="{{ old('phone', $studentData['phone']) }}" placeholder="+92 300 1234567" style="font-size: 13px; border-radius: 6px;">
                        <span class="text-muted text-xs mt-1 d-block" style="font-size: 11px;">Used for mock test alerts and PDF updates.</span>
                    </div>

                    <div class="mb-4">
                        <label for="targetExamSelect" class="form-label text-xs fw-semibold text-dark mb-1">Target Medical Entrance Exam</label>
                        <select name="target_exam" id="targetExamSelect" class="form-select" style="font-size: 13px; border-radius: 6px;">
                            <option value="MDCAT" {{ strtoupper($studentData['target_exam']) === 'MDCAT' ? 'selected' : '' }}>MDCAT (PMDC National Medical &amp; Dental)</option>
                            <option value="NUMS" {{ strtoupper($studentData['target_exam']) === 'NUMS' ? 'selected' : '' }}>NUMS (National University of Medical Sciences)</option>
                            <option value="AMC" {{ strtoupper($studentData['target_exam']) === 'AMC' ? 'selected' : '' }}>Army Medical College (AMC / Armed Forces)</option>
                            <option value="AKU" {{ strtoupper($studentData['target_exam']) === 'AKU' ? 'selected' : '' }}>Aga Khan University Entrance (AKU)</option>
                        </select>
                    </div>

                    <div class="text-end pt-1">
                        <button type="submit" class="btn btn-sm btn-primary px-3 py-2 fw-semibold" style="border-radius: 6px;">
                            Save Profile
                        </button>
                    </div>
                </form>
            </div>
        </div>

        {{-- Right Column: Security & Academic Desk --}}
        <div class="col-lg-5">
            <div class="d-flex flex-column gap-4">

                {{-- Change Password Form --}}
                <div class="std-card">
                    <div class="std-card-header">
                        <div>
                            <h3 class="h6 fw-bold text-dark mb-0">Security</h3>
                            <span class="text-muted text-xs">Set a password for direct login</span>
                        </div>
                        <img src="{{ asset('student/img/icons/key.png') }}" class="btn-ic" alt="" width="17" height="17" style="width: 17px; height: 17px;">
                    </div>

                    <form action="{{ route('student.settings.update') }}" method="POST">
                        @csrf
                        <input type="hidden" name="name" value="{{ $studentData['name'] }}">
                        <input type="hidden" name="phone" value="{{ $studentData['phone'] }}">
                        <input type="hidden" name="target_exam" value="{{ $studentData['target_exam'] }}">

                        <div class="mb-3">
                            <label for="newPasswordInput" class="form-label text-xs fw-semibold text-dark mb-1">New Password</label>
                            <input type="password" name="password" id="newPasswordInput" class="form-control" placeholder="Min. 6 characters" required style="font-size: 13px; border-radius: 6px;">
                        </div>

                        <div class="mb-3">
                            <label for="confirmPasswordInput" class="form-label text-xs fw-semibold text-dark mb-1">Confirm Password</label>
                            <input type="password" name="password_confirmation" id="confirmPasswordInput" class="form-control" placeholder="Re-type password" required style="font-size: 13px; border-radius: 6px;">
                        </div>

                        <button type="submit" class="btn btn-sm btn-light border w-100 py-2 fw-semibold text-dark" style="border-radius: 6px;">
                            Update Password
                        </button>
                    </form>
                </div>

                {{-- Academic Help Desk Box (Clean) --}}
                <div class="std-card p-4">
                    <div class="d-flex align-items-center gap-3 mb-2">
                        <div style="width: 38px; height: 38px; border-radius: 8px; background: #F1F5F9; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
                            <img src="{{ asset('student/img/icons/headset.png') }}" class="tile-ic" alt="" width="26" height="26">
                        </div>
                        <div>
                            <h4 class="fw-bold text-dark mb-0" style="font-size: 14px;">Academic Coordinator Desk</h4>
                            <span class="text-muted" style="font-size: 11.5px;">Direct student support</span>
                        </div>
                    </div>
                    <p class="text-muted text-xs mb-3">
                        Need assistance with test timings, batch schedules, or lecture playback? Contact your coordinator.
                    </p>
                    <a href="https://wa.me/923001234567?text=Hello%20DoctorsInn%20Academic%20Desk%2C%20I%20need%20student%20assistance." target="_blank" class="btn btn-sm btn-outline-success w-100 py-2 fw-semibold d-flex align-items-center justify-content-center gap-2" style="border-radius: 6px;">
                        <img src="{{ asset('student/img/icons/whatsapp.png') }}" class="btn-ic" alt="" width="15" height="15">
                        <span>WhatsApp (+92 300 1234567)</span>
                    </a>
                </div>

            </div>
        </div>

    </div>

    {{-- Danger Zone: Student-Controlled Account Closure --}}
    <div class="std-card p-4 mt-4" style="border: 1px solid #FECACA;">
        <div class="d-flex align-items-center justify-content-between gap-3 flex-wrap">
            <div class="pe-lg-4">
                <h3 class="h6 fw-bold text-danger mb-1">Danger Zone</h3>
                <p class="text-muted text-xs mb-0">
                    Deleting your student account closes your login, revokes course access, removes your learning history, and anonymizes your profile. Completed payment and sales records are retained for academy accounting.
                </p>
            </div>
            <a href="{{ route('student.account.confirm') }}" class="btn btn-sm btn-outline-danger fw-semibold px-3 py-2 text-xs flex-shrink-0" style="border-radius: 6px;">
                Review Account Deletion
            </a>
        </div>
    </div>

@endsection
