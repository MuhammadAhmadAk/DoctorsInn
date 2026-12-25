<?php

namespace App\Http\Controllers;

use App\Services\CertificateService;
use Illuminate\Http\Request;

class CertificateVerificationController extends Controller
{
    public function verify(Request $request, ?string $reference = null)
    {
        $input = $reference;
        if ($input === null) {
            $input = $request->query('reference');
        }
        if ($input === null) {
            $input = $request->query('certificate_number');
        }

        $reference = is_string($input) ? trim($input) : '';
        if (strlen($reference) > 100) {
            $reference = substr($reference, 0, 100);
        }

        $searched = false;
        $certificate = null;

        if ($reference !== '') {
            $searched = true;
            $certificate = app(CertificateService::class)->findByReference($reference);
        }

        $noindex = true;

        return view('frontend.pages.verify-certificate', compact(
            'reference',
            'searched',
            'certificate',
            'noindex'
        ));
    }
}
