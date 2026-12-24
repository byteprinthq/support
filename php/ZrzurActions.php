<?php

declare(strict_types=1);

namespace Support;

use Illuminate\Support\Str;
use Pterodactyl\Models\User;
use Support\Models\Ticket;

/** Buttons under messages in Zrzur. Each press asks for the rights of the person anew, as if they stood on the page. */
final class ZrzurActions
{
    /** @param string|null $text what the person typed into the form of an "answer" button, as they typed it */
    public static function zrzur(User $user, string $action, string $data, string $language, ?string $text = null): string
    {
        try {
            return Words::say('zrzur.done_'.self::run($user, $action, Str::isUuid($data) ? $data : '', $text), [], $language);
        } catch (Refused $no) {
            return Words::say("ui.why.{$no->reason}", $no->names, $language);
        }
    }

    private static function run(User $user, string $action, string $uuid, ?string $text): string
    {
        $team = new Team;
        // The person who asked comes first: an administrator can ask for help too.
        $mine = Person::tickets($user)->where('uuid', $uuid)->first();
        $ticket = $mine ?? ($team->may($user) ? Ticket::query()->where('uuid', $uuid)->first() : null);
        if ($ticket === null || ! in_array($action, ['solve', 'open', 'take', 'answer'], true)) {
            throw new Refused('gone', 404);
        }
        if ($ticket->merged_into !== null) {
            // Merged into another one since the message was sent. The button goes on there.
            $all = $mine !== null ? Person::tickets($user) : Ticket::query();
            $ticket = $all->whereKey($ticket->merged_into)->first() ?? throw new Refused('gone', 404);
            $mine = $mine === null ? null : $ticket;
        }
        if ($action === 'take') {
            $team->need($user, 'assign');
            if (! Team::answering()->contains('id', $user->id)) {
                throw new Refused('member_wrong');
            }
            $has = $ticket->assigned;
            if ($has !== null && $has->id !== $user->id) {
                throw new Refused('taken', 409, ['name' => $has->username]);
            }
            Desk::assign($ticket, $user, $user);

            return 'take';
        }
        if ($action === 'answer') {
            $text = Coming::plain((string) $text);
            if ($text === '') {
                throw new Refused('text_missing');
            }
            if (mb_strlen($text) > Coming::LONGEST) {
                throw new Refused('text_long', names: ['count' => Coming::LONGEST]);
            }
            // The same limit against floods as on the page.
            $mine !== null ? Person::mayWrite($user) : $team->need($user, 'answer');
            // Never a note: what is typed in a chat goes to the person, and only that.
            Desk::write($ticket, $user, $mine !== null ? 'person' : 'team', $text, through: 'zrzur');

            return 'answer';
        }
        $own = $mine !== null && $mine->user_id === $user->id;
        if (! $own) {
            // Somebody invited to a request can read and write in it, but not end it.
            $mine !== null && ! $team->may($user) ? throw new Refused('not_yours', 403) : $team->need($user, 'answer');
        }
        $action === 'solve' ? Desk::solve($ticket, $user, $own ? 'person' : 'team') : Desk::reopen($ticket, $user, $own ? 'person' : 'team');

        return $action;
    }
}
