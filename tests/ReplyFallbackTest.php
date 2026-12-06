<?php

declare(strict_types=1);

use Deinte\SupportChat\Actions\ReceiveStaffReply;
use Deinte\SupportChat\Contracts\ReplyNotifier;
use Deinte\SupportChat\Enums\ReplyMode;
use Deinte\SupportChat\Jobs\SendReplyFallback;
use Deinte\SupportChat\Mail\StaffReplyMail;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\SupportChat;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Mail::fake();
    [$this->slack] = supportChat();
    config([
        'support-chat.live.reply_window_seconds' => 300,
        'support-chat.live.presence_seconds' => 45,
        'support-chat.fallback.delay_seconds' => 60,
        'support-chat.fallback.live_unread_seconds' => 600,
    ]);
    $this->freezeSecond();
});

/** A conversation whose visitor wrote $wroteAgo seconds ago and polled $seenAgo seconds ago. */
function scConversationAt(int $wroteAgo, int $seenAgo, ?string $email = 'visitor@example.com'): Conversation
{
    $conversation = scStart();
    $conversation->forceFill([
        'email' => $email,
        'last_visitor_message_at' => now()->subSeconds($wroteAgo),
        'last_seen_at' => now()->subSeconds($seenAgo),
    ])->save();

    return $conversation;
}

it('decides live or async on both sides of each boundary', function (int $wroteAgo, int $seenAgo, ReplyMode $mode) {
    $conversation = scConversationAt($wroteAgo, $seenAgo);

    expect(app(ReceiveStaffReply::class)->mode($conversation, now()))->toBe($mode);
})->with([
    'just written, just seen' => [10, 5, ReplyMode::Live],
    'window edge 300s' => [300, 5, ReplyMode::Live],
    'window passed 301s' => [301, 5, ReplyMode::Async],
    'presence edge 45s' => [10, 45, ReplyMode::Live],
    'gone 46s' => [10, 46, ReplyMode::Async],
]);

it('queues the check with the async delay, or after one missed heartbeat for a live reply', function (int $wroteAgo, int $seenAgo, int $delay) {
    $conversation = scConversationAt($wroteAgo, $seenAgo);
    Queue::fake([SendReplyFallback::class]);

    scSlackEvent(scThreadReply($conversation, 'Answer'))->assertOk();

    Queue::assertPushed(SendReplyFallback::class, fn (SendReplyFallback $job) => $job->conversationId === $conversation->id && $job->delay === $delay);
})->with([
    'live' => [10, 5, 45],
    'async' => [400, 5, 60],
]);

/** A staff reply stored $ago seconds ago, without queueing anything. */
function scStaffReplyAgo(Conversation $conversation, int $ago, string $body = 'Answer'): void
{
    $conversation->messages()->create(['author' => 'staff', 'body' => $body, 'slack_ts' => (string) microtime(true)])
        ->forceFill(['created_at' => now()->subSeconds($ago)])->save();
}

it('checks again later while the visitor is still on the site', function () {
    $conversation = scConversationAt(30, 10);
    scStaffReplyAgo($conversation, 45);
    Queue::fake([SendReplyFallback::class]);

    (new SendReplyFallback($conversation->id))->handle(app(ReplyNotifier::class));

    Mail::assertNothingSent();
    Queue::assertPushed(SendReplyFallback::class, fn (SendReplyFallback $job) => $job->conversationId === $conversation->id && $job->delay === 45);
});

it('mails as soon as the visitor has missed a heartbeat', function () {
    $conversation = scConversationAt(30, 46);
    scStaffReplyAgo($conversation, 45);

    (new SendReplyFallback($conversation->id))->handle(app(ReplyNotifier::class));

    Mail::assertSent(StaffReplyMail::class);
});

it('mails anyway once the oldest unread reply waited live_unread_seconds, even while the visitor stays', function () {
    $conversation = scConversationAt(700, 5);
    scStaffReplyAgo($conversation, 600);
    Queue::fake([SendReplyFallback::class]);

    (new SendReplyFallback($conversation->id))->handle(app(ReplyNotifier::class));

    Mail::assertSent(StaffReplyMail::class);
    Queue::assertNotPushed(SendReplyFallback::class);
});

