<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Http\Requests;

use Illuminate\Validation\Rule;

final class ProactiveRequest extends WidgetRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        $keys = collect((array) config('support-chat.proactive.triggers', []))->pluck('key')->filter()->all();

        return [
            'key' => ['required', 'string', Rule::in($keys)],
            'action' => ['required', Rule::in(['shown', 'dismissed', 'accepted'])],
        ];
    }
}
