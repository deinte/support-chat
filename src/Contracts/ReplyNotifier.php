<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Contracts;

use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Models\Message;
use Illuminate\Support\Collection;

interface ReplyNotifier
{
    /** @param  Collection<int, Message>  $messages  unread staff messages, oldest first */
    public function notify(Conversation $conversation, Collection $messages, string $continueUrl): void;
}
