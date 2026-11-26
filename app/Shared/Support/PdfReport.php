<?php

declare(strict_types=1);

namespace App\Shared\Support;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Response;

/** Render view Blade ke PDF (dompdf). Pakai view mandiri tanpa layout aplikasi dan tanpa sumber daya eksternal. */
final class PdfReport
{
    /** @param  array<string, mixed>  $data */
    public static function download(string $view, array $data, string $filename, string $paper = 'a4', string $orientation = 'portrait'): Response
    {
        $response = Pdf::setOption(['isRemoteEnabled' => false, 'defaultFont' => 'DejaVu Sans'])
            ->loadView($view, $data)
            ->setPaper($paper, $orientation)
            ->download(pathinfo($filename, PATHINFO_FILENAME).'.pdf');
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
