<?php

declare(strict_types=1);

use Deinte\SupportChat\Data\VisitorContext;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\SupportChat;
use Deinte\SupportChat\Testing\FakeContextProvider;
use Deinte\SupportChat\Testing\FakeSlackClient;
use Illuminate\Testing\TestResponse;

/*
| Shared by the package tests. Each test file requires this; nothing here names
| a host class, so the files move unchanged to a Testbench-based suite.
*/

const SC_SIGNING_SECRET = 'test-signing-secret';
const SC_CHANNEL = 'C0SUPPORT';
const SC_BOT_USER = 'U0BOT';

/** Feature on, Slack configured, fakes bound. Returns [slack, context provider]. */
function supportChat(VisitorContext $context = new VisitorContext): array
{
    config([
        'support-chat.enabled' => true,
        'support-chat.slack.bot_token' => 'xoxb-test-token',
        'support-chat.slack.signing_secret' => SC_SIGNING_SECRET,
        'support-chat.slack.channel' => SC_CHANNEL,
        'support-chat.availability.manual' => null,
        'support-chat.availability.hours' => null,
        'support-chat.fallback_email' => 'help@example.com',
    ]);

    // JSON test requests only carry cookies with credentials, like the widget's fetch.
    test()->withCredentials();

    return [FakeSlackClient::install(), FakeContextProvider::install($context)];
}

function scUrl(string $path): string
{
    return 'http://'.config('app.dashboard_host').'/support-chat/'.ltrim($path, '/');
}

/** POST a visitor message as JSON, optionally carrying the visitor cookie. */
function scSend(string $body, array $extra = [], ?string $cookie = null): TestResponse
{
    $test = test();

    if ($cookie !== null) {
        $test->withCookie(SupportChat::COOKIE, $cookie);
    }

    return $test->postJson(scUrl('messages'), ['body' => $body, ...$extra]);
}

/** The Slack signature, computed independently of VerifySlackSignature. */
function scSignature(int $timestamp, string $body, string $secret = SC_SIGNING_SECRET): string
{
    return 'v0='.hash_hmac('sha256', "v0:{$timestamp}:{$body}", $secret);
}

/** POST a raw Events API payload with a valid (or the given) signature. */
function scSlackEvent(array $payload, ?int $timestamp = null, ?string $signature = null, array $headers = []): TestResponse
{
    $body = json_encode($payload, JSON_UNESCAPED_SLASHES);
    $timestamp ??= now()->getTimestamp();

    $server = [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_SLACK_REQUEST_TIMESTAMP' => (string) $timestamp,
        'HTTP_X_SLACK_SIGNATURE' => $signature ?? scSignature($timestamp, $body),
    ];

    foreach ($headers as $name => $value) {
        $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    return test()->call('POST', scUrl('slack/events'), [], [], [], $server, $body);
}

/** An event_callback for a message in a conversation's thread. */
function scThreadReply(Conversation $conversation, string $text, array $event = []): array
{
    static $sequence = 0;
    $sequence++;

    return [
        'type' => 'event_callback',
        'team_id' => 'T0TEAM',
        'authorizations' => [['user_id' => SC_BOT_USER, 'is_bot' => true]],
        'event' => [
            'type' => 'message',
            'channel' => $conversation->slack_channel,
            'user' => 'U0STAFF',
            'text' => $text,
            'ts' => '1800000000.'.str_pad((string) $sequence, 6, '0', STR_PAD_LEFT),
            'thread_ts' => $conversation->slack_thread_ts,
            ...$event,
        ],
    ];
}

/** Start a conversation through the API and return it with the cookie value. */
function scStart(string $body = 'Hello, I have a question'): Conversation
{
    scSend($body)->assertCreated();

    return Conversation::query()->latest('id')->firstOrFail();
}
