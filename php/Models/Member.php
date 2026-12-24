<?php

declare(strict_types=1);

namespace Support\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Pterodactyl\Models\User;

/** Somebody the owner let into the team, without making an administrator of them. */
final class Member extends Model
{
    protected $table = 'support_members';

    protected $guarded = [];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['answer' => 'boolean', 'assign' => 'boolean', 'manage' => 'boolean'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
