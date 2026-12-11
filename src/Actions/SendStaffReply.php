<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Actions;

use Deinte\SupportChat\Contracts\SlackClient;
use Deinte\SupportChat\Exceptions\SlackException;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Models\Message;
use Deinte\SupportChat\Slack\ThreadFormatter;
use Deinte\SupportChat\Support\MessageBody;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * A staff reply written outside Slack: in the host's admin or through an
 * agent tool. It is posted into the conversation's thread first, so whoever
 * follows the thread sees it, and then delivered exactly like a reply typed
 * in Slack (widget, live/async mail fallback).
 *
 * Unlike a visitor message, a Slack failure does not stop the reply: the
 * visitor still gets it. The message then has no `slack_ts`, which is how a
 * caller tells that the thread missed it.
 */
final class SendStaffReply
{
    public function __construct(
        private readonly SlackClient $slack,
        private readonly ThreadFormatter $formatter,
        private readonly ReceiveStaffReply $receive,
    ) {}

    public function execute(Conversation $conversation, string $body, string $authorName, ?string $authorAvatar = null): Message
    {
        $body = MessageBody::clean($body, truncate: false);

        if ($body === '') {
            throw new InvalidArgumentException('A staff reply needs text.');
        }

        $slackTs = $this->postToThread($conversation, $body, $authorName, $authorAvatar);

        /** @var Message $message a ts the bot just received cannot be a duplicate */
        $message = $this->receive->execute($conversation, $body, $slackTs, authorName: $authorName, authorAvatar: $authorAvatar);

        return $message;
    }

    private function postToThread(Conversation $conversation, string $body, string $authorName, ?string $authorAvatar): ?string
    {
        if ($conversation->slack_thread_ts === null || $conversation->slack_channel === null) {
            return null;
        }

        $reply = $this->formatter->staffReply($authorName, $body, $authorAvatar);

        try {
            return $this->slack->postMessage($conversation->slack_channel, $reply['text'], $reply['blocks'], $conversation->slack_thread_ts, $reply['as'])->ts;
        } catch (SlackException $exception) {
            Log::warning('Support chat: could not mirror a staff reply into Slack', [
                'error' => $exception->error,
                'conversation' => $conversation->public_id,
            ]);

            if ($exception->isSetupProblem()) {
                report($exception);
            }

            return null;
        }
    }
}
