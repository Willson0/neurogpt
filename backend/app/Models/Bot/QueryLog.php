<?php

namespace App\Models\Bot;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Bot table `query_logs`: one row per request to a model, for the bot's statistics. */
class QueryLog extends Model
{
    protected $table = 'query_logs';

    const UPDATED_AT = 'modified_at';

    protected $guarded = ['id'];

    protected $attributes = ['was_image_deleted' => false];

    /** Exclude copies of mini-app replies written here for the bot's statistics. */
    public static function botChats(): Builder
    {
        return static::query()->where('type', 'text')
            ->whereNotExists(fn ($q) => $q->from('wa_chat_messages')
                ->whereColumn('wa_chat_messages.query_log_id', 'query_logs.id'));
    }

    protected function casts(): array
    {
        return ['token_used' => 'integer', 'was_image_deleted' => 'boolean'];
    }
}
