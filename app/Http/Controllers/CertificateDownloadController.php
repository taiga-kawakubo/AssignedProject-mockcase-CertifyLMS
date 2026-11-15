<?php

namespace App\Http\Controllers;

use App\Models\Certificate;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\Support\Facades\Storage;


class CertificateDownloadController extends Controller
{
    public function __invoke(Certificate $certificate): StreamedResponse
    {
        $this->authorize('download', $certificate);

        $path = $certificate->pdf_path;
        $disk = Storage::disk('private');

        if(! $disk->exists($path)) {
            abort(404);
        }

        return $disk->download($path);
    }
}
