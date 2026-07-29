<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Support\Http\ApiResponse;
use App\Support\Http\BuildsListQueries;

/**
 * Every API controller extends this. It exists so responses cannot drift, and so
 * every list endpoint filters, sorts and paginates the same way.
 */
abstract class BaseController extends Controller
{
    use ApiResponse;
    use BuildsListQueries;
}
