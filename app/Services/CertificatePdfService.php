<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Certificate;
use Illuminate\Support\Facades\Storage;
use Mpdf\Mpdf;
use RuntimeException;

/**
 * 修了証のPDFを作成する Service
 *
 * 呼出側 ReceiveCertificateAction がトランザクション内で本 Service を呼ぶ前提。
 */
final class CertificatePdfService
{
    public function generateAndStore(Certificate $certificate): void
    {
        $html = view('certificates.pdf', ['certificate' => $certificate])
            ->render();

        $mpdf = new Mpdf([
            'mode' => 'ja',
            'default_font' => 'sun-exta',
        ]);
        $mpdf->WriteHTML($html);
        $pdfBytes = $mpdf->OutputBinaryData();

        $disk = Storage::disk('private');
        $saved = $disk->put($certificate->pdf_path, $pdfBytes);

        if ($saved === false) {
            throw new RuntimeException('修了証PDFの保存に失敗しました。');
        }
    }
}
