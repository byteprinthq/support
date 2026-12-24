<?php

declare(strict_types=1);

namespace Support;

use Illuminate\Support\Collection;
use Pterodactyl\Models\User;
use Support\Models\Member;
use Support\Models\Subject;

/** Who gets a new request: the people of its subject, and in turn when the owner wants that. */
final class Give
{
    /** @return Collection<int, User> those of a subject who can still answer; everybody when none was chosen or none is left */
    public static function people(?Subject $subject): Collection
    {
        $all = Team::answering();
        $chosen = $all->whereIn('id', $subject->team ?? [])->values();

        return $chosen->isEmpty() ? $all : $chosen;
    }

    /** The next one in turn. Runs inside the change that makes the request, so that two at once do not go to the same person. */
    public static function next(Subject $subject): ?User
    {
        $subject = Subject::query()->lockForUpdate()->find($subject->id);
        if ($subject === null || ! $subject->turn) {
            return null;
        }
        $people = self::people($subject);
        if (($subject->team ?? []) === []) {
            // Administrators only take turns when somebody chose them, or when there is nobody else.
            $members = $people->whereIn('id', Member::query()->pluck('user_id'));
            $people = $members->isEmpty() ? $people : $members;
        }
        $people = $people->sortBy('id')->values();
        $next = $people->first(fn (User $one): bool => $one->id > (int) $subject->last_given) ?? $people->first();
        $subject->update(['last_given' => $next?->id]);

        return $next;
    }
}
