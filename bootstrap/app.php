<?php

use App\Http\Middleware\AdminDoor;
use App\Http\Middleware\Enter;
use App\Http\Middleware\Headers;
use App\Support\Fail;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::prefix('api/v1')->group(base_path('routes/api.php'));
            Route::group([], base_path('routes/web.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias(['enter' => Enter::class, 'admin' => AdminDoor::class]);
        $middleware->append(Headers::class);
        $middleware->trustProxies(at: array_filter(explode(',', (string) env('TRUSTED_PROXIES', ''))));
        // Random tokens: they are looked up by their hash, so there is nothing to hide by encrypting them once more.
        $middleware->encryptCookies(except: [Enter::LOGIN, Enter::DEVICE, Enter::ADMIN]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport(Fail::class);
        $exceptions->shouldRenderJsonWhen(fn (Request $request): bool => $request->is('api/*', 'site/*') || $request->expectsJson());
        $exceptions->render(fn (Fail $e, Request $request) => $request->is('api/*', 'site/*') || $request->expectsJson()
            ? response()->json(['error' => ['code' => $e->why, 'bn' => $e->bn, 'en' => $e->en] + $e->data] + ($request->is('site/*') ? ['message' => $e->en] : []), $e->status)
            : response()->view('message', ['bn' => $e->bn, 'en' => $e->en], $e->status));
        // A patient's data must not reach the log with a failed query.
        $exceptions->dontFlash(['pin', 'phone', 'health', 'patient', 'name', 'address', 'rx']);
        $exceptions->map(Illuminate\Database\QueryException::class, fn (Illuminate\Database\QueryException $e) => $e instanceof Illuminate\Database\UniqueConstraintViolationException || app()->environment('local', 'testing')
            ? $e : new RuntimeException('Database error '.$e->getCode().' in '.preg_replace('/\s+/', ' ', mb_substr($e->getSql(), 0, 300))));
    })->create();
