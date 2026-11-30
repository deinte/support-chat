<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Http\Requests;

use Deinte\SupportChat\Support\MessageBody;

final class StoreMessageRequest extends WidgetRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['body' => MessageBody::clean($this->input('body'), truncate: false)]);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:'.(int) config('support-chat.limits.message_length', 2000)],
            'email' => ['nullable', 'string', 'email', 'max:254'],
            'page_url' => ['nullable', 'string', 'max:2048'],
            'website' => ['nullable'],
        ];
    }

    public function honeypotFilled(): bool
    {
        $value = $this->input('website');

        return $value !== null && $value !== '';
    }

    public function pageUrl(): ?string
    {
        $url = $this->input('page_url');

        return is_string($url) && preg_match('#^https?://#i', $url) ? $url : null;
    }
}
