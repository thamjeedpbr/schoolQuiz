<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Resources\BannerResource;
use App\Models\Banner;
use App\Support\CurrentStudent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
     * Each exam category has its own banners. With a student token they are
     * that student's category's - the token decides, never the query string.
     * Without one, `exam_category_id` picks the category (a home screen drawn
     * before sign-in), and with neither it is the default category.
     *
     * @unauthenticated
     */
    public function index(Request $request): JsonResponse
    {
        $request->validate(['exam_category_id' => ['nullable', 'integer']]);

        // The route is public, so read a bearer token if one came with it.
        auth()->shouldUse('sanctum');
        $student = CurrentStudent::tryFrom($request);

        $categoryId = $student !== null
            ? $student->exam_category_id
            : ($request->integer('exam_category_id') ?: null);

        return $this->ok(BannerResource::collection(
            Banner::query()->inExamCategory($categoryId)->live()->ordered()->with('media')->get(),
        ));
    }
}
