<?php

declare(strict_types=1);

namespace Support;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Pterodactyl\Models\User;
use Pterodactyl\Services\Extensions\ExtensionRepository;
use Pterodactyl\Services\Extensions\ExtensionSettings;
use Support\Models\Member;
use Support\Models\Message;
use Support\Models\Seen;
use Support\Models\Ticket;

/**
 * Tells people about a message, a moment later: whoever has the conversation open and has read it needs nothing.
 * Through Zrzur Bot when it is there and takes it, otherwise by e-mail. Notes of the team never come in here.
 */
final class Tell implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public int $message) {}

    public static function later(Message $message): void
    {
        self::dispatch($message->id)->delay(now()->addSeconds(45))->afterCommit();
    }

    public function handle(): void
    {
        $message = Message::query()->with('ticket.user', 'ticket.server', 'ticket.subject')->find($this->message);
        $ticket = $message?->ticket;
        if ($message === null || $ticket?->user === null || $message->inner || $message->kind === 'gone') {
            return;
        }
        $options = Options::all(fresh: true);
        $toTeam = $message->side === 'person';
        $first = $toTeam && ! $ticket->messages()->where('kind', 'text')->where('side', 'person')->where('id', '<', $message->id)->exists();
        $kind = match (true) {
            $first => 'new', $toTeam => 'reply', $message->kind === 'event' => $message->text === 'quiet' ? 'quiet' : 'solved', default => 'answer'
        };
        if ($toTeam) {
            // Into the channel the administrator chose. Never what was written there, only that something was.
            Zrzur::event($first ? 'ticket_new' : 'ticket_message', $ticket->server, ['who' => (string) $message->name, 'title' => $ticket->title], self::address($ticket, true));
        }
        foreach ($toTeam ? self::team($ticket) : self::people($ticket) as $user) {
            if ($user->id === $message->user_id || $this->hasRead($user, $message) || ($toTeam && ! self::listens($user))) {
                continue;
            }
            $who = fn (string $language): string => $toTeam ? (string) $message->name : ($options['names'] && $message->name !== null ? $message->name : Words::say('mail.team', [], $language));
            self::send($user, $ticket, $kind, $toTeam, $who, $message->kind === 'text' ? Str::limit($message->text, 4000) : '', $options);
        }
    }

    /** Somebody was given a request by somebody else. Only through Zrzur: there never was a letter about it. */
    public static function assigned(Ticket $ticket, User $to, User $by): void
    {
        rescue(fn () => Zrzur::person($to, 'ticket_assigned', ['who' => $by->username, 'title' => $ticket->title], self::address($ticket, true), self::buttons($ticket, $to, true, false)));
    }

    /** It waits longer than the team wanted. */
    public static function late(Ticket $ticket): void
    {
        $options = Options::all(fresh: true);
        Zrzur::event('ticket_late', $ticket->server, ['title' => $ticket->title], self::address($ticket, true));
        foreach (self::team($ticket)->filter(self::listens(...)) as $user) {
            self::send($user, $ticket, 'late', true, fn (): string => (string) $ticket->user?->username, '', $options);
        }
    }

    /** We wait for the person, and soon the request counts as solved. */
    public static function remind(Ticket $ticket, int $days): void
    {
        $options = Options::all(fresh: true);
        if ($ticket->user !== null) {
            self::send($ticket->user, $ticket, 'waiting', false, fn (string $language): string => Words::say('mail.team', [], $language), '', ['silent_days' => $days] + $options);
        }
    }

    /**
     * @param  callable(string): string  $who
     * @param  array<string, mixed>  $options
     */
    private static function send(User $user, Ticket $ticket, string $kind, bool $toTeam, callable $who, string $said, array $options): void
    {
        $language = Words::of($user);
        $url = self::address($ticket, $toTeam);
        $names = ['said' => self::begins($ticket, $said, $language), 'who' => $who($language), 'title' => $ticket->title, 'server' => $ticket->server_name ?? '-', 'days' => $options['silent_days']];
        $about = ['new' => 'ticket_for_team', 'reply' => 'ticket_for_team_more', 'late' => 'ticket_team_late', 'answer' => 'ticket_answered', 'waiting' => 'ticket_waiting'][$kind] ?? 'ticket_solved';
        if (Zrzur::person($user, $about, array_intersect_key($names, ['who' => 1, 'title' => 1, 'days' => 1, 'said' => 1]), $url, self::buttons($ticket, $user, $toTeam, $kind === 'solved' || $kind === 'quiet'))) {
            return;
        }
        if ($options[$toTeam ? 'mail_team' : 'mail'] && self::wants($user, $toTeam)) {
            unset($names['said']);
            $user->notify(new Letter($kind, $language, $names, $options['mail_title'], $said, $url));
        }
    }

    /** How the message begins, for the private chat: without passwords, keys and addresses, as in the facts of a server. */
    private static function begins(Ticket $ticket, string $said, string $language): string
    {
        $said = rescue(fn (): string => (new Cleaner($ticket->server === null ? [] : Cleaner::secrets($ticket->server)))->clean($said), '');

        // Zrzur Bot takes 500 characters.
        return $said === '' ? Words::say('zrzur.see_page', [], $language) : Str::limit($said, 480, '…');
    }

    /** @return list<array<string, mixed>> what this person can do from the message itself. ZrzurActions asks for the rights again. */
    private static function buttons(Ticket $ticket, User $user, bool $toTeam, bool $solved): array
    {
        $team = new Team;
        $ends = $toTeam ? $team->may($user, 'answer') : $ticket->user_id === $user->id;
        if ($solved) {
            return $ends ? [['label' => 'open', 'action' => 'open', 'data' => $ticket->uuid]] : [];
        }

        return array_values(array_filter([
            ! $toTeam || $ends ? ['label' => 'answer', 'action' => 'answer', 'data' => $ticket->uuid, 'style' => 'Primary', 'text' => true] : null,
            $toTeam && $ticket->assigned_id === null && $ends && $team->may($user, 'assign') ? ['label' => 'take', 'action' => 'take', 'data' => $ticket->uuid] : null,
            $ends ? ['label' => 'solve', 'action' => 'solve', 'data' => $ticket->uuid, 'style' => 'Success', 'sure' => true] : null,
        ]));
    }

    private static function address(Ticket $ticket, bool $toTeam): string
    {
        return url(($toTeam ? '/account/support-inbox/' : '/account/support/').$ticket->uuid);
    }

    /** Whether Zrzur Bot is there, so that pages can offer it. */
    public static function zrzur(): bool
    {
        return rescue(fn (): bool => class_exists(\ZrzurBot\Hand::class) && app(ExtensionRepository::class)->enabled()->has('zrzurbot'), false, false);
    }

    /** Whether this person wants such letters. Nobody asked them yet: yes for people, and for the team as told in team(). */
    public static function wants(User $user, bool $team): bool
    {
        return (new ExtensionSettings('support'))->forUser($user)->get($team ? 'mail_team' : 'mail', null) ?? (! $team || self::byDefault($user));
    }

    /** Whether somebody of the team hears of requests at all. Switching letters off does not switch Zrzur off: that is chosen there. */
    private static function listens(User $user): bool
    {
        return (new ExtensionSettings('support'))->forUser($user)->get('mail_team', null) !== null || self::byDefault($user);
    }

    /** Members get letters. An administrator only as long as there is nobody else, or after switching them on. */
    private static function byDefault(User $user): bool
    {
        return Member::query()->where('user_id', $user->id)->exists() || ! Member::query()->where('answer', true)->exists();
    }

    /** @return Collection<int, User> */
    private static function team(Ticket $ticket): Collection
    {
        $all = Team::people();
        if ($all->contains('id', $ticket->assigned_id)) {
            // Somebody has it in hand: only they hear of it, as long as they are still in the team.
            return $all->where('id', $ticket->assigned_id);
        }
        $chosen = $all->whereIn('id', $ticket->subject->team ?? []);

        return $chosen->isEmpty() ? $all : $chosen;
    }

    /** @return Collection<int, User> */
    private static function people(Ticket $ticket): Collection
    {
        return collect([$ticket->user])->merge($ticket->guests()->with('user')->get()->pluck('user')->filter(fn (?User $guest): bool => $guest !== null && Person::isGuest($guest, $ticket)));
    }

    private function hasRead(User $user, Message $message): bool
    {
        return Seen::query()->where(['ticket_id' => $message->ticket_id, 'user_id' => $user->id])->where('message_id', '>=', $message->id)->exists();
    }
}
