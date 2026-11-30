<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Http;

use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Models\Message;

/** The JSON shapes the widget reads. Never the email address, token or staff context. */
final class Payload
{
    /** @return array{id: string, status: string, email_known: bool, awaiting_reply_since: string|null}|null */
    public static function conversation(?Conversation $conversation): ?array
    {
        if ($conversation === null) {
            return null;
        }

        return [
            'id' => $conversation->public_id,
            'status' => $conversation->status->value,
            'email_known' => $conversation->hasUsableEmail(),
            'awaiting_reply_since' => $conversation->awaitingReplySince()?->toIso8601ZuluString(),
        ];
    }

    /** @return array{id: int, author: string, body: string, created_at: string} */
    public static function message(Message $message): array
    {
        return [
            'id' => $message->id,
            'author' => $message->author->value,
            'body' => $message->body,
            'created_at' => $message->created_at->toIso8601ZuluString(),
        ];
    }
}
