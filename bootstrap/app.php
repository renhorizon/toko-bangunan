<?php

use App\Http\Middleware\AddSecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $trustedProxies = env('TRUSTED_PROXIES');

        if (blank($trustedProxies) && env('APP_ENV') === 'production') {
            $trustedProxies = '*';
        }

        if (filled($trustedProxies)) {
            $middleware->trustProxies(
                at: $trustedProxies === '*' ? '*' : array_map('trim', explode(',', $trustedProxies)),
                headers: Request::HEADER_X_FORWARDED_PROTO | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT,
            );
        }
        $middleware->web(append: AddSecurityHeaders::class);
        $middleware->validateCsrfTokens(except: ['midtrans/notifikasi']);
        $middleware->redirectUsersTo(
            fn (Request $request): string => $request->user()?->isOwner() ? route('owner.dashboard') : route('catalog.index'),
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->render(function (HttpException $exception, Request $request) {
            if ($exception->getStatusCode() !== 419) {
                return null;
            }

            $message = 'Sesi berakhir. Coba lagi.';

            return $request->expectsJson()
                ? response()->json(['ok' => false, 'message' => $message], 419)
                : redirect()->to($request->session()->previousUrl() ?? route('home'))->withInput($request->except(['_token', 'password', 'password_confirmation', 'proof']))->with('error', $message);
        });
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
