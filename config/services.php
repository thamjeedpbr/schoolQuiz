<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /*
     * Razorpay. The key is public and reaches the browser; the secret signs
     * orders and verifies callbacks and must not. The webhook secret is a
     * different value again, set on the webhook in their dashboard - without it
     * no webhook is trusted, because that endpoint grants subscriptions.
     *
     * All three absent is a supported state: the app falls back to the fake
     * gateway, which is what every test and any machine without credentials
     * uses. See AppServiceProvider.
     */
    'razorpay' => [
        'key' => env('RAZORPAY_KEY'),
        'secret' => env('RAZORPAY_SECRET'),
        'webhook_secret' => env('RAZORPAY_WEBHOOK_SECRET'),
    ],

    /*
     * The public website (schoolQuiz-Frontend). Its landing page is pre-rendered
     * with the plan prices, so saving a plan or price POSTs this deploy hook to
     * rebuild it (App\Support\SiteRebuild). Unset: nothing is called.
     */
    'site' => [
        'rebuild_hook_url' => env('SITE_REBUILD_HOOK_URL'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
