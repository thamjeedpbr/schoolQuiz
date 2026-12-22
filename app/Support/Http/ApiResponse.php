<?php

declare(strict_types=1);

namespace App\Support\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Http\Resources\Json\ResourceCollection;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The one and only API response envelope.
 *
 * Every controller extends BaseController and returns through these methods, so the
 * Flutter and Vue clients only ever parse three shapes:
 *
 *   { success: true,  message, data, meta }
 *   { success: true,  data: [...], meta: { current_page, per_page, total, last_page } }
 *   { success: false, message, errors, error_code }
 *
 * Never return a bare array or response()->json([...]) from a controller.
 */
trait ApiResponse
{
    protected function ok(mixed $data = null, ?string $message = null, int $code = 200): JsonResponse
    {
        return $this->envelope($data, $message, $code);
    }

    protected function created(mixed $data, ?string $message = null): JsonResponse
    {
        return $this->envelope($data, $message ?? 'Created', 201);
    }

    protected function noContent(): JsonResponse
    {
        return response()->json(null, 204);
    }

    /**
     * Paginated list. `meta` is always the same four keys - Laravel's raw links
     * blob is deliberately dropped so clients never depend on it.
     *
     * @param  LengthAwarePaginator<int, mixed>  $paginator
     * @param  class-string<JsonResource>|null  $resource
     */
    /**
     * @param  LengthAwarePaginator<array-key, mixed>  $paginator
     * @param  array<string, mixed>  $meta  extra keys beside the pagination ones, e.g. a board's `updated_at`
     */
    protected function paginated(LengthAwarePaginator $paginator, ?string $resource = null, ?string $message = null, array $meta = []): JsonResponse
    {
        $items = $resource !== null
            ? $resource::collection($paginator->getCollection())
            : $paginator->getCollection();

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $items,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                ...$meta,
            ],
        ]);
    }

    /**
     * @param  array<string, list<string>>  $errors
     */
    protected function fail(
        string $message,
        int $code = 400,
        array $errors = [],
        string $errorCode = 'REQUEST_FAILED',
    ): JsonResponse {
        return response()->json(array_filter([
            'success' => false,
            'message' => $message,
            'errors' => $errors === [] ? null : $errors,
            'error_code' => $errorCode,
        ], static fn (mixed $v): bool => $v !== null), $code);
    }

    private function envelope(mixed $data, ?string $message, int $code): JsonResponse
    {
        $meta = null;

        // A resource collection built from a paginator carries its own meta; keep
        // the envelope's meta shape identical to ::paginated().
        if ($data instanceof ResourceCollection && $data->resource instanceof LengthAwarePaginator) {
            $paginator = $data->resource;

            $meta = [
                'current_page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
            ];
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'data' => $data,
            'meta' => $meta,
        ], $code);
    }
}
