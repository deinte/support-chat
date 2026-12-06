<?php

declare(strict_types=1);

use Deinte\SupportChat\Actions\SendStaffReply;
use Deinte\SupportChat\Enums\ConversationStatus;
use Deinte\SupportChat\Jobs\SendReplyFallback;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Mail::fake();
    Queue::fake([SendReplyFallback::class]);
    [$this->slack] = supportChat();
});

it('mirrors a reply written in the host into the Slack thread and delivers it like a Slack reply', function () {
    $conversation = scStart();

    $message = app(SendStaffReply::class)->execute($conversation, "  Hi there\n", 'Sam', 'https://example.com/sam.png');

    $this->slack->assertRepliedInThread($conversation->slack_thread_ts);

    expect($message)
        ->body->toBe('Hi there')
        ->author_name->toBe('Sam')
        ->author_avatar->toBe('https://example.com/sam.png')
        ->slack_ts->not->toBeNull()
        ->and($conversation->fresh()->status)->toBe(ConversationStatus::Waiting);

    Queue::assertPushed(SendReplyFallback::class);
});

it('still delivers the reply when Slack is down, without a ts', function () {
    $conversation = scStart();
    $this->slack->failWith('channel_not_found');

    $message = app(SendStaffReply::class)->execute($conversation, 'Hi there', 'Sam');

    expect($message->slack_ts)->toBeNull()
        ->and($conversation->messages()->where('author', 'staff')->count())->toBe(1);
});

it('refuses an empty reply', function () {
    app(SendStaffReply::class)->execute(scStart(), "  \n ", 'Sam');
})->throws(InvalidArgumentException::class);
