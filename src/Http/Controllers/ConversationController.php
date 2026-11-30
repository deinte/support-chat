<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Http\Controllers;

use Deinte\SupportChat\Actions\ResolveConversation;
use Deinte\SupportChat\Contracts\ContextProvider;
use Deinte\SupportChat\Http\Payload;
use Deinte\SupportChat\Models\Message;
use Deinte\SupportChat\SupportChat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ConversationController
{
    public function __invoke(Request $request, ContextProvider $contexts, ResolveConversation $resolve): JsonResponse
    {
        $conversation = $resolve->execute($request, $contexts->resolve($request));

        $messages = [];

        if ($conversation !== null) {
            $conversation->touchSeen();

            $after = filter_var($request->query('after'), FILTER_VALIDATE_INT);

            $messages = $conversation->messages()
                ->when($after !== false, fn ($query) => $query->where('id', '>', $after))
                ->orderBy('id')
                ->get()
                ->map(fn (Message $message) => Payload::message($message))
                ->all();
        }

        return response()->json([
            'conversation' => Payload::conversation($conversation),
            'messages' => $messages,
            'unread' => $conversation?->unreadCount() ?? 0,
            'availability' => SupportChat::availability()->value,
            'server_time' => now()->toIso8601ZuluString(),
            // Fresh token, so the widget can recover from a 419 without a reload.
            'csrf' => csrf_token(),
        ]);
    }
}
