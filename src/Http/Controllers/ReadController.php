<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Http\Controllers;

use Carbon\CarbonInterface;
use Deinte\SupportChat\Actions\ResolveConversation;
use Deinte\SupportChat\Contracts\ContextProvider;
use Deinte\SupportChat\Enums\MessageAuthor;
use Deinte\SupportChat\Enums\ReplyReceipt;
use Deinte\SupportChat\Jobs\MarkRepliesInSlack;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class ReadController
{
    public function __invoke(Request $request, ContextProvider $contexts, ResolveConversation $resolve): Response
    {
        $conversation = $resolve->execute($request, $contexts->resolve($request));

        if ($conversation === null) {
            return response()->noContent();
        }

        $read = $conversation->messages()
            ->where('author', MessageAuthor::Staff->value)
            ->when($conversation->visitor_last_read_at, fn (Builder $q, CarbonInterface $readAt) => $q->where('created_at', '>', $readAt))
            ->pluck('id')
            ->all();

        $conversation->timestamps = false;
        $conversation->update(['visitor_last_read_at' => now(), 'last_seen_at' => now()]);

        MarkRepliesInSlack::dispatchFor($conversation, $read, ReplyReceipt::Seen);

        return response()->noContent();
    }
}
