<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Webhooks are called by other servers; they authenticate by signature/token instead.
        $middleware->validateCsrfTokens(except: ['webhooks/*', 'tg/app/*']);
        // Presence (who is at work) and the break lock.
        $middleware->web(append: [\App\Http\Middleware\EnsureTwoFactor::class, \App\Http\Middleware\TrackPresence::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();
