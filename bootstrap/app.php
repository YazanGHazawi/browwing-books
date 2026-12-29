<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

// PHP 8.6 compatibility guard for Laravel 12 vendor classes:
// Prevents vendor E_DEPRECATED notices (e.g. spl_object_hash) from corrupting JSON responses
// and preloads SessionHandlerInterface drivers under a targeted guard so PHP 8.6's PHP 9.0
// create_sid() warning doesn't trigger an ErrorException via HandleExceptions.
if (PHP_VERSION_ID >= 80600) {
    ini_set('display_errors', '0');
    set_error_handler(static function (int $severity, string $message): bool {
        return $severity === E_DEPRECATED
            || $severity === E_USER_DEPRECATED
            || ($severity === E_WARNING && str_contains($message, 'SessionHandlerInterface'));
    });

    foreach ([
        \Illuminate\Session\ArraySessionHandler::class,
        \Illuminate\Session\CacheBasedSessionHandler::class,
        \Illuminate\Session\CookieSessionHandler::class,
        \Illuminate\Session\DatabaseSessionHandler::class,
        \Illuminate\Session\FileSessionHandler::class,
        \Illuminate\Session\NullSessionHandler::class,
    ] as $sessionHandlerClass) {
        class_exists($sessionHandlerClass);
    }

    restore_error_handler();
}

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up'
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'librarian' => \App\Http\Middleware\EnsureLibrarian::class,
        ]);
        $middleware->alias([
            'librarian' => \App\Http\Middleware\EnsureLibrarian::class,
            'set_locale' => \App\Http\Middleware\SetLocale::class,
            'role' => \App\Http\Middleware\CheckRole::class,
        ]);

        $middleware->web(append: [
            \App\Http\Middleware\SetLocale::class,
        ]);

        $middleware->api(append: [
            \App\Http\Middleware\SetLocale::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
