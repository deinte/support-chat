<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Console;

use Deinte\SupportChat\Enums\ConversationStatus;
use Deinte\SupportChat\Jobs\ShowVisitorPresenceInSlack;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\SupportChat;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Takes the online reaction off the threads of visitors whose widget stopped
 * checking in, and of chats that closed. Scheduled every minute.
 */
final class SweepVisitorPresence extends Command
{
    protected $signature = 'support-chat:presence';

    protected $description = 'Take the online mark off the Slack threads of visitors who left';

    public function handle(): int
    {
        $cutoff = now()->subSeconds(SupportChat::onlineSeconds());
        $left = 0;

        Conversation::query()
            ->whereNotNull('presence_marked_at')
            ->where(fn (Builder $query) => $query
                ->whereNull('last_seen_at')
                ->orWhere('last_seen_at', '<', $cutoff)
                ->orWhere('status', ConversationStatus::Closed->value))
            ->each(function (Conversation $conversation) use (&$left): void {
                ShowVisitorPresenceInSlack::offline($conversation);
                $left++;
            });

        $this->components->info("{$left} visitors left.");

        return self::SUCCESS;
    }
}
