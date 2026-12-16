<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;

/**
 * The Tutorial screen: what each part of the app does, in simple words.
 *
 * @group Catalogue
 */
final class TutorialController extends BaseController
{
    /**
     * Every topic, in order, in Malayalam AND English.
     *
     * Both languages come down together because the screen has its own language
     * switch, and flipping it should not need the network.
     *
     * @unauthenticated
     */
    public function index(): JsonResponse
    {
        return $this->ok(config('tutorial'));
    }
}
