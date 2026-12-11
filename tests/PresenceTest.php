<?php

declare(strict_types=1);

use Deinte\SupportChat\Actions\CloseConversation;
use Deinte\SupportChat\SupportChat;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

beforeEach(function () {
    Mail::fake();
    [$this->slack, $this->contexts] = supportChat();
    $this->freezeSecond();
});

it('marks the thread while the visitor is on the site', function () {
    $conversation = scStart();

    expect($this->slack->reactionsOn($conversation->slack_thread_ts))->toBe(['large_green_circle'])
        ->and($conversation->fresh()->presence_marked_at)->not->toBeNull()
        ->and($conversation->fresh()->visitorOnline())->toBeTrue();

    // Later check-ins do not react again.
    $this->travel(20)->seconds();
    $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)->getJson(scUrl('conversation'))->assertOk();

    expect($this->slack->reactionsOn($conversation->slack_thread_ts))->toBe(['large_green_circle']);
});

it('takes the mark off once the widget stops checking in, and puts it back when they return', function () {
    $conversation = scStart();

    $this->travel(SupportChat::onlineSeconds())->seconds();
    $this->artisan('support-chat:presence')->assertSuccessful();
    expect($this->slack->reactionsOn($conversation->slack_thread_ts))->toBe(['large_green_circle']);

    $this->travel(1)->seconds();
    $this->artisan('support-chat:presence')->assertSuccessful();

    expect($this->slack->reactionsOn($conversation->slack_thread_ts))->toBe([])
        ->and($conversation->fresh()->presence_marked_at)->toBeNull()
        ->and($conversation->fresh()->visitorOnline())->toBeFalse();

    $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)->getJson(scUrl('conversation'))->assertOk();

    expect($this->slack->reactionsOn($conversation->slack_thread_ts))->toBe(['large_green_circle']);
});

it('takes the mark off when the chat closes', function () {
    $conversation = scStart();

    app(CloseConversation::class)->execute($conversation);

    expect($this->slack->reactionsOn($conversation->slack_thread_ts))->toBe([])
        ->and($conversation->fresh()->presence_marked_at)->toBeNull();
});

it('leaves Slack alone when the presence reaction is switched off', function () {
    config(['support-chat.slack.presence' => null]);

    $conversation = scStart();

    expect($this->slack->reactionsOn($conversation->slack_thread_ts))->toBe([])
        ->and($conversation->fresh()->presence_marked_at)->toBeNull();
});

it('never fails the visitor when Slack refuses the reaction', function () {
    $conversation = scStart();
    $this->slack->failWith('missing_scope');

    $this->travel(SupportChat::onlineSeconds() + 1)->seconds();
    $this->artisan('support-chat:presence')->assertSuccessful();

    expect($conversation->fresh()->presence_marked_at)->toBeNull();
});

it('sweeps every minute', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->command, 'support-chat:presence'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('* * * * *');
});

it('marks the thread only once the new chat is committed', function () {
    $reactionsInside = null;

    $conversation = DB::transaction(function () use (&$reactionsInside) {
        $conversation = scStart();
        $reactionsInside = $this->slack->reactionsOn($conversation->slack_thread_ts);

        return $conversation;
    });

    expect($reactionsInside)->toBe([])
        ->and($this->slack->reactionsOn($conversation->slack_thread_ts))->toBe(['large_green_circle']);
});

it('marks the thread with the default emoji when a published config has no presence key', function () {
    $slack = config('support-chat.slack');
    unset($slack['presence']);
    config(['support-chat.slack' => $slack]);

    $conversation = scStart();

    expect($this->slack->reactionsOn($conversation->slack_thread_ts))->toBe(['large_green_circle']);
});
