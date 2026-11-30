<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Actions;

use Deinte\SupportChat\Contracts\SlackClient;
use Deinte\SupportChat\Enums\ConversationStatus;
use Deinte\SupportChat\Events\ConversationUpdated;
use Deinte\SupportChat\Exceptions\SlackException;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Slack\ThreadFormatter;
use Deinte\SupportChat\SupportChat;
use Illuminate\Support\Facades\Log;

final class CloseConversation
{
    public function __construct(
        private readonly SlackClient $slack,
        private readonly ThreadFormatter $formatter,
    ) {}

    /** @param  bool  $confirmInSlack  post a short confirmation into the thread (best effort) */
    public function execute(Conversation $conversation, bool $confirmInSlack = false): void
    {
        if ($conversation->isClosed()) {
            return;
        }

        $conversation->update(['status' => ConversationStatus::Closed, 'closed_at' => now()]);

        if (config('support-chat.broadcast.enabled')) {
            broadcast(new ConversationUpdated($conversation->public_id));
        }

        if (! $confirmInSlack || $conversation->slack_thread_ts === null) {
            return;
        }

        $notice = $this->formatter->notice(SupportChat::text('slack_closed'));

        try {
            $this->slack->postMessage((string) $conversation->slack_channel, $notice['text'], $notice['blocks'], $conversation->slack_thread_ts);
        } catch (SlackException $exception) {
            Log::info('Support chat: could not confirm the close in Slack', [
                'error' => $exception->error,
                'conversation' => $conversation->public_id,
            ]);
        }
    }
}
