<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Http\Requests;

use Deinte\SupportChat\SupportChat;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

/** 422 `{message, errors}` with the package's own message. */
abstract class WidgetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function failedValidation(Validator $validator): never
    {
        throw new HttpResponseException(response()->json([
            'message' => SupportChat::text('error_validation'),
            'errors' => $validator->errors()->toArray(),
        ], 422));
    }
}
