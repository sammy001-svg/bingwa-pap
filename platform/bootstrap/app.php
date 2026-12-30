<?php

use App\Http\Middleware\EnsureActive;
use App\Http\Middleware\FinishUpdate;
use App\Http\Middleware\RequireRole;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SetupGate;
use App\Http\Middleware\SetupStep;
use App\Support\Setup;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Only says dark or light, and the page's own script sets it.
        $middleware->encryptCookies(except: ['theme']);
        $middleware->web(append: [SecurityHeaders::class, EnsureActive::class], prepend: [SetupGate::class, FinishUpdate::class]);
        $middleware->api(prepend: [SetupGate::class, FinishUpdate::class]);
        $middleware->alias(['role' => RequireRole::class, 'setup' => SetupStep::class]);
        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(fn (Request $request) => route($request->user()->role->homeRoute()));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontFlash(['api_key', 'access_key', 'consumer_key', 'consumer_secret', 'passkey']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();

$app->afterBootstrapping(LoadConfiguration::class, Setup::configure(...));

return $app;
