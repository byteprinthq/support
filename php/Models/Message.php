<?php

declare(strict_types=1);

namespace Support\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A line of a conversation: what somebody wrote ("text"), what happened ("event") or what a server looked like ("facts"). "inner" is for the team alone. */
final class Message extends Model
{
    public const null UPDATED_AT = null;

    protected $table = 'support_messages';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['inner' => 'boolean', 'data' => 'array', 'created_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Ticket, $this> */
    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }

    /** @return HasMany<File, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(File::class)->orderBy('id');
    }
}
