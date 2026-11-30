<?php

declare(strict_types=1);

namespace Deinte\SupportChat\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * Server-side memory of proactive teasers for identified users.
 *
 * @property int $id
 * @property string $user_id
 * @property string $trigger_key
 * @property int $shown_count
 * @property CarbonInterface|null $last_shown_at
 * @property CarbonInterface|null $dismissed_at
 */
class ProactiveState extends Model
{
    protected $table = 'support_chat_proactive_states';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'shown_count' => 'integer',
            'last_shown_at' => 'datetime',
            'dismissed_at' => 'datetime',
        ];
    }
}
