<?php

use App\Exceptions\BusinessException;
use App\Http\Middleware\EnsureBranchWritable;
use App\Http\Middleware\ForceHttps;
use App\Http\Middleware\SanitizeInput;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Validation\ValidationException;
use PHPOpenSourceSaver\JWTAuth\Exceptions\JWTException;
use Spatie\Permission\Exceptions\UnauthorizedException;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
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
        $middleware->api(prepend: [\App\Http\Middleware\SetLocale::class]);
        $middleware->api(append: [
            ForceHttps::class,
            SanitizeInput::class,
            SecurityHeaders::class,
            ThrottleRequests::class.':60,1',
        ]);

        $middleware->alias([
            'auth' => \PHPOpenSourceSaver\JWTAuth\Http\Middleware\Authenticate::class,
            'jwt.auth' => \PHPOpenSourceSaver\JWTAuth\Http\Middleware\Authenticate::class,
            'jwt.refresh' => \PHPOpenSourceSaver\JWTAuth\Http\Middleware\RefreshToken::class,
            'permission' => PermissionMiddleware::class,
            'role' => RoleMiddleware::class,
            'sanitize.input' => SanitizeInput::class,
            'security.headers' => SecurityHeaders::class,
            'branch.writable' => EnsureBranchWritable::class,
            'password.changed' => \App\Http\Middleware\EnsurePasswordChanged::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $isApi = fn (Request $r) => $r->is('api/*') || $r->expectsJson();
        $json = fn (string $message, int $status, array $extra = []) => response()->json(['status' => 'error', 'message' => $message] + $extra, $status);

        $exceptions->shouldRenderJsonWhen(fn (Request $r) => $isApi($r));

        $exceptions->render(fn (ValidationException $e, Request $r) => $isApi($r)
            ? $json('Validation failed', 422, ['errors' => $e->errors()]) : null);

        $exceptions->render(fn (AuthenticationException $e, Request $r) => $isApi($r) ? $json('Unauthenticated', 401) : null);
        $exceptions->render(fn (JWTException $e, Request $r) => $isApi($r) ? $json('Invalid or expired token', 401) : null);

        $exceptions->render(fn (UnauthorizedException|AuthorizationException $e, Request $r) => $isApi($r)
            ? $json('You do not have permission to perform this action', 403) : null);

        $exceptions->render(function (NotFoundHttpException $e, Request $r) use ($isApi, $json) {
            if (! $isApi($r)) {
                return null;
            }
            $prev = $e->getPrevious();
            $name = $prev instanceof ModelNotFoundException ? class_basename($prev->getModel()) : 'Resource';

            return $json("{$name} not found", 404);
        });

        $exceptions->render(fn (ThrottleRequestsException $e, Request $r) => $isApi($r) ? $json('Too many requests', 429) : null);

        $exceptions->render(fn (BusinessException $e, Request $r) => $isApi($r) ? $json($e->getMessage(), $e->status) : null);

        $exceptions->render(function (QueryException $e, Request $r) use ($isApi, $json) {
            if (! $isApi($r)) {
                return null;
            }
            if (($e->errorInfo[1] ?? null) === 1062) {
                return $json('Duplicate record', 409);
            }
            if (($e->errorInfo[1] ?? null) === 1451) {
                return $json('Record is in use and cannot be deleted', 409);
            }

            return null;
        });

        $exceptions->render(function (\Throwable $e, Request $r) use ($isApi, $json) {
            if (! $isApi($r)) {
                return null;
            }
            if ($e instanceof HttpExceptionInterface) {
                return $json($e->getMessage() ?: 'Request failed', $e->getStatusCode());
            }

            return $json('Internal server error', 500, config('app.debug') ? ['error' => $e->getMessage()] : []);
        });
    })->create();
