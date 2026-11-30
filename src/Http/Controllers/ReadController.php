<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Http\Controllers;

use Deinte\SupportChat\Actions\ResolveConversation;
use Deinte\SupportChat\Contracts\ContextProvider;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class ReadController
{
    public function __invoke(Request $request, ContextProvider $contexts, ResolveConversation $resolve): Response
    {
        $conversation = $resolve->execute($request, $contexts->resolve($request));

        if ($conversation !== null) {
            $conversation->timestamps = false;
            $conversation->update(['visitor_last_read_at' => now(), 'last_seen_at' => now()]);
        }

        return response()->noContent();
    }
}
