<?php

declare(strict_types=1);

namespace App\Modules\DevTools\Http;

use App\Modules\DevTools\Application\DevResetGuard;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Menyuntikkan tombol reset ke halaman HTML (tanpa mengubah layout milik modul lain). SEMENTARA. */
final class InjectResetButton
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (
            ! DevResetGuard::allowed((string) app()->environment(), (bool) config('app.debug'), $request->getHost())
            || $request->expectsJson()
            || $request->isXmlHttpRequest()
            || ! str_contains((string) $response->headers->get('Content-Type'), 'text/html')
            || $response->isRedirection()
            || ! is_string($response->getContent())
        ) {
            return $response;
        }

        $response->setContent(self::inject($response->getContent(), csrf_token(), route('devtools.reset', absolute: false)));

        return $response;
    }

    /** Menyisipkan tombol sekali, tepat sebelum </body> terakhir; HTML tanpa </body> dibiarkan. */
    public static function inject(string $html, string $csrfToken, string $action): string
    {
        $pos = strripos($html, '</body>');
        if ($pos === false || str_contains($html, 'data-devtools-reset')) {
            return $html;
        }

        $form = '<form method="POST" action="'.e($action).'" data-devtools-reset data-no-loading'
            .' onsubmit="return confirm(\'Reset database dev? Semua user dan data akan dihapus (data acuan tetap).\')"'
            .' style="position:fixed;right:12px;bottom:12px;z-index:2147483647;margin:0">'
            .'<input type="hidden" name="_token" value="'.e($csrfToken).'">'
            .'<button type="submit" style="font:600 12px/1.2 system-ui,sans-serif;color:#fff;background:#b91c1c;border:2px solid #fff;'
            .'border-radius:8px;padding:8px 12px;cursor:pointer;box-shadow:0 2px 8px rgba(0,0,0,.35)">DEV · Reset DB</button></form>';

        return substr($html, 0, $pos).$form.substr($html, $pos);
    }
}
