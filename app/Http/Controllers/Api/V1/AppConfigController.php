<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Enums\AppScreen;
use App\Support\AppSettings;
use Illuminate\Http\JsonResponse;

/**
 * How the installed app should behave, as an administrator has set it.
 *
 * @group Catalogue
 */
final class AppConfigController extends BaseController
{
    /**
     * The app's settings.
     *
     * `screenshots.blocked` lists the screens that cannot be captured; every
     * other screen can. Public, because the login screen is one of them.
     *
     * @unauthenticated
     */
    public function __invoke(): JsonResponse
    {
        return $this->ok([
            'screenshots' => [
                'blocked' => array_map(
                    fn (AppScreen $screen): string => $screen->value,
                    AppSettings::screenshotBlockedScreens(),
                ),
            ],
        ]);
    }
}
