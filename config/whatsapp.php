<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Driver
    |--------------------------------------------------------------------------
    |
    | Which provider sends WhatsApp messages. Every driver implements the same
    | contract (App\Services\WhatsApp\Contracts\WhatsAppDriverContract), so
    | switching provider is a one-line env change — no call sites move.
    |
    | Supported: "adam", "quikpair", "meta", "msg91", "infobip", "log"
    | (a QuikPair connection made in the panel overrides this)
    |
    */

    'default' => env('WHATSAPP_DRIVER', 'adam'),

    /*
    |--------------------------------------------------------------------------
    | Master Switch
    |--------------------------------------------------------------------------
    |
    | When false every send is short-circuited and logged instead of dispatched.
    | Useful for local/staging where a real number would be on the other end.
    |
    */

    'enabled' => env('WHATSAPP_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Phone Normalisation
    |--------------------------------------------------------------------------
    |
    | Providers want E.164 without the leading "+". Numbers are stored here as
    | bare national digits ("9544446002"), so the drivers prefix this country
    | code when the number is clearly not already international.
    |
    | India only for now. Support\PhoneNumber is the single place that knows
    | that; widening to other countries starts there, not here.
    |
    */

    'default_country_code' => env('WHATSAPP_DEFAULT_COUNTRY_CODE', '91'),

    /*
    |--------------------------------------------------------------------------
    | Queue
    |--------------------------------------------------------------------------
    |
    | SendWhatsAppMessage runs here. Providers rate-limit per number (Adam:
    | 20 msg/min), so keep this on a connection that can back off and retry.
    |
    | Note that password-reset codes are sent INLINE, not through this queue —
    | a child is watching the screen waiting for the code, and this app has no
    | long-running worker (the queue uses the database driver).
    |
    */

    'queue' => [
        'connection' => env('WHATSAPP_QUEUE_CONNECTION'),
        'name'       => env('WHATSAPP_QUEUE', 'whatsapp'),
        'tries'      => env('WHATSAPP_QUEUE_TRIES', 3),
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTP
    |--------------------------------------------------------------------------
    */

    'timeout'       => env('WHATSAPP_TIMEOUT', 20),
    'connect_timeout' => env('WHATSAPP_CONNECT_TIMEOUT', 10),

    /*
    |--------------------------------------------------------------------------
    | Drivers
    |--------------------------------------------------------------------------
    */

    'drivers' => [

        // QuikPair WhatsApp API - our own number via Meta's Cloud API. The key is
        // NOT here: it comes from "Connect with QuikPair" (System -> WhatsApp)
        // and is stored encrypted in quikpair_connections. While connected,
        // QuikPair is the sender whatever WHATSAPP_DRIVER says.
        'quikpair' => [
            'base_url' => env('QUIKPAIR_BASE_URL', 'https://backend.quikpair.com/api/v1/whatsapp'),
            // The approval screen the admin is sent to.
            'connect_url' => env('QUIKPAIR_CONNECT_URL', 'https://www.quikpair.com/app/whatsapp/connect-app'),
            // media:write uploads the certificate picture, so WhatsApp never has
            // to fetch it from this server. A key made before it was added needs
            // "Connect with QuikPair" again; until then the picture goes by link.
            'abilities' => ['messages:send', 'messages:read', 'media:write', 'templates:read', 'templates:write', 'webhooks:manage'],
            // Where QuikPair should post events. Defaults to this app's route;
            // set it when APP_URL is not the public https address.
            'webhook_url' => env('QUIKPAIR_WEBHOOK_URL'),
            // The public https address QuikPair forwards the WhatsApp forms'
            // screens to (…/whatsapp/flows/<form>). Defaults to APP_URL; set it
            // when that is not public https.
            'flow_base_url' => env('QUIKPAIR_FLOW_BASE_URL'),
            'webhook_events' => ['message.received', 'template.status'],
            // The AUTHENTICATION template created on connect, for OTP sends.
            'otp_template' => env('QUIKPAIR_OTP_TEMPLATE', 'schoolquiz_login_code'),
            'otp_template_language' => 'en',
        ],

        // Adam Innovations WhatsApp API — https://wa.adaminnovations.in/docs
        'adam' => [
            'base_url'   => env('ADAM_WHATSAPP_BASE_URL', 'https://wa.adaminnovations.in'),
            'api_key'    => env('ADAM_WHATSAPP_API_KEY'),
            // Optional when the key is scoped to a single number. Sending it
            // explicitly works with either key type, so prefer setting it.
            'session_id' => env('ADAM_WHATSAPP_SESSION_ID'),
            // Shown once when registering the webhook; used to verify X-WA-Signature.
            'webhook_secret' => env('ADAM_WHATSAPP_WEBHOOK_SECRET'),
        ],

        // Meta WhatsApp Cloud API — https://developers.facebook.com/docs/whatsapp/cloud-api
        'meta' => [
            'base_url'          => env('META_WHATSAPP_BASE_URL', 'https://graph.facebook.com'),
            'version'           => env('META_WHATSAPP_VERSION', 'v21.0'),
            'phone_number_id'   => env('META_WHATSAPP_PHONE_NUMBER_ID'),
            'access_token'      => env('META_WHATSAPP_ACCESS_TOKEN'),
            'business_account_id' => env('META_WHATSAPP_BUSINESS_ACCOUNT_ID'),
            'default_template_language' => env('META_WHATSAPP_TEMPLATE_LANG', 'en'),
            'webhook_verify_token' => env('META_WHATSAPP_WEBHOOK_VERIFY_TOKEN'),
            'app_secret'        => env('META_WHATSAPP_APP_SECRET'),
        ],

        // MSG91 WhatsApp — https://docs.msg91.com/whatsapp
        'msg91' => [
            'base_url'          => env('MSG91_BASE_URL', 'https://control.msg91.com'),
            'auth_key'          => env('MSG91_AUTH_KEY'),
            // The WhatsApp-enabled number on the MSG91 account, E.164 without "+".
            'integrated_number' => env('MSG91_WHATSAPP_NUMBER'),
            'default_namespace' => env('MSG91_WHATSAPP_NAMESPACE'),
            'default_template_language' => env('MSG91_WHATSAPP_TEMPLATE_LANG', 'en'),
        ],

        // Infobip WhatsApp — https://www.infobip.com/docs/api/channels/whatsapp
        'infobip' => [
            // Account-specific host, e.g. https://xxxxx.api.infobip.com
            'base_url' => env('INFOBIP_BASE_URL'),
            'api_key'  => env('INFOBIP_API_KEY'),
            'sender'   => env('INFOBIP_WHATSAPP_SENDER'),
            'default_template_language' => env('INFOBIP_WHATSAPP_TEMPLATE_LANG', 'en'),
        ],

        // Writes to the log instead of calling out. Local/CI default.
        'log' => [
            'channel' => env('WHATSAPP_LOG_CHANNEL'),
            // Deliberately `warning`, not `info`: this app runs with
            // LOG_LEVEL=warning, and a driver whose entire purpose is to show
            // you the message is useless if the level filters it out. A send
            // that did not really happen is worth a warning anyway.
            'level'   => env('WHATSAPP_LOG_LEVEL', 'warning'),
        ],

    ],


    /*
    |--------------------------------------------------------------------------
    | Inbound messages (Quikpair webhook)
    |--------------------------------------------------------------------------
    |
    | "Verify with WhatsApp" works the other way round from everything else here:
    | the student messages OUR number, and the provider tells us. Quikpair posts
    | a signed `message.received` event to POST /api/v1/webhooks/quikpair.
    |
    | secret:   the `whsec_...` shown once when the endpoint is created in
    |           Quikpair. Empty means the webhook refuses everything - an unsigned
    |           endpoint would let anyone verify any phone number.
    | number:   the business number students message, digits with country code.
    | phone_number_id: optional; when set, events for any other number are ignored.
    | otp_template: approved template name for OTP sends on drivers that need one.
    |
    */

    'inbound' => [
        'secret' => env('QUIKPAIR_WEBHOOK_SECRET'),
        'number' => env('WHATSAPP_VERIFY_NUMBER'),
        'phone_number_id' => env('QUIKPAIR_PHONE_NUMBER_ID'),
        'tolerance_seconds' => 300,
        'otp_template' => env('WHATSAPP_OTP_TEMPLATE'),
    ],

];
