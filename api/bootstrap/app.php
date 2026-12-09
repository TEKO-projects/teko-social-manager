<?php

use App\Http\Middleware\PublishDuePosts;
use App\Http\Middleware\ResolveSocialCredentials;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Railway termina el HTTPS en su proxy: sin esto url() genera http:// (p. ej. la URL del webhook de WhatsApp).
        $middleware->trustProxies(at: '*');
        $middleware->statefulApi();
        $middleware->appendToGroup('api', PublishDuePosts::class);
        $middleware->alias([
            'social' => ResolveSocialCredentials::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
