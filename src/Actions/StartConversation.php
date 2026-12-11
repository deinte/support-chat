<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Actions;

use Deinte\SupportChat\Contracts\SlackClient;
use Deinte\SupportChat\Data\VisitorContext;
use Deinte\SupportChat\Enums\ConversationStatus;
use Deinte\SupportChat\Enums\MessageAuthor;
use Deinte\SupportChat\Exceptions\SlackException;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Models\Message;
use Deinte\SupportChat\Slack\ThreadFormatter;
use Deinte\SupportChat\Support\UserAgent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * First visitor message: opens the Slack thread, then stores the conversation
 * and the message. Slack is called before anything is written, so a Slack
 * failure leaves nothing behind.
 */
final class StartConversation
{
    public function __construct(
        private readonly SlackClient $slack,
        private readonly ThreadFormatter $formatter,
    ) {}

    /** @throws SlackException */
    public function execute(
        VisitorContext $context,
        string $body,
        ?string $email = null,
        ?string $pageUrl = null,
        ?string $userAgent = null,
        ?string $origin = null,
    ): Message {
        $conversation = new Conversation([
            'public_id' => (string) Str::ulid(),
            'visitor_token' => Str::random(64),
            'user_id' => $context->userId,
            'name' => $context->name,
            'email' => $context->email ?? $email,
            'status' => ConversationStatus::Open,
            'context' => array_filter([
                'page_url' => $pageUrl,
                'facts' => $context->facts,
                'admin_url' => $context->adminUrl,
                'avatar_url' => $context->avatarUrl,
                'user_agent' => UserAgent::family($userAgent),
                'locale' => app()->getLocale(),
                // Scheme and host the visitor wrote from, so the mailed continue link
                // returns to that site when one app serves several domains.
                'origin' => $origin,
            ], fn ($value) => $value !== null && $value !== []),
            'last_seen_at' => now(),
            'last_visitor_message_at' => now(),
        ]);

        $starter = $this->formatter->starter($conversation, $body);

        try {
            $ref = $this->slack->postMessage((string) config('support-chat.slack.channel'), $starter['text'], $starter['blocks'], as: $starter['as']);
        } catch (SlackException $exception) {
            Log::warning('Support chat: could not start the Slack thread', [
                'error' => $exception->error,
                'conversation' => $conversation->public_id,
            ]);

            if ($exception->isSetupProblem()) {
                report($exception);
            }

            throw $exception;
        }

        return DB::transaction(function () use ($conversation, $ref, $body): Message {
            $conversation->slack_channel = $ref->channel;
            $conversation->slack_thread_ts = $ref->ts;
            $conversation->save();

            $message = $conversation->messages()->create([
                'author' => MessageAuthor::Visitor,
                'body' => $body,
                'slack_ts' => $ref->ts,
            ]);

            return $message->setRelation('conversation', $conversation);
        });
    }
}
