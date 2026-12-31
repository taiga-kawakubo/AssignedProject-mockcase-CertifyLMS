<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Certificate;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * 認可された利用者へ、privateストレージに保存した修了証PDFを返すController。
 * 対象ファイルが存在しない場合は404を返す。
 */
class CertificateDownloadController extends Controller
{
    public function __invoke(Certificate $certificate): StreamedResponse
    {
        $this->authorize('download', $certificate);

        $path = $certificate->pdf_path;
        $disk = Storage::disk('private');

        if (! $disk->exists($path)) {
            abort(404);
        }

        return $disk->download($path);
    }
}
