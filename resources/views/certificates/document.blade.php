<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Certificate {{ $certificate->certificate_number }} | DoctorsInnElite</title>
    <style>
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 0;
            background: #f2f2f7;
            color: #15151c;
            font-family: 'Segoe UI', Arial, Helvetica, sans-serif;
            -webkit-font-smoothing: antialiased;
        }
        .cert-shell { max-width: 900px; margin: 32px auto; padding: 0 16px 32px; }
        .cert-frame {
            background: #ffffff;
            border: 1px solid #e7e7ef;
            border-radius: 8px;
            overflow: hidden;
            box-shadow: 0 14px 38px rgba(21, 21, 28, 0.08);
        }
        .cert-accent { height: 6px; background: linear-gradient(90deg, #5c32ff, #8b5cf6 55%, #c4b5fd); }
        .cert-inner { padding: 42px 54px 38px; border: 2px solid #f0ecff; margin: 22px; border-radius: 8px; }
        .cert-header { display: flex; align-items: center; justify-content: space-between; gap: 18px; }
        .brand img { display: block; width: 140px; height: auto; }
        .brand-sub { margin-top: 6px; font-size: 11.5px; color: #8b909a; letter-spacing: 0.04em; text-transform: uppercase; }
        .cert-badge {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 7px 12px; border-radius: 999px;
            background: #ecfdf3; color: #067647;
            font-size: 11.5px; font-weight: 700; letter-spacing: 0.05em;
            text-transform: uppercase; white-space: nowrap;
        }
        .cert-eyebrow {
            margin: 34px 0 8px; text-align: center;
            font-size: 12px; font-weight: 700; letter-spacing: 0.18em;
            text-transform: uppercase; color: #5c32ff;
        }
        h1 {
            margin: 0; text-align: center;
            font-size: 36px; line-height: 1.2; letter-spacing: -0.02em;
            color: #15151c;
        }
        .cert-sub { margin: 12px auto 0; max-width: 540px; text-align: center; font-size: 14px; line-height: 1.65; color: #6b6f7a; }
        .cert-student {
            margin: 28px 0 0; text-align: center;
            font-size: 30px; line-height: 1.25; font-weight: 800;
            color: #25252f; letter-spacing: -0.01em;
        }
        .cert-completed {
            margin: 8px auto 0; max-width: 600px; text-align: center;
            font-size: 15px; line-height: 1.7; color: #4b4f5a;
        }
        .cert-completed strong { color: #15151c; }
        .cert-rule { width: 84px; height: 3px; margin: 26px auto; background: #5c32ff; border-radius: 999px; }
        .meta-grid {
            display: grid; grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 14px 22px; margin-top: 26px; padding: 18px 20px;
            background: #fafaff; border: 1px solid #ededf5; border-radius: 8px;
        }
        .meta-label {
            margin: 0 0 4px; font-size: 10.5px; font-weight: 700;
            letter-spacing: 0.06em; text-transform: uppercase; color: #8b909a;
        }
        .meta-value { margin: 0; font-size: 13px; line-height: 1.5; font-weight: 600; color: #25252f; word-break: break-word; }
        .cert-verify {
            margin-top: 22px; padding: 14px 18px;
            border: 1px dashed #d9d3ff; border-radius: 8px;
            background: #fbfaff; font-size: 12.5px; line-height: 1.6; color: #5d616b;
            text-align: center;
        }
        .cert-verify strong { color: #15151c; font-family: Consolas, 'Courier New', monospace; }
        .cert-verify a { color: #5c32ff; text-decoration: none; }
        .actions {
            display: flex; flex-wrap: wrap; align-items: center; justify-content: center;
            gap: 10px; padding: 20px 54px;
            background: #fbfbff; border-top: 1px solid #ededf2;
        }
        .btn {
            display: inline-flex; align-items: center; justify-content: center;
            padding: 10px 16px; border-radius: 8px;
            border: 1px solid #d9d9e4; background: #ffffff; color: #25252f;
            font-size: 13px; font-weight: 600; text-decoration: none; cursor: pointer;
        }
        .btn-primary { border-color: #5c32ff; background: #5c32ff; color: #ffffff; }
        .cert-footer { padding: 18px 32px 24px; font-size: 12px; line-height: 1.65; color: #9095a0; text-align: center; }
        .cert-footer strong { color: #5d616b; }
        @media (max-width: 640px) {
            .cert-inner { padding: 26px 20px 24px; margin: 12px; }
            .cert-header { flex-direction: column; align-items: flex-start; }
            h1 { font-size: 27px; }
            .cert-student { font-size: 23px; }
            .meta-grid { grid-template-columns: 1fr; }
            .actions { padding: 16px 20px; }
        }
        @media print {
            body { background: #ffffff; }
            .cert-shell { max-width: none; margin: 0; padding: 0; }
            .cert-frame { border: 0; border-radius: 0; box-shadow: none; }
            .actions { display: none; }
        }
    </style>
</head>
@php
    $logoPath = public_path('frontend/img/logo/logo-email.png');
    $logoData = is_file($logoPath) ? 'data:image/png;base64,' . base64_encode(file_get_contents($logoPath)) : null;
    $completedAt = $certificate->completed_at ? $certificate->completed_at->format('d M Y') : null;
    $issuedAt = $certificate->issued_at ? $certificate->issued_at->format('d M Y') : '—';
    $verifyUrl = route('certificates.verify', ['reference' => $certificate->certificate_number]);
@endphp
<body>
    <div class="cert-shell">
        <div class="cert-frame">
            <div class="cert-accent"></div>

            <div class="cert-inner">
                <div class="cert-header">
                    <div class="brand">
                        <div>
                            @if ($logoData)
                                <img src="{{ $logoData }}" alt="DoctorsInnElite">
                            @else
                                <strong style="font-size: 20px; color: #15151c;">DoctorsInnElite</strong>
                            @endif
                            <div class="brand-sub">Medical Entrance Preparation</div>
                        </div>
                    </div>
                    <span class="cert-badge">Certificate of Completion</span>
                </div>

                <p class="cert-eyebrow">Certificate of Completion</p>
                <h1>This certificate is proudly presented to</h1>

                <p class="cert-student">{{ $certificate->student_name }}</p>
                <div class="cert-rule"></div>

                <p class="cert-completed">
                    for successfully completing all required video lectures of the course
                    <strong>{{ $certificate->course_title }}</strong>@if ($completedAt) on {{ $completedAt }}@endif.
                </p>

                <div class="meta-grid">
                    <div>
                        <p class="meta-label">Certificate Reference</p>
                        <p class="meta-value" style="font-family: Consolas, 'Courier New', monospace; font-size: 12px;">{{ $certificate->certificate_number }}</p>
                    </div>
                    <div>
                        <p class="meta-label">Date of Issue</p>
                        <p class="meta-value">{{ $issuedAt }}</p>
                    </div>
                    <div>
                        <p class="meta-label">Lectures Completed</p>
                        <p class="meta-value">{{ (int) $certificate->lectures_completed }} / {{ (int) $certificate->lectures_total }}</p>
                    </div>
                </div>

                <div class="cert-verify">
                    Verify this certificate at
                    <a href="{{ $verifyUrl }}">{{ $verifyUrl }}</a><br>
                    Reference: <strong>{{ $certificate->certificate_number }}</strong>
                </div>
            </div>

            @if (! $download)
                <div class="actions">
                    <button type="button" class="btn btn-primary" onclick="window.print()">Print / Save as PDF</button>
                    <a href="{{ route('student.certificates.download', $certificate) }}" class="btn">Download Certificate</a>
                    @if (! empty($backUrl))
                        <a href="{{ $backUrl }}" class="btn">Back</a>
                    @endif
                </div>
            @endif

            <div class="cert-footer">
                This is a computer-generated certificate issued by DoctorsInnElite. Its authenticity can be checked using the verification reference above.<br>
                <strong>DoctorsInnElite</strong> — Your companion to Success
            </div>
        </div>
    </div>
</body>
</html>
