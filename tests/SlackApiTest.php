<?php

declare(strict_types=1);

use Deinte\SupportChat\Enums\SlackPresence;
use Deinte\SupportChat\Exceptions\SlackException;
use Deinte\SupportChat\Slack\HttpSlackClient;
use Deinte\SupportChat\Slack\Requests\Chat\PostMessageRequest;
use Deinte\SupportChat\Slack\Requests\Users\GetUserInfoRequest;
use Deinte\SupportChat\Slack\Requests\Users\GetUserPresenceRequest;
use Deinte\SupportChat\Slack\SlackConnector;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;

/** The real client, talking to a mocked Slack. */
function scSlackApi(MockClient $mock): HttpSlackClient
{
    config(['support-chat.slack.bot_token' => 'xoxb-test-token', 'support-chat.slack.timeout' => 3]);

    $connector = SlackConnector::fromConfig()->withMockClient($mock);
    app()->instance(SlackConnector::class, $connector);

    return app(HttpSlackClient::class);
}

it('posts a message with the bot token, without previews or empty fields, and returns its ts', function () {
    $mock = new MockClient([PostMessageRequest::class => MockResponse::make(['ok' => true, 'channel' => 'C0SUPPORT', 'ts' => '1800000000.000100'])]);

    $ref = scSlackApi($mock)->postMessage('C0SUPPORT', 'Hello', threadTs: null);

    expect($ref->channel)->toBe('C0SUPPORT')->and($ref->ts)->toBe('1800000000.000100');

    $mock->assertSent(function (PostMessageRequest $request, $response) {
        $pending = $response->getPendingRequest();

        return $pending->getUrl() === 'https://slack.com/api/chat.postMessage'
            && $pending->headers()->get('Authorization') === 'Bearer xoxb-test-token'
            && $pending->body()->all() === ['channel' => 'C0SUPPORT', 'text' => 'Hello', 'unfurl_links' => false, 'unfurl_media' => false];
    });
});

it('posts into a thread with blocks', function () {
    $mock = new MockClient([PostMessageRequest::class => MockResponse::make(['ok' => true, 'ts' => '1800000000.000200'])]);
    $blocks = [['type' => 'section', 'text' => ['type' => 'plain_text', 'text' => 'Hi']]];

    $ref = scSlackApi($mock)->postMessage('C0SUPPORT', 'Hi', $blocks, '1800000000.000100');

    expect($ref->channel)->toBe('C0SUPPORT');
    $mock->assertSent(fn (PostMessageRequest $request, $response) => $response->getPendingRequest()->body()->get('thread_ts') === '1800000000.000100'
        && $response->getPendingRequest()->body()->get('blocks') === $blocks);
});

it('applies slack.timeout to connecting and to the whole request', function () {
    $mock = new MockClient([PostMessageRequest::class => MockResponse::make(['ok' => true, 'ts' => '1.2'])]);

    scSlackApi($mock)->postMessage('C0SUPPORT', 'Hi');

    $mock->assertSent(function (PostMessageRequest $request, $response) {
        $config = $response->getPendingRequest()->config()->all();

        return (float) $config['connect_timeout'] === 3.0 && (float) $config['timeout'] === 3.0;
    });
});

it('turns every kind of failure into a SlackException with a code', function (MockResponse $response, string $error) {
    $client = scSlackApi(new MockClient([PostMessageRequest::class => $response]));

    expect(fn () => $client->postMessage('C0SUPPORT', 'Hi'))
        ->toThrow(fn (SlackException $exception) => expect($exception->error)->toBe($error));
})->with([
    'ok false' => [MockResponse::make(['ok' => false, 'error' => 'channel_not_found']), 'channel_not_found'],
    'ok false without code' => [MockResponse::make(['ok' => false]), 'invalid_response'],
    'no ts' => [MockResponse::make(['ok' => true]), 'invalid_response'],
    'not json' => [MockResponse::make('<html>', 200), 'invalid_response'],
    'rate limited' => [MockResponse::make(['ok' => false, 'error' => 'ratelimited'], 429), 'http_429'],
    'server error' => [MockResponse::make('', 500), 'http_500'],
    'unreachable' => [MockResponse::make()->throw(fn (PendingRequest $pending) => new FatalRequestException(new RuntimeException('cURL error 28'), $pending)), 'timeout'],
]);

it('reads presence as active or away', function (mixed $presence, SlackPresence $expected) {
    $mock = new MockClient([GetUserPresenceRequest::class => MockResponse::make(['ok' => true, 'presence' => $presence])]);

    expect(scSlackApi($mock)->presence('U0SAM'))->toBe($expected);
    $mock->assertSent(fn (GetUserPresenceRequest $request) => $request->query()->get('user') === 'U0SAM');
})->with([
    'active' => ['active', SlackPresence::Active],
    'away' => ['away', SlackPresence::Away],
    'unknown' => [null, SlackPresence::Away],
]);

it('reads a name and an https profile picture from users.info', function () {
    $mock = new MockClient([GetUserInfoRequest::class => MockResponse::make(['ok' => true, 'user' => [
        'id' => 'U0SAM',
        'real_name' => 'Samuel Jones',
        'profile' => ['first_name' => ' ', 'real_name' => 'Samuel Jones', 'image_72' => 'http://insecure.example/sam.png', 'image_48' => 'https://avatars.slack-edge.com/sam_48.png'],
    ]])]);

    $user = scSlackApi($mock)->userInfo('U0SAM');

    expect($user->id)->toBe('U0SAM')
        ->and($user->name())->toBe('Samuel Jones')
        ->and($user->avatar)->toBe('https://avatars.slack-edge.com/sam_48.png');
});
