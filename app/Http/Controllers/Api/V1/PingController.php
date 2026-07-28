<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;

/**
 * Health/format probe. Exists so the response envelope has a test target that does
 * not depend on any feature, and so the app developers can verify connectivity.
 */
final class PingController extends BaseController
{
    public function __invoke(): JsonResponse
    {
        return $this->ok([
            'app' => config('app.name'),
            'version' => 'v1',
            'time' => now()->toIso8601String(),
            'locale' => app()->getLocale(),
        ], 'pong');
    }
}
