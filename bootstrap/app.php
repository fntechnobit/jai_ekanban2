<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Support\Env;

// Server ini menjalankan beberapa aplikasi Laravel di satu proses Apache (mod_php). putenv()
// berlaku untuk seluruh proses: selama aplikasi lain melayani permintaan, isi .env-nya (termasuk
// DB_DATABASE) terbaca di sini lewat getenv(), dan halaman mendadak memakai database yang salah.
// Tanpa putenv, .env hanya disimpan di $_ENV/$_SERVER milik permintaan ini.
Env::disablePutenv();

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'check.menu' => \App\Http\Middleware\CheckMenuAccess::class,
            'admin'      => \App\Http\Middleware\EnsureAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
