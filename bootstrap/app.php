<?php

use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: env('TRUSTED_PROXIES') ? explode(',', env('TRUSTED_PROXIES')) : null);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Pelanggaran aturan bisnis dipulangkan ke pengguna sebagai pesan; itu alur normal, bukan kerusakan, jadi tidak dilaporkan ke log.
        $exceptions->dontReport(DomainRuleViolation::class);

        // Pelanggaran aturan bisnis → pesan yang ramah, bukan error 500.
        $exceptions->render(function (DomainRuleViolation $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json(['message' => $e->getMessage(), 'errors' => [($e->field ?? 'domain') => [$e->getMessage()]]], 422);
            }

            return back()->withInput()->withErrors([$e->field ?? 'domain' => $e->getMessage()]);
        });
    })->create();
