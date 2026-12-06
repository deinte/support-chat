<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Http;

use Deinte\SupportChat\Enums\MessageAuthor;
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

    /**
     * Staff messages carry who wrote them (name and picture), so the widget can
     * show the person instead of the generic agent.
     *
     * A staff reply that also went out by mail carries when (`mailed_at`).
     *
     * @return array{id: int, author: string, body: string, created_at: string, author_name: string|null, author_avatar: string|null, mailed_at: string|null}
     */
    public static function message(Message $message): array
    {
        $staff = $message->author === MessageAuthor::Staff;

        return [
            'id' => $message->id,
            'author' => $message->author->value,
            'body' => $message->body,
            'created_at' => $message->created_at->toIso8601ZuluString(),
            'author_name' => $staff ? $message->author_name : null,
            'author_avatar' => $staff ? $message->author_avatar : null,
            'mailed_at' => $staff ? $message->notified_at?->toIso8601ZuluString() : null,
        ];
    }
}
