<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\BannerResource;
use App\Models\Banner;
use Illuminate\Http\JsonResponse;

/**
 * The promotional cards on the home screen.
 *
 * @group Banners
 */
final class BannerController extends BaseController
{
    /**
     * Home banners.
     *
     * Active banners inside their scheduled window, in display order. Public:
     * nothing here depends on who is asking, and the app should be able to draw
     * the home screen's furniture before the student's own data arrives.
     *
     * An empty list is the normal answer, not an error - most days there is
     * nothing to promote, and the home screen simply has no banner on it.
     *
     * @unauthenticated
     */
    public function index(): JsonResponse
    {
        return $this->ok(BannerResource::collection(
            Banner::query()->live()->ordered()->with('media')->get(),
        ));
    }
}
