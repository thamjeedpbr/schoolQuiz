<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\Sanitizer;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * Every write request extends this, so input cleaning happens in one place instead
 * of being copy-pasted (or forgotten) per endpoint.
 *
 * Subclasses declare which fields get which treatment:
 *
 *   protected array $sanitizeText   = ['name', 'address_line'];
 *   protected array $sanitizeHtml   = ['body'];
 *   protected array $sanitizeDigits = ['pincode'];
 *   protected array $sanitizePhone  = ['phone'];
 *   protected array $sanitizeEmail  = ['email'];
 *   protected array $translatable   = ['name', 'body'];   // ["ml" => ..., "en" => ...]
 */
abstract class BaseFormRequest extends FormRequest
{
    /** @var list<string> */
    protected array $sanitizeText = [];

    /** @var list<string> */
    protected array $sanitizeHtml = [];

    /** @var list<string> */
    protected array $sanitizeDigits = [];

    /** @var list<string> */
    protected array $sanitizePhone = [];

    /** @var list<string> */
    protected array $sanitizeEmail = [];

    /** @var list<string> */
    protected array $translatable = [];

    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $data = $this->all();

        $data = $this->trimAll($data);

        foreach ($this->sanitizeText as $field) {
            $this->applyTo($data, $field, Sanitizer::text(...));
        }

        foreach ($this->sanitizeHtml as $field) {
            $this->applyTo($data, $field, Sanitizer::html(...));
        }

        foreach ($this->sanitizeDigits as $field) {
            $this->applyTo($data, $field, Sanitizer::digits(...));
        }

        foreach ($this->sanitizePhone as $field) {
            $this->applyTo($data, $field, Sanitizer::phone(...));
        }

        foreach ($this->sanitizeEmail as $field) {
            $this->applyTo($data, $field, Sanitizer::email(...));
        }

        // Translatable fields arrive as {"ml": "...", "en": "..."} - clean each locale.
        foreach ($this->translatable as $field) {
            $value = data_get($data, $field);

            if (is_array($value)) {
                foreach ($value as $locale => $text) {
                    if (is_string($text)) {
                        $value[$locale] = Sanitizer::text($text);
                    }
                }

                data_set($data, $field, array_filter($value, static fn (mixed $v): bool => $v !== null));
            }
        }

        $this->replace($data);
    }

    /**
     * API callers get the error envelope; the Blade admin panel gets the ordinary
     * redirect-back-with-errors, so the same request classes serve both.
     */
    protected function failedValidation(Validator $validator): never
    {
        if (! $this->expectsJson()) {
            parent::failedValidation($validator);
        }

        throw new HttpResponseException(response()->json([
            'success' => false,
            'message' => 'Validation failed.',
            'errors' => $validator->errors()->toArray(),
            'error_code' => 'VALIDATION_ERROR',
        ], 422));
    }

    /**
     * Trim every string and turn "" into null, recursively.
     *
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    private function trimAll(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_array($value)) {
                $data[$key] = $this->trimAll($value);
            } elseif (is_string($value)) {
                $trimmed = trim($value);
                $data[$key] = $trimmed === '' ? null : $trimmed;
            }
        }

        return $data;
    }

    /**
     * @param  array<mixed>  $data
     * @param  callable(?string): ?string  $sanitizer
     */
    private function applyTo(array &$data, string $field, callable $sanitizer): void
    {
        $value = data_get($data, $field);

        if (is_string($value)) {
            data_set($data, $field, $sanitizer($value));
        }
    }
}
