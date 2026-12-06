<?php

declare(strict_types=1);

use Deinte\SupportChat\Data\VisitorContext;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Slack\HttpSlackClient;
use Deinte\SupportChat\Slack\SlackConnector;
use Deinte\SupportChat\SupportChat;
use Deinte\SupportChat\Testing\FakeContextProvider;
use Deinte\SupportChat\Testing\FakeSlackClient;
use Illuminate\Testing\TestResponse;
use Saloon\Http\Faking\MockClient;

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
    // Start from the package's own config file, not whatever the host published:
    // a host's copy, triggers, theme, domain or contracts must not change results.
    // The env-driven keys are pinned too, so a host .env cannot leak in either.
    config(['support-chat' => require dirname(__DIR__).'/config/support-chat.php']);

    config([
        'support-chat.queue' => null,
        'support-chat.routes.domain' => null,
        'support-chat.slack.timeout' => 5,
        'support-chat.slack.bot_user_id' => null,
        'support-chat.live.reply_window_seconds' => 300,
        'support-chat.live.presence_seconds' => 45,
        'support-chat.fallback.delay_seconds' => 60,
        'support-chat.fallback.reply_to' => null,
        'support-chat.continue.redirect_to' => '/',
        'support-chat.availability.timezone' => 'UTC',
        'support-chat.availability.slack_user_ids' => [],
        'support-chat.broadcast.enabled' => false,
        'support-chat.retention.days' => 365,
        'support-chat.retention.auto_close_days' => 30,
        'support-chat.timing.poll_seconds' => 4,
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

/**
 * Absolute URL of a package route by its name without the `support-chat.` prefix,
 * so the tests follow whatever prefix and domain the routes were registered with.
 */
function scUrl(string $name, array $parameters = []): string
{
    return route('support-chat.'.$name, $parameters);
}

/** POST a visitor message as JSON, optionally carrying the visitor cookie. */
function scSend(string $body, array $extra = [], ?string $cookie = null): TestResponse
{
    $test = test();

    if ($cookie !== null) {
        $test->withCookie(SupportChat::COOKIE, $cookie);
    }

    return $test->postJson(scUrl('messages.store'), ['body' => $body, ...$extra]);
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

    return test()->call('POST', scUrl('slack.events'), [], [], [], $server, $body);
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

/** The real client, talking to a mocked Slack. */
function scSlackApi(MockClient $mock): HttpSlackClient
{
    config(['support-chat.slack.bot_token' => 'xoxb-test-token', 'support-chat.slack.timeout' => 3]);

    $connector = SlackConnector::fromConfig()->withMockClient($mock);
    app()->instance(SlackConnector::class, $connector);

    return app(HttpSlackClient::class);
}
