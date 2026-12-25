@extends('backend.layouts.master')

@section('title', 'Account Security & 2FA')

@section('content')
<div class="page-header">
    <div>
        <h1 class="page-title">Account Security</h1>
        <p class="page-subtitle">Protect your admin account with time-based one-time password (TOTP) two-factor authentication.</p>
    </div>
</div>

@foreach (['success' => '#10B981', 'error' => '#EF4444', 'warning' => '#F59E0B'] as $key => $color)
    @if (session($key))
        <div class="alert d-flex align-items-center gap-2 py-2 px-3 mb-3 border-0 rounded-3 text-white" style="background: {{ $color }}; font-size: 12.5px;">
            <i class="fa-solid fa-circle-info"></i>
            <span>{{ session($key) }}</span>
        </div>
    @endif
@endforeach

@if (! empty($newRecoveryCodes))
    <div class="adm-card mb-4 border border-warning">
        <div class="adm-card-header">
            <h2 class="adm-card-title"><i class="fa-solid fa-key text-warning"></i> Save Your Recovery Codes</h2>
            <span class="adm-badge adm-badge-warning">Shown once</span>
        </div>
        <div class="adm-card-body">
            <p class="small text-muted mb-2">These one-time recovery codes are shown only now. Store them somewhere safe. Each code can be used once if you lose access to your authenticator app.</p>
            <div class="row g-2">
                @foreach ($newRecoveryCodes as $recoveryCode)
                    <div class="col-6 col-md-3">
                        <code class="d-block text-center py-2 px-1 rounded-2 bg-light border">{{ $recoveryCode }}</code>
                    </div>
                @endforeach
            </div>
        </div>
    </div>
@endif

<div class="row g-4">
    <div class="col-lg-7">
        <div class="adm-card h-100">
            <div class="adm-card-header">
                <h2 class="adm-card-title"><i class="fa-solid fa-lock text-primary"></i> Two-Factor Authentication</h2>
                @if ($twoFactorEnabled)
                    <span class="adm-badge adm-badge-success">Enabled</span>
                @else
                    <span class="adm-badge adm-badge-warning">Not enabled</span>
                @endif
            </div>
            <div class="adm-card-body">
                <div class="mb-3 small text-muted">
                    Signed in as <strong>{{ $actor->name }}</strong> ({{ $actor->email }}).
                    Enforcement policy: <strong>{{ ucfirst($enforcement) }}</strong>.
                    @if ($enforcement === 'required')
                        Two-factor authentication is mandatory for all admin accounts and cannot be disabled.
                    @elseif ($enforcement === 'optional')
                        You may enable 2FA now. Once enabled, every new admin login requires a valid authenticator or recovery code.
                    @else
                        Two-factor enforcement is currently disabled by configuration.
                    @endif
                </div>

                @if (! $twoFactorEnabled)
                    @if ($setupSecret)
                        <div class="border rounded-3 p-3 mb-3 bg-light">
                            <div class="small fw-semibold mb-1">Scan / add this setup key</div>
                            <div class="font-monospace fw-bold mb-2" style="letter-spacing: 1.5px; word-break: break-all;">{{ $setupSecret }}</div>
                            <div class="small text-muted mb-2">Authenticator setup URI:</div>
                            <div class="font-monospace small mb-2" style="word-break: break-all;">{{ $otpauthUrl }}</div>
                            <form action="{{ route('admin.security.2fa.confirm') }}" method="POST" class="d-flex flex-wrap gap-2 align-items-end">
                                @csrf
                                <div class="flex-grow-1" style="min-width: 180px;">
                                    <label class="form-label small fw-semibold mb-1" for="code">6-digit code</label>
                                    <input type="text" id="code" name="code" class="form-control form-control-sm" inputmode="numeric" maxlength="8" placeholder="123456" required>
                                </div>
                                <button type="submit" class="btn-adm btn-adm-primary">Confirm &amp; Enable</button>
                            </form>
                        </div>
                    @endif
                    <form action="{{ route('admin.security.2fa.setup') }}" method="POST" class="d-inline">
                        @csrf
                        <button type="submit" class="btn-adm btn-adm-primary">
                            <i class="fa-solid fa-key"></i> {{ $setupSecret ? 'Generate a New Setup Key' : 'Start 2FA Setup' }}
                        </button>
                    </form>
                @else
                    <div class="d-flex flex-wrap gap-3 mb-3 small">
                        <div><span class="text-muted d-block">Enabled since</span><strong>{{ $credential->confirmed_at?->format('d M Y, H:i') ?? '—' }}</strong></div>
                        <div><span class="text-muted d-block">Last used</span><strong>{{ $credential->last_used_at?->format('d M Y, H:i') ?? '—' }}</strong></div>
                        <div><span class="text-muted d-block">Remaining recovery codes</span><strong>{{ $remainingRecoveryCodes }}</strong></div>
                    </div>

                    @if ($enforcement !== 'required')
                        <hr>
                        <h3 class="h6 fw-bold mb-2">Disable Two-Factor Authentication</h3>
                        <p class="small text-muted mb-2">Confirm your password and a current authenticator or recovery code to disable 2FA.</p>
                        <form action="{{ route('admin.security.2fa.disable') }}" method="POST">
                            @csrf
                            <div class="row g-2">
                                <div class="col-md-6">
                                    <label class="form-label small fw-semibold mb-1" for="password">Current password</label>
                                    <input type="password" id="password" name="password" class="form-control form-control-sm" required autocomplete="current-password">
                                </div>
                                <div class="col-md-6">
                                    <label class="form-label small fw-semibold mb-1" for="disable_code">Authenticator / recovery code</label>
                                    <input type="text" id="disable_code" name="code" class="form-control form-control-sm" required maxlength="32" autocomplete="one-time-code">
                                </div>
                            </div>
                            <button type="submit" class="btn-adm btn-adm-outline text-danger mt-3">Disable 2FA</button>
                        </form>
                    @endif
                @endif
            </div>
        </div>
    </div>

    <div class="col-lg-5">
        <div class="adm-card h-100">
            <div class="adm-card-header">
                <h2 class="adm-card-title"><i class="fa-solid fa-circle-info text-primary"></i> How It Works</h2>
            </div>
            <div class="adm-card-body small text-muted">
                <p class="mb-2">After 2FA is enabled, signing in requires your password followed by a rotating 6-digit code from your authenticator app.</p>
                <p class="mb-2">Recovery codes are hashed and each can be used once. Keep them offline.</p>
                <p class="mb-0">If you lose both your authenticator and recovery codes, a server administrator must run <code>php artisan admin:2fa:reset your@email</code> to restore access.</p>
            </div>
        </div>
    </div>
</div>
@endsection
