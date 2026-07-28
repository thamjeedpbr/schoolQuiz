<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Http\ApiResponse;

/**
 * Every API controller extends this. It exists so responses cannot drift.
 */
abstract class BaseController extends Controller
{
    use ApiResponse;
}
