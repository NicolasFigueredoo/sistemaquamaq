<?php

use App\Http\Controllers\InstallController;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            RateLimiter::for('ingest', fn (Request $request) => Limit::perMinute(600)->by($request->bearerToken() ?: $request->ip()));

            // Instalador web (sin sesión ni base: corre antes de que existan las tablas).
            Route::get('/instalar', InstallController::class)->name('install');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // El HTTPS lo termina el balanceador de AWS (red privada 172.31.0.0/16) y a nginx llega
        // por HTTP: sin esto Laravel genera URLs http:// y el navegador bloquea la redirección del login.
        $middleware->trustProxies(at: ['172.31.0.0/16']);
        $middleware->web(append: [
            HandleInertiaRequests::class,
        ]);
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn () => route('network'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
