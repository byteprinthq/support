<?php

declare(strict_types=1);

namespace Support\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;

/** One request for help. "open": the team has the word. "waiting": the person has it. "solved": nobody has to do anything. */
final class Ticket extends Model
{
    public const string OPEN = 'open';

    public const string WAITING = 'waiting';

    public const string SOLVED = 'solved';

    protected $table = 'support_tickets';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['answers' => 'array', 'access_until' => 'immutable_datetime', 'answered_at' => 'immutable_datetime', 'last_at' => 'immutable_datetime', 'solved_at' => 'immutable_datetime', 'later_until' => 'immutable_datetime', 'due_at' => 'immutable_datetime', 'late_at' => 'immutable_datetime', 'reminded_at' => 'immutable_datetime', 'priority' => 'integer'];
    }

    public function isLater(): bool
    {
        return $this->state !== self::SOLVED && ($this->later_until?->isFuture() ?? false);
    }

    public function isLate(): bool
    {
        return $this->state === self::OPEN && ! $this->isLater() && ($this->due_at?->isPast() ?? false);
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function assigned(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_id');
    }

    /** @return BelongsTo<Server, $this> */
    public function server(): BelongsTo
    {
        return $this->belongsTo(Server::class);
    }

    /** @return BelongsTo<Subject, $this> */
    public function subject(): BelongsTo
    {
        return $this->belongsTo(Subject::class);
    }

    /** @return HasMany<Message, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /** @return BelongsToMany<Tag, $this> */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'support_ticket_tags')->orderBy('name');
    }

    /** @return HasMany<Guest, $this> */
    public function guests(): HasMany
    {
        return $this->hasMany(Guest::class);
    }
}
