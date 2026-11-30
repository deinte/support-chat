<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Console;

use Deinte\SupportChat\Enums\ConversationStatus;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Models\Message;
use Deinte\SupportChat\Models\ProactiveState;
use Illuminate\Console\Command;

final class PruneConversations extends Command
{
    protected $signature = 'support-chat:prune';

    protected $description = 'Delete support conversations past retention and close idle ones';

    public function handle(): int
    {
        $deleteBefore = now()->subDays(max(1, (int) config('support-chat.retention.days', 365)));
        $closeBefore = now()->subDays(max(1, (int) config('support-chat.retention.auto_close_days', 30)));

        $deleted = 0;

        Conversation::query()->inactiveSince($deleteBefore)->chunkById(500, function ($conversations) use (&$deleted): void {
            $ids = $conversations->modelKeys();

            Message::query()->whereIn('conversation_id', $ids)->delete();
            $deleted += Conversation::query()->whereKey($ids)->delete();
        });

        $closed = Conversation::query()
            ->notClosed()
            ->inactiveSince($closeBefore)
            ->update(['status' => ConversationStatus::Closed->value, 'closed_at' => now()]);

        ProactiveState::query()->where('updated_at', '<', $deleteBefore)->delete();

        $this->components->info("Deleted {$deleted} and closed {$closed} support conversations.");

        return self::SUCCESS;
    }
}
