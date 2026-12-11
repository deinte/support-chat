<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Actions;

use Deinte\SupportChat\Contracts\SlackClient;
use Deinte\SupportChat\Enums\ConversationStatus;
use Deinte\SupportChat\Enums\MessageAuthor;
use Deinte\SupportChat\Exceptions\SlackException;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Models\Message;
use Deinte\SupportChat\Slack\ThreadFormatter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/** A later visitor message: posted into the thread first, stored only once Slack has it. */
final class AppendVisitorMessage
{
    public function __construct(
        private readonly SlackClient $slack,
        private readonly ThreadFormatter $formatter,
    ) {}

    /** @throws SlackException */
    public function execute(Conversation $conversation, string $body): Message
    {
        $reply = $this->formatter->reply($conversation, $body);

        try {
            $ref = $this->slack->postMessage(
                (string) $conversation->slack_channel,
                $reply['text'],
                $reply['blocks'],
                $conversation->slack_thread_ts,
                $reply['as'],
            );
        } catch (SlackException $exception) {
            Log::warning('Support chat: could not post a visitor message to Slack', [
                'error' => $exception->error,
                'conversation' => $conversation->public_id,
            ]);

            if ($exception->isSetupProblem()) {
                report($exception);
            }

            throw $exception;
        }

        return DB::transaction(function () use ($conversation, $ref, $body): Message {
            $message = $conversation->messages()->create([
                'author' => MessageAuthor::Visitor,
                'body' => $body,
                'slack_ts' => $ref->ts,
            ]);

            $conversation->update([
                'status' => ConversationStatus::Open,
                'last_visitor_message_at' => now(),
                'last_seen_at' => now(),
            ]);

            return $message->setRelation('conversation', $conversation);
        });
    }
}
