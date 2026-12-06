<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Models;

use Carbon\CarbonInterface;
use Deinte\SupportChat\Enums\MessageAuthor;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $conversation_id
 * @property MessageAuthor $author
 * @property string $body
 * @property string|null $slack_ts
 * @property string|null $slack_user_id Slack user who wrote a staff reply
 * @property string|null $author_name that user's name when the reply arrived
 * @property string|null $author_avatar that user's profile picture URL when the reply arrived
 * @property CarbonInterface|null $notified_at
 * @property CarbonInterface $created_at
 * @property CarbonInterface $updated_at
 */
class Message extends Model
{
    protected $table = 'support_chat_messages';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'author' => MessageAuthor::class,
            'notified_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Conversation, $this> */
    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }
}
