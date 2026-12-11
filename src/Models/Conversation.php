<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Models;

use Carbon\CarbonInterface;
use Deinte\SupportChat\Enums\ConversationStatus;
use Deinte\SupportChat\Enums\MessageAuthor;
use Deinte\SupportChat\Jobs\ShowVisitorPresenceInSlack;
use Deinte\SupportChat\SupportChat;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $public_id
 * @property string $visitor_token
 * @property string|null $user_id
 * @property string|null $name
 * @property string|null $email
 * @property ConversationStatus $status
 * @property string|null $slack_channel
 * @property string|null $slack_thread_ts
 * @property array<string, mixed>|null $context
 * @property CarbonInterface|null $last_seen_at
 * @property CarbonInterface|null $presence_marked_at when the online reaction went on the Slack thread
 * @property CarbonInterface|null $visitor_last_read_at
 * @property CarbonInterface|null $last_visitor_message_at
 * @property CarbonInterface|null $last_staff_message_at
 * @property CarbonInterface|null $closed_at
 * @property CarbonInterface $created_at
 * @property CarbonInterface $updated_at
 */
class Conversation extends Model
{
    protected $table = 'support_chat_conversations';

    protected $guarded = [];

    protected $hidden = ['visitor_token'];

    protected static function booted(): void
    {
        static::creating(function (Conversation $conversation): void {
            $conversation->public_id ??= (string) Str::ulid();
            $conversation->visitor_token ??= Str::random(64);
        });

        // Every check-in of the widget lands in last_seen_at: show staff the visitor is here.
        static::saved(function (Conversation $conversation): void {
            if ($conversation->wasRecentlyCreated || $conversation->wasChanged('last_seen_at')) {
                ShowVisitorPresenceInSlack::online($conversation);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'status' => ConversationStatus::class,
            'context' => 'array',
            'last_seen_at' => 'datetime',
            'presence_marked_at' => 'datetime',
            'visitor_last_read_at' => 'datetime',
            'last_visitor_message_at' => 'datetime',
            'last_staff_message_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /** @return HasMany<Message, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /** @return HasOne<Message, $this> */
    public function latestMessage(): HasOne
    {
        return $this->hasOne(Message::class)->latestOfMany('id');
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    public function isClosed(): bool
    {
        return $this->status === ConversationStatus::Closed;
    }

    /** @param  Builder<Conversation>  $query */
    public function scopeNotClosed(Builder $query): void
    {
        $query->where('status', '!=', ConversationStatus::Closed->value);
    }

    /**
     * No message from either side since $cutoff, and created before it.
     *
     * @param  Builder<Conversation>  $query
     */
    public function scopeInactiveSince(Builder $query, CarbonInterface $cutoff): void
    {
        $query->where('created_at', '<', $cutoff)
            ->where(fn (Builder $q) => $q->whereNull('last_visitor_message_at')->orWhere('last_visitor_message_at', '<', $cutoff))
            ->where(fn (Builder $q) => $q->whereNull('last_staff_message_at')->orWhere('last_staff_message_at', '<', $cutoff));
    }

    /** The widget checked in within {@see SupportChat::onlineSeconds()}: the visitor is on the site. */
    public function visitorOnline(): bool
    {
        return $this->last_seen_at !== null
            && $this->last_seen_at->diffInSeconds(now()) <= SupportChat::onlineSeconds();
    }

    /** Record a widget poll without counting it as activity. */
    public function touchSeen(): void
    {
        $this->timestamps = false;
        $this->last_seen_at = now();
        $this->save();
        $this->timestamps = true;
    }

    public function unreadCount(): int
    {
        return $this->messages()
            ->where('author', MessageAuthor::Staff->value)
            ->when($this->visitor_last_read_at, fn (Builder $q, CarbonInterface $readAt) => $q->where('created_at', '>', $readAt))
            ->count();
    }

    /** Time of the oldest visitor message that has no later staff reply. */
    public function awaitingReplySince(): ?CarbonInterface
    {
        if ($this->isClosed()) {
            return null;
        }

        $lastStaffId = $this->messages()->where('author', MessageAuthor::Staff->value)->max('id');

        /** @var Message|null $oldest */
        $oldest = $this->messages()
            ->where('author', MessageAuthor::Visitor->value)
            ->when($lastStaffId, fn (Builder $q, $id) => $q->where('id', '>', $id))
            ->orderBy('id')
            ->first();

        return $oldest?->created_at;
    }

    public function hasUsableEmail(): bool
    {
        return is_string($this->email) && filter_var($this->email, FILTER_VALIDATE_EMAIL) !== false;
    }
}
