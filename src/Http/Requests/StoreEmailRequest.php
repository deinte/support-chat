<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Http\Requests;

final class StoreEmailRequest extends WidgetRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return ['email' => ['required', 'string', 'email', 'max:254']];
    }
}
