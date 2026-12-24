<?php

declare(strict_types=1);

namespace Support;

use Illuminate\Support\Collection;
use Pterodactyl\Models\User;
use Support\Models\Member;

/** Who may do what in the team. Administrators may do everything; others only what the owner's list says. Everybody in the list may read. */
final class Team
{
    /** @var array<int, array{answer: bool, assign: bool, manage: bool}|null> */
    private array $known = [];

    /** @return array{answer: bool, assign: bool, manage: bool}|null */
    public function rights(User $user): ?array
    {
        return $this->known[$user->id] ??= $user->root_admin
            ? ['answer' => true, 'assign' => true, 'manage' => true]
            : Member::query()->where('user_id', $user->id)->first()?->only(['answer', 'assign', 'manage']);
    }

    public function may(User $user, ?string $right = null): bool
    {
        $rights = $this->rights($user);

        return $rights !== null && ($right === null || $rights[$right]);
    }

    public function need(User $user, ?string $right = null): void
    {
        // Whoever is not in the team does not even learn that there is something here.
        if (! $this->may($user)) {
            throw new Refused('gone', 404);
        }
        if (! $this->may($user, $right)) {
            throw new Refused("no_$right", 403);
        }
    }

    /** @return Collection<int, User> administrators and members, by name */
    public static function people(): Collection
    {
        return User::query()->where('root_admin', true)->orWhereIn('id', Member::query()->select('user_id'))->orderBy('username')->get();
    }

    /** @return Collection<int, User> who can be given a request: they have to be able to answer it */
    public static function answering(): Collection
    {
        return User::query()->where('root_admin', true)->orWhereIn('id', Member::query()->where('answer', true)->select('user_id'))->orderBy('username')->get();
    }
}
