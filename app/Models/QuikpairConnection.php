<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Our connection to QuikPair, made with "Connect with QuikPair" in the panel.
 *
 * While one exists it is the WhatsApp sender (WhatsAppManager prefers it over
 * WHATSAPP_DRIVER), its number is the one students message to verify, and its
 * secret signs the inbound webhook. The key and secret are encrypted at rest and
 * never rendered.
 *
 * @property int $id
 * @property string $api_key
 * @property string $base_url
 * @property list<string>|null $abilities
 * @property bool $allow_paid
 * @property string|null $phone_number_id
 * @property string|null $display_phone_number
 * @property string|null $verified_name
 * @property string|null $quality_rating
 * @property string|null $account_status
 * @property string|null $webhook_endpoint_id
 * @property string|null $webhook_secret
 * @property string|null $webhook_error
 * @property string|null $otp_template_name
 * @property string|null $otp_template_language
 * @property string|null $otp_template_status
 * @property string|null $otp_template_error
 * @property string|null $register_flow_id
 * @property string|null $register_meta_flow_id
 * @property int|null $register_flow_version
 * @property string|null $register_flow_status
 * @property list<mixed>|null $register_flow_errors
 * @property string|null $quiz_flow_id
 * @property string|null $quiz_meta_flow_id
 * @property string|null $quiz_flow_status
 * @property list<mixed>|null $quiz_flow_errors
 * @property string|null $flow_data_secret
 * @property int|null $connected_by
 * @property Carbon|null $synced_at
 * @property Carbon|null $created_at
 */
final class QuikpairConnection extends BaseModel
{
    private const CACHE_KEY = 'quikpair_connection';

    protected $guarded = ['id'];

    /** @var list<string> */
    protected $hidden = ['api_key', 'webhook_secret', 'flow_data_secret'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'webhook_secret' => 'encrypted',
            'flow_data_secret' => 'encrypted',
            'register_flow_errors' => 'array',
            'register_flow_version' => 'integer',
            'quiz_flow_errors' => 'array',
            'abilities' => 'array',
            'allow_paid' => 'boolean',
            'synced_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        $forget = fn () => Cache::forget(self::CACHE_KEY);
        self::saved($forget);
        self::deleted($forget);
    }

    /** The live connection, if any. Cached: read on every WhatsApp send. */
    public static function current(): ?self
    {
        $id = Cache::rememberForever(self::CACHE_KEY, fn (): int => (int) self::query()->latest('id')->value('id'));

        return $id === 0 ? null : self::query()->find($id);
    }

    /** Whether Meta has published the registration form, so it can be sent. */
    public function registerFormReady(): bool
    {
        return $this->formReady('register');
    }

    /** Whether Meta has published this form ('register' or 'quiz'), so it can be sent. */
    public function formReady(string $form): bool
    {
        return $this->getAttribute($form.'_flow_status') === 'published' && filled($this->getAttribute($form.'_meta_flow_id'));
    }

    /** E.164 digits of the business number, for wa.me links. */
    public function number(): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $this->display_phone_number);

        return $digits === '' ? null : $digits;
    }

    public function otpTemplateApproved(): bool
    {
        return $this->otp_template_name !== null && $this->otp_template_status === 'APPROVED';
    }
}
