<?php

namespace App\Services\WhatsApp\Exceptions;

/**
 * The active driver cannot do this — e.g. templates on a QR-connected number.
 * Guard with WhatsApp::supports(Feature::TEMPLATE) rather than catching this.
 */
class UnsupportedFeatureException extends WhatsAppException
{
    public static function for(string $driver, string $feature): self
    {
        return new self(
            "The [{$driver}] WhatsApp driver does not support [{$feature}].",
            'unsupported_feature',
            null,
            ['feature' => $feature],
            null,
            $driver,
        );
    }
}
