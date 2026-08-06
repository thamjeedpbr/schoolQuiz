<?php

namespace App\Services\WhatsApp;

/**
 * Capability keys for WhatsAppDriverContract::supports(). Providers differ in
 * what the underlying protocol allows — templates are Cloud-API only, existence
 * checks are unofficial-protocol only — so branch on these rather than on the
 * driver name.
 */
final class Feature
{
    public const TEXT        = 'text';
    public const MEDIA       = 'media';
    public const LOCATION    = 'location';
    public const TEMPLATE    = 'template';
    public const BUTTONS     = 'buttons';
    public const LIST        = 'list';
    public const EXISTS      = 'exists';
    public const IDEMPOTENCY = 'idempotency';

    private function __construct() {}
}
