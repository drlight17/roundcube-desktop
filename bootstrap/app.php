<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(\App\Http\Middleware\NoStoreHtml::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

if (PHP_OS_FAMILY === 'Windows') {
    // Laravel only treats paths starting with / or \ as absolute. NativePHP
    // passes user-data cache paths as C:\..., so register Windows drive prefixes.
    foreach (range('A', 'Z') as $drive) {
        $app->addAbsoluteCachePathPrefix($drive . ':');
        $app->addAbsoluteCachePathPrefix(strtolower($drive) . ':');
    }
}

return $app;
