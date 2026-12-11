<?php

declare(strict_types=1);

use Deinte\SupportChat\Enums\SlackPresence;
use Deinte\SupportChat\Exceptions\SlackException;
use Deinte\SupportChat\Slack\Requests\Chat\PostMessageRequest;
use Deinte\SupportChat\Slack\Requests\Conversations\JoinConversationRequest;
use Deinte\SupportChat\Slack\Requests\Users\GetUserInfoRequest;
use Deinte\SupportChat\Slack\Requests\Users\GetUserPresenceRequest;
use Saloon\Exceptions\Request\FatalRequestException;
use Saloon\Http\Faking\MockClient;
use Saloon\Http\Faking\MockResponse;
use Saloon\Http\PendingRequest;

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

it('joins the channel and posts again when the bot is not in it', function () {
    $mock = new MockClient([
        MockResponse::make(['ok' => false, 'error' => 'not_in_channel']),
        MockResponse::make(['ok' => true, 'channel' => ['id' => 'C0SUPPORT']]),
        MockResponse::make(['ok' => true, 'channel' => 'C0SUPPORT', 'ts' => '1800000000.000300']),
    ]);

    $ref = scSlackApi($mock)->postMessage('C0SUPPORT', 'Hi');

    expect($ref->ts)->toBe('1800000000.000300');
    $mock->assertSentCount(2, PostMessageRequest::class);
    $mock->assertSent(fn (JoinConversationRequest $request, $response) => $response->getPendingRequest()->getUrl() === 'https://slack.com/api/conversations.join'
        && $response->getPendingRequest()->body()->all() === ['channel' => 'C0SUPPORT']);
});

it('keeps not_in_channel when the bot cannot join the channel itself', function (string $joinError) {
    $mock = new MockClient([
        MockResponse::make(['ok' => false, 'error' => 'not_in_channel']),
        MockResponse::make(['ok' => false, 'error' => $joinError]),
    ]);

    expect(fn () => scSlackApi($mock)->postMessage('C0SUPPORT', 'Hi'))
        ->toThrow(fn (SlackException $exception) => expect($exception->error)->toBe('not_in_channel'));

    $mock->assertSentCount(1, PostMessageRequest::class);
})->with([
    'no channels:join scope' => 'missing_scope',
    'private channel' => 'method_not_supported_for_channel_type',
]);