it('never mails while the visitor stays when live_unread_seconds is null, but does once they leave', function () {
    config(['support-chat.fallback.live_unread_seconds' => null]);
    $conversation = scConversationAt(4000, 5);
    scStaffReplyAgo($conversation, 3600);
    Queue::fake([SendReplyFallback::class]);

    (new SendReplyFallback($conversation->id))->handle(app(ReplyNotifier::class));
    Mail::assertNothingSent();

    $this->travel(46)->seconds();
    (new SendReplyFallback($conversation->id))->handle(app(ReplyNotifier::class));
    Mail::assertSent(StaffReplyMail::class);
});

it('sends no mail for a live reply the visitor read in the widget', function () {
    $conversation = scConversationAt(10, 5);
    Queue::fake([SendReplyFallback::class]);

    scSlackEvent(scThreadReply($conversation, 'Live answer'));

    $this->travel(2)->seconds();
    $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)->postJson(scUrl('read'))->assertNoContent();

    $this->travel(600)->seconds();
    (new SendReplyFallback($conversation->id))->handle(app(ReplyNotifier::class));

    Mail::assertNothingSent();
});

it('mails an async reply to a visitor who has left', function () {
    $conversation = scConversationAt(400, 300);

    scSlackEvent(scThreadReply($conversation, 'Sorry for the wait'));

    Mail::assertSent(StaffReplyMail::class, function (StaffReplyMail $mail) use ($conversation) {
        return $mail->hasTo('visitor@example.com')
            && $mail->messages->pluck('body')->all() === ['Sorry for the wait']
            && str_contains($mail->continueUrl, '/support-chat/continue/'.$conversation->public_id)
            && str_contains($mail->continueUrl, 'signature=');
    });

    expect($conversation->messages()->where('author', 'staff')->sole()->notified_at)->not->toBeNull();
});

it('mails a reply inside the window when the visitor is gone', function () {
    $conversation = scConversationAt(30, 120);

    scSlackEvent(scThreadReply($conversation, 'Still there?'));

    Mail::assertSent(StaffReplyMail::class);
});

it('collects several quick staff replies into one mail and never mails a message twice', function () {
    $conversation = scConversationAt(400, 300);
    Queue::fake([SendReplyFallback::class]);

    scSlackEvent(scThreadReply($conversation, 'First'));
    scSlackEvent(scThreadReply($conversation, 'Second'));

    $notifier = app(ReplyNotifier::class);
    (new SendReplyFallback($conversation->id))->handle($notifier);
    (new SendReplyFallback($conversation->id))->handle($notifier);

    Mail::assertSentCount(1);
    Mail::assertSent(StaffReplyMail::class, fn (StaffReplyMail $mail) => $mail->messages->pluck('body')->all() === ['First', 'Second']);
});

it('skips the fallback without an email address', function () {
    $conversation = scConversationAt(400, 300, email: null);

    scSlackEvent(scThreadReply($conversation, 'Nobody to mail'));

    Mail::assertNothingSent();
    expect($conversation->messages()->where('author', 'staff')->sole()->notified_at)->toBeNull();
});

it('renders the fallback mail with the reply and the continue link, html and text', function () {
    Mail::fake();
    $conversation = scConversationAt(400, 300);
    $conversation->update(['name' => 'Robin']);
    // Slack escapes <, > and & in event text.
    scSlackEvent(scThreadReply($conversation, 'Here is &lt;your&gt; answer'));

    Mail::assertSent(StaffReplyMail::class, function (StaffReplyMail $mail) {
        $mail->assertSeeInHtml('Robin')
            ->assertSeeInHtml('Here is &lt;your&gt; answer', false)
            ->assertSeeInHtml($mail->continueUrl)
            ->assertSeeInText('Here is <your> answer')
            ->assertSeeInText($mail->continueUrl);

        return true;
    });
});
