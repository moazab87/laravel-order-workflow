<?php

use App\Orders\WorkflowException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(api: __DIR__.'/../routes/api.php')
    ->withMiddleware()
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->dontReport(WorkflowException::class);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request): bool => $request->is('api/*') || $request->expectsJson()
        );

        $exceptions->render(fn (WorkflowException $error) => response()->json([
            'error' => ['code' => $error->errorCode, 'message' => $error->getMessage()],
        ], $error->httpStatus));

        $exceptions->render(fn (ValidationException $error) => response()->json([
            'error' => [
                'code' => 'invalid_request',
                'message' => 'The request failed validation.',
                'fields' => $error->errors(),
            ],
        ], 422));

        $exceptions->render(function (HttpExceptionInterface $error, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'error' => ['code' => 'http_error', 'message' => match ($error->getStatusCode()) {
                    404 => 'Route not found.',
                    405 => 'Method not allowed.',
                    default => 'The request could not be completed.',
                }],
            ], $error->getStatusCode(), $error->getHeaders());
        });
    })
    ->create();
