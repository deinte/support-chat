<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Http\Controllers;

use Deinte\SupportChat\Actions\AppendVisitorMessage;
use Deinte\SupportChat\Actions\RecordVisitorEmail;
use Deinte\SupportChat\Actions\ResolveConversation;
use Deinte\SupportChat\Actions\StartConversation;
use Deinte\SupportChat\Contracts\ContextProvider;
use Deinte\SupportChat\Enums\MessageAuthor;
use Deinte\SupportChat\Exceptions\SlackException;
use Deinte\SupportChat\Http\Payload;
use Deinte\SupportChat\Http\Requests\StoreMessageRequest;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Models\Message;
use Deinte\SupportChat\Support\MessageRateLimiter;
use Deinte\SupportChat\Support\VisitorCookie;
use Deinte\SupportChat\SupportChat;
use Illuminate\Http\JsonResponse;

final class MessageController
{
    public function __invoke(
        StoreMessageRequest $request,
        ContextProvider $contexts,
        ResolveConversation $resolve,
        StartConversation $start,
        AppendVisitorMessage $append,
        RecordVisitorEmail $recordEmail,
        MessageRateLimiter $limiter,
    ): JsonResponse {
        $body = (string) $request->input('body');

        if ($request->honeypotFilled()) {
            return response()->json([
                'conversation' => null,
                'message' => ['id' => 0, 'author' => MessageAuthor::Visitor->value, 'body' => $body, 'created_at' => now()->toIso8601ZuluString()],
            ], 201);
        }

        $context = $contexts->resolve($request, $request->pageUrl());

        if (($retryAfter = $limiter->retryAfter($request, $context)) !== null) {
            return response()->json(['message' => SupportChat::text('error_rate_limited')], 429, ['Retry-After' => (string) $retryAfter]);
        }

        $conversation = $resolve->execute($request, $context);

        $duplicate = $conversation?->messages()
            ->where('author', MessageAuthor::Visitor->value)
            ->where('body', $body)
            ->where('created_at', '>=', now()->subSeconds((int) config('support-chat.limits.duplicate_seconds', 30)))
            ->latest('id')
            ->first();

        if ($duplicate instanceof Message) {
            return response()->json(['conversation' => Payload::conversation($conversation), 'message' => Payload::message($duplicate)]);
        }

        $started = $conversation === null;

        if ($started && ($retryAfter = $limiter->conversationRetryAfter($request)) !== null) {
            return response()->json(['message' => SupportChat::text('error_rate_limited')], 429, ['Retry-After' => (string) $retryAfter]);
        }

        $email = $request->input('email');
        $email = is_string($email) && $email !== '' ? $email : null;

        try {
            if ($conversation === null) {
                $message = $start->execute($context, $body, $email, $request->pageUrl(), $request->userAgent(), $request->getSchemeAndHttpHost());
            } else {
                $viaMailLink = ResolveConversation::viaMailLink($conversation, $context);

                $message = $append->execute($conversation, $body, $viaMailLink);

                // The account's own address stays: a signed-out visitor cannot change it.
                if ($email !== null && $context->email === null && ! $viaMailLink) {
                    $recordEmail->execute($conversation, $email);
                }
            }
        } catch (SlackException) {
            return response()->json([
                'message' => SupportChat::text('error_slack'),
                'fallback_email' => config('support-chat.fallback_email'),
            ], 502);
        }

        /** @var Conversation $conversation */
        $conversation = $message->conversation;

        $limiter->hit($request, $context, $conversation->visitor_token);

        if ($started) {
            $limiter->hitConversation($request);
        }

        $response = response()->json([
            'conversation' => Payload::conversation($conversation),
            'message' => Payload::message($message),
        ], 201);

        if (! $context->identified() && $request->cookie(SupportChat::COOKIE) !== $conversation->visitor_token) {
            $response->withCookie(VisitorCookie::for($conversation));
        }

        return $response;
    }
}
