<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Inbound;

use Deinte\SupportChat\Actions\AppendVisitorMessage;
use Deinte\SupportChat\Data\InboundEmail;
use Deinte\SupportChat\Exceptions\SlackException;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Models\Message;
use Deinte\SupportChat\Support\MessageBody;

/**
 * An emailed visitor reply becomes a visitor message in its conversation,
 * provided the sender is the conversation's address and it is not closed.
 */
final class HandleInboundEmail
{
    public function __construct(private readonly AppendVisitorMessage $append) {}

    /** @throws SlackException */
    public function execute(InboundEmail $email): ?Message
    {
        $conversation = Conversation::query()->where('public_id', $email->conversationId)->first();
        $body = MessageBody::clean($email->body);

        if ($conversation === null
            || $conversation->isClosed()
            || $body === ''
            || $conversation->slack_thread_ts === null
            || strcasecmp((string) $conversation->email, $email->fromEmail) !== 0) {
            return null;
        }

        return $this->append->execute($conversation, $body);
    }
}
