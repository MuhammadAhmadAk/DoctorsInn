<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Set Up Two-Factor Authentication — DoctorsInn Admin</title>
    <link rel="shortcut icon" href="{{ asset('frontend/img/logo/favicon.svg') }}" type="image/x-icon">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css" crossorigin="anonymous" referrerpolicy="no-referrer">
    <link rel="stylesheet" href="{{ asset('frontend/css/app.min.css') }}">
    <link rel="stylesheet" href="{{ asset('frontend/css/fontawesome.min.css') }}?v=3">
    <link rel="stylesheet" href="{{ asset('frontend/css/fonts.css') }}?v=3">
    <style>
        body { min-height: 100vh; margin: 0; display: flex; align-items: center; justify-content: center; padding: 16px; font-family: "Plus Jakarta Sans", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; background: #F6F6FE; }
        .tf-card { width: 100%; max-width: 460px; background: #fff; border-radius: 14px; padding: 26px 24px; box-shadow: 0 10px 30px rgba(92,50,255,.08); border: 1px solid rgba(92,50,255,.15); }
        .tf-logo { height: 32px; display: block; margin: 0 auto 10px; }
        .tf-badge { display: inline-block; font-size: 10px; font-weight: 700; letter-spacing: 1px; text-transform: uppercase; padding: 2px 8px; border-radius: 4px; background: rgba(92,50,255,.08); color: #5C32FF; }
        .tf-title { font-size: 18px; font-weight: 700; color: #050310; margin: 8px 0 4px; }
        .tf-sub { font-size: 12px; color: #64748b; margin: 0 0 16px; }
        .tf-box { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 12px; margin-bottom: 12px; }
        .tf-secret { font-family: Consolas, monospace; font-size: 15px; font-weight: 700; letter-spacing: 2px; word-break: break-all; color: #0f172a; }
        .tf-uri { font-family: Consolas, monospace; font-size: 10.5px; word-break: break-all; color: #475569; }
        .tf-label { display: block; font-size: 12px; font-weight: 600; color: #334155; margin-bottom: 5px; }
        .tf-input { width: 100%; height: 40px; border: 1px solid #e2e8f0; border-radius: 8px; padding: 8px 12px; font-size: 14px; letter-spacing: 1px; }
        .tf-input:focus { outline: none; border-color: #5C32FF; box-shadow: 0 0 0 3px rgba(92,50,255,.12); }
        .tf-btn { width: 100%; height: 40px; border: 0; border-radius: 8px; background: #5C32FF; color: #fff; font-weight: 600; font-size: 13px; cursor: pointer; }
        .tf-btn:hover { background: #4b26df; }
        .tf-alert { padding: 8px 10px; border-radius: 8px; font-size: 12px; margin-bottom: 12px; }
        .tf-alert-danger { background: #fef2f2; color: #991b1b; border: 1px solid #fecaca; }
        .tf-alert-success { background: #f0fdf4; color: #166534; border: 1px solid #bbf7d0; }
        .tf-link { display: block; text-align: center; margin-top: 12px; font-size: 12px; color: #64748b; text-decoration: none; }
    </style>
</head>
<body>
    <div class="tf-card">
        <div class="text-center">
            <a href="{{ route('home') }}"><img src="{{ asset('frontend/img/logo/logo.svg') }}" alt="DoctorsInn" class="tf-logo"></a>
            <span class="tf-badge">Admin Security</span>
            <h1 class="tf-title">Set Up Two-Factor Authentication</h1>
            <p class="tf-sub">Multi-factor verification is required for <strong>{{ $email }}</strong>. Add this setup key to Google Authenticator, Microsoft Authenticator, Authy, or any TOTP-compatible app, then enter the 6-digit code.</p>
        </div>

        @if (session('error'))
            <div class="tf-alert tf-alert-danger"><i class="fa-solid fa-circle-exclamation me-1"></i>{{ session('error') }}</div>
        @endif

        <div class="tf-box">
            <div class="tf-label mb-1">Manual setup key</div>
            <div class="tf-secret">{{ $secret }}</div>
        </div>

        <div class="tf-box">
            <div class="tf-label mb-1">Authenticator setup URI</div>
            <div class="tf-uri">{{ $otpauthUrl }}</div>
            <div class="form-text mt-1" style="font-size: 11px;">Copy this URI into a TOTP-compatible authenticator if manual entry is not convenient.</div>
        </div>

        <form action="{{ route('admin.2fa.setup.complete') }}" method="POST">
            @csrf
            <label class="tf-label" for="code">6-digit code from your authenticator</label>
            <input type="text" id="code" name="code" value="{{ old('code') }}" class="tf-input" placeholder="123456" autocomplete="one-time-code" inputmode="numeric" maxlength="8" required autofocus>
            @error('code')
                <div class="text-danger mt-1" style="font-size: 12px;">{{ $message }}</div>
            @enderror
            <button type="submit" class="tf-btn mt-3"><i class="fa-solid fa-lock me-2"></i>Confirm &amp; Enable 2FA</button>
        </form>

        <a href="{{ route('admin.login') }}" class="tf-link"><i class="fa-solid fa-arrow-left me-1"></i>Back to sign in</a>
    </div>
</body>
</html>
