<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Actions;

use Deinte\SupportChat\Contracts\SlackClient;
use Deinte\SupportChat\Exceptions\SlackException;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Slack\ThreadFormatter;
use Deinte\SupportChat\SupportChat;
use Illuminate\Support\Facades\Log;

/**
 * Stores the address a visitor leaves after the thread exists and tells staff in
 * the thread (best effort). Saving the same address again changes nothing.
 */
final class RecordVisitorEmail
{
    public function __construct(
        private readonly SlackClient $slack,
        private readonly ThreadFormatter $formatter,
    ) {}

    public function execute(Conversation $conversation, string $email): void
    {
        if (strcasecmp((string) $conversation->email, $email) === 0) {
            return;
        }

        $conversation->update(['email' => $email]);

        if ($conversation->slack_thread_ts === null) {
            return;
        }

        $notice = $this->formatter->notice(SupportChat::text('slack_email', ['email' => $email]));

        try {
            $this->slack->postMessage((string) $conversation->slack_channel, $notice['text'], $notice['blocks'], $conversation->slack_thread_ts);
        } catch (SlackException $exception) {
            Log::info('Support chat: could not post the visitor email to Slack', [
                'error' => $exception->error,
                'conversation' => $conversation->public_id,
            ]);
        }
    }
}
