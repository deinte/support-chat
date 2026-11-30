<?php

declare(strict_types=1);

use Deinte\SupportChat\Mail\StaffReplyMail;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\SupportChat;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    Mail::fake();
    [$this->slack, $this->contexts] = supportChat();
    $this->freezeSecond();
});

/** Load the package config with SUPPORT_CHAT_AVAILABLE set to $value (null = unset). */
function scConfigWithAvailable(?string $value): mixed
{
    foreach (['putenv', '_ENV', '_SERVER'] as $store) {
        if ($store === 'putenv') {
            putenv($value === null ? 'SUPPORT_CHAT_AVAILABLE' : "SUPPORT_CHAT_AVAILABLE={$value}");
        } elseif ($value === null) {
            unset($GLOBALS[$store]['SUPPORT_CHAT_AVAILABLE']);
        } else {
            $GLOBALS[$store]['SUPPORT_CHAT_AVAILABLE'] = $value;
        }
    }

    try {
        return (require dirname(__DIR__).'/config/support-chat.php')['availability']['manual'];
    } finally {
        putenv('SUPPORT_CHAT_AVAILABLE');
        unset($_ENV['SUPPORT_CHAT_AVAILABLE'], $_SERVER['SUPPORT_CHAT_AVAILABLE']);
    }
}

it('treats an empty SUPPORT_CHAT_AVAILABLE as automatic, like unset', function (?string $env, ?bool $manual) {
    expect(scConfigWithAvailable($env))->toBe($manual);
})->with([
    'unset' => [null, null],
    'empty' => ['', null],
    'true' => ['true', true],
    'false' => ['false', false],
]);

it('posts an email left later into the Slack thread once', function () {
    $conversation = scStart();
    $thread = $conversation->slack_thread_ts;

    $save = fn (string $email) => $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)
        ->postJson(scUrl('email'), ['email' => $email])->assertOk();

    $save('visitor@example.com');
    $save('VISITOR@example.com');

    $notices = array_filter($this->slack->repliesIn($thread), fn (array $post) => str_contains($post['text'], 'visitor@example.com'));
    expect($notices)->toHaveCount(1);

    $save('other@example.com');
    expect(array_filter($this->slack->repliesIn($thread), fn (array $post) => str_contains($post['text'], 'other@example.com')))->toHaveCount(1);
});

it('posts an email sent with a later message into the thread, but not one sent with the first', function () {
    scSend('Hi', ['email' => 'first@example.com'])->assertCreated();
    $conversation = Conversation::query()->sole();
    expect($this->slack->repliesIn($conversation->slack_thread_ts))->toBe([]);

    scSend('Second', ['email' => 'later@example.com'], $conversation->visitor_token)->assertCreated();

    $texts = array_column($this->slack->repliesIn($conversation->slack_thread_ts), 'text');
    expect($texts)->toHaveCount(2)
        ->and($texts[1])->toContain('later@example.com')
        ->and($conversation->fresh()->email)->toBe('later@example.com');
});

it('still stores the email when the Slack notice fails', function () {
    $conversation = scStart();
    $this->slack->failWith('ratelimited');

    $this->withCookie(SupportChat::COOKIE, $conversation->visitor_token)
        ->postJson(scUrl('email'), ['email' => 'visitor@example.com'])
        ->assertOk()
        ->assertJsonPath('conversation.email_known', true);
});

it('limits new conversations per IP on both sides of the limit, even without a cookie', function () {
    config(['support-chat.limits.conversations_per_hour' => 3, 'support-chat.limits.per_minute' => 100, 'support-chat.limits.per_hour' => 100]);

    foreach (range(1, 3) as $i) {
        scSend("conversation {$i}")->assertCreated();
    }

    scSend('conversation 4')
        ->assertStatus(429)
        ->assertExactJson(['message' => SupportChat::text('error_rate_limited')])
        ->assertHeader('Retry-After');

    expect(Conversation::query()->count())->toBe(3)
        ->and($this->slack->threadStarters())->toHaveCount(3);

    // Messages in an existing conversation are not new conversations.
    scSend('follow-up', cookie: Conversation::query()->first()->visitor_token)->assertCreated();

    $this->travel(3601)->seconds();
    scSend('conversation 4')->assertCreated();
});

it('does not count a conversation that Slack refused', function () {
    config(['support-chat.limits.conversations_per_hour' => 1]);
    $this->slack->failWith();
    scSend('fails')->assertStatus(502);

    $this->slack->recover();
    scSend('works')->assertCreated();
});

it('applies a copy override to the fallback mail body and the expired page', function () {
    config(['support-chat.copy' => ['mail_intro' => 'Override intro from :name', 'expired_title' => 'Override expired']]);
    $conversation = scStart();
    $conversation->forceFill(['email' => 'visitor@example.com', 'last_seen_at' => now()->subHour(), 'last_visitor_message_at' => now()->subHour()])->save();

    scSlackEvent(scThreadReply($conversation, 'Answer'));

    Mail::assertSent(StaffReplyMail::class, function (StaffReplyMail $mail) {
        $mail->assertSeeInHtml('Override intro from')->assertSeeInText('Override intro from');

        return true;
    });

    $this->get(scUrl('continue', ['conversation' => $conversation->public_id]))->assertForbidden()->assertSee('Override expired');
});

it('points the expired page at the chat with the widget opened', function () {
    config(['support-chat.continue.redirect_to' => '/help?tab=faq']);
    $conversation = scStart();
    $expired = URL::temporarySignedRoute('support-chat.continue', now()->subSecond(), ['conversation' => $conversation->public_id]);

    $this->get($expired)->assertForbidden()->assertSee('href="'.e(url('/help?tab=faq&support-chat=open')).'"', false);
});

it('returns a fresh CSRF token with the conversation', function () {
    $this->getJson(scUrl('conversation'))->assertOk()->assertJsonPath('csrf', csrf_token());
    expect(csrf_token())->not->toBe('');
});
