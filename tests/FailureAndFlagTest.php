<?php

declare(strict_types=1);

use Deinte\SupportChat\Exceptions\SlackException;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Models\Message;
use Deinte\SupportChat\SupportChat;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

beforeEach(function () {
    Mail::fake();
    [$this->slack, $this->contexts] = supportChat();
});

it('answers 502 and keeps nothing when Slack fails on the first message', function () {
    Log::spy();
    $this->slack->failWith('channel_not_found');

    scSend('Secret question body')
        ->assertStatus(502)
        ->assertExactJson([
            'message' => SupportChat::text('error_slack'),
            'fallback_email' => 'help@example.com',
        ])
        ->assertCookieMissing(SupportChat::COOKIE);

    expect(Conversation::query()->count())->toBe(0)
        ->and(Message::query()->count())->toBe(0);

    Log::shouldHaveReceived('warning')->withArgs(function (string $message, array $context) {
        $logged = $message.json_encode($context);

        return $context['error'] === 'channel_not_found'
            && ! str_contains($logged, 'Secret question body')
            && ! str_contains($logged, 'xoxb-test-token');
    })->once();
});

it('reports a Slack setup problem so it does not go unnoticed', function (string $error) {
    Exceptions::fake();
    $this->slack->failWith($error);

    scSend('Hallo')->assertStatus(502);

    Exceptions::assertReported(fn (SlackException $exception) => $exception->error === $error);
})->with(['not_in_channel', 'channel_not_found', 'invalid_auth', 'token_revoked']);

it('only logs a passing Slack hiccup', function (string $error) {
    Exceptions::fake();
    $this->slack->failWith($error);

    scSend('Hallo')->assertStatus(502);

    Exceptions::assertNothingReported();
})->with(['ratelimited', 'timeout', 'http_503']);

it('answers 502 and keeps nothing when Slack fails on a later message', function () {
    $conversation = scStart();
    $this->slack->failWith('ratelimited');

    scSend('Second', cookie: $conversation->visitor_token)->assertStatus(502)->assertJsonStructure(['message', 'fallback_email']);

    expect($conversation->messages()->count())->toBe(1);

    $this->slack->recover();
    scSend('Second', cookie: $conversation->visitor_token)->assertCreated();
});

it('answers 404 on every route when the feature is off', function (string $method, string $name, array $parameters = []) {
    config(['support-chat.enabled' => false]);

    $this->json($method, scUrl($name, $parameters))->assertNotFound();
})->with([
    ['GET', 'conversation'],
    ['POST', 'messages.store'],
    ['POST', 'read'],
    ['POST', 'email'],
    ['POST', 'proactive'],
    ['GET', 'continue', ['conversation' => '01J0000000000000000000000']],
    ['GET', 'asset', ['file' => 'widget.0123456789abcdef.js']],
    ['POST', 'slack.events'],
    ['POST', 'inbound.email'],
]);

it('answers 404 when Slack is half configured', function (string $key) {
    config(["support-chat.slack.{$key}" => null]);

    $this->getJson(scUrl('conversation'))->assertNotFound();
})->with(['bot_token', 'signing_secret', 'channel']);

it('refuses even a valid signed continue link when the feature is off', function () {
    $conversation = scStart();
    $link = URL::temporarySignedRoute('support-chat.continue', now()->addDay(), ['conversation' => $conversation->public_id]);

    config(['support-chat.enabled' => false]);

    $this->get($link)->assertNotFound();
});

it('renders an empty widget component when the feature is off', function () {
    config(['support-chat.enabled' => false]);

    expect(trim(Blade::render('<x-support-chat::widget />')))->toBe('');
});
