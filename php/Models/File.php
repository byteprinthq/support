<?php

declare(strict_types=1);

namespace Support\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

final class File extends Model
{
    public const null UPDATED_AT = null;

    protected $table = 'support_files';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'immutable_datetime', 'size' => 'integer'];
    }

    /** Where the bytes lie. The name a person gave never becomes a part of a path. */
    public function place(): string
    {
        return 'support/'.substr($this->uuid, 0, 2).'/'.$this->uuid;
    }

    /** @return BelongsTo<Message, $this> */
    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }
}
