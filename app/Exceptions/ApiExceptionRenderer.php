<?php

declare(strict_types=1);

namespace App\Exceptions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Spatie\QueryBuilder\Exceptions\InvalidQuery;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Throwable;

/**
 * Maps every exception to the single error envelope, so a 401, a 422 and an
 * unhandled 500 all look the same to the client:
 *
 *   { success: false, message, errors?, error_code }
 *
 * DomainException subclasses render themselves and are left alone.
 */
final class ApiExceptionRenderer
{
    public function __invoke(Throwable $e, Request $request): ?JsonResponse
    {
        if (! $request->is('api/*')) {
            return null;
        }

        if ($e instanceof DomainException) {
            return $e->render();
        }

        return match (true) {
            $e instanceof ValidationException => $this->make(
                'Validation failed.', 422, 'VALIDATION_ERROR', $e->errors(),
            ),
            $e instanceof AuthenticationException => $this->make(
                'Unauthenticated.', 401, 'UNAUTHENTICATED',
            ),
            $e instanceof AuthorizationException => $this->make(
                $e->getMessage() ?: 'This action is unauthorized.', 403, 'FORBIDDEN',
            ),
            $e instanceof ModelNotFoundException, $e instanceof NotFoundHttpException => $this->make(
                'Resource not found.', 404, 'NOT_FOUND',
            ),
            $e instanceof MethodNotAllowedHttpException => $this->make(
                'Method not allowed.', 405, 'METHOD_NOT_ALLOWED',
            ),
            $e instanceof TooManyRequestsHttpException => $this->make(
                'Too many requests. Please slow down.', 429, 'TOO_MANY_REQUESTS',
            ),
            // Asking to filter, sort or include by something the endpoint does not
            // offer. Says so plainly, rather than silently returning every row.
            $e instanceof InvalidQuery => $this->make(
                $e->getMessage(), 400, 'INVALID_QUERY',
            ),
            default => $this->serverError($e),
        };
    }

    private function serverError(Throwable $e): JsonResponse
    {
        $status = $e instanceof HttpExceptionInterface ? $e->getStatusCode() : 500;

        // Internals are only ever exposed with debug on - never in production.
        $message = config('app.debug')
            ? $e->getMessage()
            : 'Something went wrong. Please try again.';

        return $this->make($message, $status, $status === 500 ? 'SERVER_ERROR' : 'REQUEST_FAILED');
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    private function make(string $message, int $status, string $errorCode, array $errors = []): JsonResponse
    {
        return response()->json(array_filter([
            'success' => false,
            'message' => $message,
            'errors' => $errors === [] ? null : $errors,
            'error_code' => $errorCode,
        ], static fn (mixed $v): bool => $v !== null), $status);
    }
}
