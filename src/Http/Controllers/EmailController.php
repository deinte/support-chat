<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Http\Controllers;

use Deinte\SupportChat\Actions\RecordVisitorEmail;
use Deinte\SupportChat\Actions\ResolveConversation;
use Deinte\SupportChat\Contracts\ContextProvider;
use Deinte\SupportChat\Http\Payload;
use Deinte\SupportChat\Http\Requests\StoreEmailRequest;
use Deinte\SupportChat\SupportChat;
use Illuminate\Http\JsonResponse;

final class EmailController
{
    public function __invoke(StoreEmailRequest $request, ContextProvider $contexts, ResolveConversation $resolve, RecordVisitorEmail $recordEmail): JsonResponse
    {
        $context = $contexts->resolve($request);
        $conversation = $resolve->execute($request, $context);

        if ($conversation === null) {
            return response()->json([
                'message' => SupportChat::text('error_no_conversation'),
                'errors' => ['email' => [SupportChat::text('error_no_conversation')]],
            ], 422);
        }

        // The account's own address stays: a signed-out visitor cannot change it.
        if (! ResolveConversation::viaMailLink($conversation, $context)) {
            $recordEmail->execute($conversation, (string) $request->input('email'));
        }

        return response()->json(['conversation' => Payload::conversation($conversation)]);
    }
}
