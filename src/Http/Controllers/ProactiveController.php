<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Http\Controllers;

use Deinte\SupportChat\Contracts\ContextProvider;
use Deinte\SupportChat\Http\Requests\ProactiveRequest;
use Deinte\SupportChat\Models\ProactiveState;
use Illuminate\Http\Response;

/** Server-side teaser memory, for identified users only. */
final class ProactiveController
{
    public function __invoke(ProactiveRequest $request, ContextProvider $contexts): Response
    {
        $context = $contexts->resolve($request);

        if ($context->userId === null) {
            return response()->noContent();
        }

        $state = ProactiveState::query()->firstOrNew([
            'user_id' => $context->userId,
            'trigger_key' => (string) $request->input('key'),
        ]);

        match ($request->input('action')) {
            'shown' => $state->fill(['shown_count' => $state->shown_count + 1, 'last_shown_at' => now()]),
            'dismissed' => $state->fill(['dismissed_at' => now()]),
            default => null,
        };

        $state->save();

        return response()->noContent();
    }
}
