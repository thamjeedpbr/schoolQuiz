<?php

use App\Providers\AdminNavServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\EventServiceProvider;
use App\Providers\RateLimitServiceProvider;

return [
    AppServiceProvider::class,
    EventServiceProvider::class,
    AdminNavServiceProvider::class,
    RateLimitServiceProvider::class,
];
