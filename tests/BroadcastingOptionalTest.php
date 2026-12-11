<?php

declare(strict_types=1);

use Deinte\SupportChat\Events\ConversationUpdated;
use Deinte\SupportChat\SupportChat;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/*
| Websockets (Reverb, Pusher, Ably) are optional: the widget polls, and the
| mail fallback works from the poll alone. These pin that down.
*/

beforeEach(function () {
    Mail::fake();
    [$this->slack] = supportChat();
});

it('requires no websocket package', function () {
    $composer = json_decode((string) file_get_contents(dirname(__DIR__).'/composer.json'), true, flags: JSON_THROW_ON_ERROR);

    expect(array_keys($composer['require']))->each->not->toMatch('/reverb|pusher|ably|echo|soketi/i');
});

it('broadcasts nothing and needs no broadcaster while broadcasting is off', function () {
    config([
        'support-chat.broadcast.enabled' => false,
        // A broadcaster that does not exist: touching it would throw.
        'broadcasting.default' => 'missing',
    ]);
    Event::fake([ConversationUpdated::class]);
    $conversation = scStart();

    scSlackEvent(scThreadReply($conversation, 'Answer'))->assertOk();

    Event::assertNotDispatched(ConversationUpdated::class);
    expect($conversation->messages()->where('author', 'staff')->sole()->body)->toBe('Answer');
});

it('tells the widget to poll without loading any websocket script', function () {
    config(['support-chat.broadcast.enabled' => false, 'support-chat.broadcast.script' => null]);

    $html = Blade::render('<x-support-chat::widget />');
    preg_match('#data-support-chat-config>(.*?)</script>#s', $html, $m);
    $config = json_decode($m[1], true, flags: JSON_THROW_ON_ERROR);

    expect($config['broadcast'])->toMatchArray(['enabled' => false, 'script' => ''])
        ->and($html)->not->toContain('echo');
});

it('still delivers the reply when broadcasting is on but the broadcaster is down', function () {
    config([
        'support-chat.broadcast.enabled' => true,
        'broadcasting.default' => 'missing',
    ]);
    Log::spy();
    $conversation = scStart();

    scSlackEvent(scThreadReply($conversation, 'Answer'))->assertOk();

    expect($conversation->messages()->where('author', 'staff')->sole()->body)->toBe('Answer');
    Log::shouldHaveReceived('warning')->withArgs(fn (string $message) => str_contains($message, 'could not broadcast'))->once();
});

it('reports a broadcaster that is down once an hour, so error tracking alerts', function () {
    config([
        'support-chat.broadcast.enabled' => true,
        'broadcasting.default' => 'missing',
    ]);
    Exceptions::fake();
    $this->freezeSecond();
    $conversation = scStart();

    scSlackEvent(scThreadReply($conversation, 'First answer'))->assertOk();
    scSlackEvent(scThreadReply($conversation, 'Second answer'))->assertOk();

    Exceptions::assertReportedCount(1);

    $this->travel(SupportChat::BROADCAST_REPORT_SECONDS + 1)->seconds();
    scSlackEvent(scThreadReply($conversation, 'Third answer'))->assertOk();

    Exceptions::assertReportedCount(2);
});
