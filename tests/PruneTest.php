<?php

declare(strict_types=1);

use Deinte\SupportChat\Enums\ConversationStatus;
use Deinte\SupportChat\Enums\MessageAuthor;
use Deinte\SupportChat\Models\Conversation;
use Deinte\SupportChat\Models\Message;
use Illuminate\Console\Scheduling\Schedule;

require_once __DIR__.'/helpers.php';

beforeEach(function () {
    supportChat();
    config(['support-chat.retention.days' => 365, 'support-chat.retention.auto_close_days' => 30]);
    $this->freezeSecond();
});

function scConversationIdle(int $days, ConversationStatus $status = ConversationStatus::Open): Conversation
{
    $at = now()->subDays($days);

    $conversation = Conversation::query()->forceCreate([
        'status' => $status,
        'last_visitor_message_at' => $at,
        'last_seen_at' => now(),
        'created_at' => $at,
        'updated_at' => $at,
    ]);
    $conversation->messages()->forceCreate(['author' => MessageAuthor::Visitor, 'body' => 'x', 'created_at' => $at, 'updated_at' => $at]);

    return $conversation;
}

it('deletes conversations past retention with their messages, and closes idle ones', function () {
    $expired = scConversationIdle(366, ConversationStatus::Closed);
    $kept = scConversationIdle(364, ConversationStatus::Closed);
    $idle = scConversationIdle(31);
    $recent = scConversationIdle(29);

    // A recent staff reply keeps an old conversation alive.
    $answered = scConversationIdle(400);
    $answered->update(['last_staff_message_at' => now()->subDays(2)]);

    $this->artisan('support-chat:prune')->assertSuccessful();

    expect(Conversation::query()->find($expired->id))->toBeNull()
        ->and(Message::query()->where('conversation_id', $expired->id)->exists())->toBeFalse()
        ->and($kept->fresh())->not->toBeNull()
        ->and($idle->fresh()->status)->toBe(ConversationStatus::Closed)
        ->and($idle->fresh()->closed_at)->not->toBeNull()
        ->and($recent->fresh()->status)->toBe(ConversationStatus::Open)
        ->and($answered->fresh()->status)->toBe(ConversationStatus::Open);
});

it('schedules the prune command daily, running only while active', function () {
    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event) => str_contains((string) $event->command, 'support-chat:prune'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('0 0 * * *')
        ->and($events->first()->filtersPass(app()))->toBeTrue();

    config(['support-chat.enabled' => false]);
    expect($events->first()->filtersPass(app()))->toBeFalse();
});
