<?php

use App\Http\Middleware\SetDatabaseContext;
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
        // Every signed-in request tells the database its church and user,
        // inside one transaction. Livewire's own requests pass through here too.
        $middleware->web(append: [SetDatabaseContext::class]);

        // Meta posts WhatsApp delivery reports with its own signature, not our form token.
        $middleware->validateCsrfTokens(except: ['webhooks/*']);

        // The member app (everything under /m) has its own sign-in page and home.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('m', 'm/*') ? route('member.login') : route('login'));
        $middleware->redirectUsersTo(fn (Request $request) => $request->is('m', 'm/*') ? route('member.home') : route('home'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
