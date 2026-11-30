<?php

use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\EnsureUserIsActive;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Request-id assignment is a logging/observability foundation
        // concern and applies to every request (web + api). It carries no
        // business meaning and must not be confused with company/tenant
        // context, which does not exist until later phases.
        $middleware->prepend(AssignRequestId::class);

        $middleware->statefulApi();
        $middleware->appendToGroup('api', Illuminate\Session\Middleware\StartSession::class);

        // F-07: every authenticated API request re-checks that the account is still active.
        $middleware->api(append: [EnsureUserIsActive::class]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        // Consistent JSON error envelope for the whole application:
        //   { "message": string, "errors": object|null, "request_id": string|null }
        // No business-specific error codes are introduced here — that is
        // for the domains that will define them in later phases.
        $requestId = static fn (Request $request): ?string => $request->attributes->get('request_id');

        $exceptions->render(function (ValidationException $e, Request $request) use ($requestId) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => $e->getMessage(),
                    'errors' => $e->errors(),
                    'request_id' => $requestId($request),
                ], $e->status);
            }
        });

        $exceptions->render(function (AuthenticationException $e, Request $request) use ($requestId) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => $e->getMessage() ?: 'Unauthenticated.',
                    'errors' => null,
                    'request_id' => $requestId($request),
                ], 401);
            }
        });

        $exceptions->render(function (AuthorizationException $e, Request $request) use ($requestId) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => $e->getMessage() ?: 'This action is unauthorized.',
                    'errors' => null,
                    'request_id' => $requestId($request),
                ], 403);
            }
        });

        $exceptions->render(function (ModelNotFoundException $e, Request $request) use ($requestId) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => 'The requested resource was not found.',
                    'errors' => null,
                    'request_id' => $requestId($request),
                ], 404);
            }
        });

        $exceptions->render(function (NotFoundHttpException $e, Request $request) use ($requestId) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => 'The requested resource was not found.',
                    'errors' => null,
                    'request_id' => $requestId($request),
                ], 404);
            }
        });

        $exceptions->render(function (HttpExceptionInterface $e, Request $request) use ($requestId) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => $e->getMessage() ?: 'An error occurred while processing the request.',
                    'errors' => null,
                    'request_id' => $requestId($request),
                ], $e->getStatusCode());
            }
        });

        $exceptions->render(function (Throwable $e, Request $request) use ($requestId) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => config('app.debug') ? $e->getMessage() : 'An unexpected error occurred.',
                    'errors' => null,
                    'request_id' => $requestId($request),
                ], 500);
            }
        });
    })->create();
