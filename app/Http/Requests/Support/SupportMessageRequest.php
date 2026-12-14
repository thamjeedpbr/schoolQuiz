<?php

declare(strict_types=1);

namespace App\Http\Requests\Support;

use App\Http\Requests\BaseFormRequest;
use Illuminate\Http\UploadedFile;

/**
 * One help desk message: text, screenshots, or both - never neither. Shared by
 * the student API and the admin reply box, so the limits are the same.
 */
class SupportMessageRequest extends BaseFormRequest
{
    /** @var list<string> */
    protected array $sanitizeText = ['message'];

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $max = (int) config('quiz.support.max_attachments');

        return [
            'message' => ['nullable', 'string', 'max:'.(int) config('quiz.support.message_max_length'), 'required_without:attachments'],
            'attachments' => ['nullable', 'array', 'max:'.$max],
            'attachments.*' => ['file', 'image', 'mimes:jpeg,jpg,png,webp', 'max:'.(int) config('quiz.support.max_attachment_kb')],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'message.required_without' => 'Write a message or attach a screenshot.',
        ];
    }

    public function body(): ?string
    {
        $message = $this->input('message');

        return is_string($message) && $message !== '' ? $message : null;
    }

    /** @return list<UploadedFile> */
    public function attachments(): array
    {
        $files = $this->file('attachments', []);

        // Validation ('attachments.*' => file) has already ruled out anything else.
        return array_values(is_array($files) ? $files : [$files]);
    }
}
