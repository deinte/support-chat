<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Jobs;

use Deinte\SupportChat\Actions\CloseConversation;
use Deinte\SupportChat\Actions\ReceiveStaffReply;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Slack\Mrkdwn;
use Deinte\SupportChat\SupportChat;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/** Turns a human reply in a conversation's Slack thread into a staff message. */
final class ProcessSlackEvent implements ShouldQueue
{
    use Queueable;

    /** Subtypes that still are a person writing in the thread. */
    private const ACCEPTED_SUBTYPES = ['file_share', 'thread_broadcast'];

    /**
     * @param  array<string, mixed>  $event  the Events API `event` object
     * @param  array<int, string>  $botUserIds  the bot's own user ids, from `authorizations`
     */
    public function __construct(
        public readonly array $event,
        public readonly array $botUserIds = [],
    ) {
        $this->onQueue(SupportChat::queue());
    }

    public function handle(ReceiveStaffReply $receive, CloseConversation $close): void
    {
        if (! $this->isHumanThreadReply()) {
            return;
        }

        $conversation = Conversation::query()
            ->where('slack_channel', $this->event['channel'])
            ->where('slack_thread_ts', $this->event['thread_ts'])
            ->first();

        if ($conversation === null) {
            return;
        }

        $text = Mrkdwn::toPlainText((string) $this->event['text']);

        if ($text === '') {
            return;
        }

        if ($text === (string) config('support-chat.slack.close_command', '!close')) {
            $close->execute($conversation, confirmInSlack: true);

            return;
        }

        $receive->execute($conversation, $text, (string) $this->event['ts'], (string) $this->event['user']);
    }

    private function isHumanThreadReply(): bool
    {
        $event = $this->event;
        $subtype = $event['subtype'] ?? null;
        $user = $event['user'] ?? null;
        $botUserIds = array_filter([...$this->botUserIds, config('support-chat.slack.bot_user_id')]);

        return ($event['type'] ?? null) === 'message'
            && ($subtype === null || in_array($subtype, self::ACCEPTED_SUBTYPES, true))
            && ! isset($event['bot_id'])
            && is_string($user) && $user !== ''
            && ! in_array($user, $botUserIds, true)
            && is_string($event['channel'] ?? null)
            && is_string($event['thread_ts'] ?? null)
            && is_string($event['ts'] ?? null)
            && $event['ts'] !== $event['thread_ts']
            && is_string($event['text'] ?? null)
            && trim($event['text']) !== '';
    }
}
