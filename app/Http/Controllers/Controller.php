<?php

namespace App\Http\Controllers;

use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

abstract class Controller
{
    /** Gives every controller $this->authorize() for the policies in app/Policies. */
    use AuthorizesRequests;
}
