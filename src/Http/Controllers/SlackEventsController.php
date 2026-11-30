<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Http\Controllers;

use Deinte\SupportChat\Jobs\ProcessSlackEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Slack Events API. The signature is already verified by VerifySlackSignature. */
final class SlackEventsController
{
    public function __invoke(Request $request): JsonResponse|Response
    {
        if ($request->input('type') === 'url_verification') {
            return response()->json(['challenge' => (string) $request->input('challenge')]);
        }

        $event = $request->input('event');

        if ($request->input('type') === 'event_callback' && is_array($event)) {
            $botUserIds = collect((array) $request->input('authorizations', []))
                ->filter(fn ($authorization) => is_array($authorization) && ($authorization['is_bot'] ?? false) === true)
                ->pluck('user_id')
                ->filter(fn ($id) => is_string($id) && $id !== '')
                ->values()
                ->all();

            ProcessSlackEvent::dispatch($event, $botUserIds);
        }

        return response('', 200);
    }
}
