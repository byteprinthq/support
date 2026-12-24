<?php

declare(strict_types=1);

namespace Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Pterodactyl\Models\User;
use Support\Models\File;
use Support\Models\Guest;
use Support\Models\Member;
use Support\Models\Message;
use Support\Models\Seen;
use Support\Models\Subject;
use Support\Models\Ticket;
use Support\Models\View;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

/** Everything about one person: to take along, or to make it go away. */
final class Privacy
{
    /** How the names of exports begin while they are being sent. TidyCommand looks for them. */
    public const string EXPORT = 'support-export-';

    /** A zip with the conversations as readable data and the files beside them. */
    public static function export(User $person, bool $notes): BinaryFileResponse
    {
        $path = (string) tempnam(sys_get_temp_dir(), self::EXPORT);
        // It goes after it was sent, and also when the download breaks off half way.
        register_shutdown_function(static fn (): bool => is_file($path) && unlink($path));
        $zip = new ZipArchive;
        if ($path === '' || $zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new Refused('not_exported', 500);
        }
        $all = [];
        foreach (Ticket::query()->where('user_id', $person->id)->whereNull('merged_into')->orderBy('id')->lazyById(50) as $ticket) {
            $messages = [];
            foreach ($ticket->messages()->when(! $notes, fn ($some) => $some->where('inner', false))->with('files')->orderBy('created_at')->orderBy('id')->get() as $message) {
                $messages[] = array_filter([
                    'at' => $message->created_at->toAtomString(), 'kind' => $message->kind, 'side' => $message->side, 'note' => $message->inner ?: null,
                    'from' => $message->side === 'team' && ! $notes && ! Options::get('names') ? null : $message->name,
                    'text' => $message->text, 'data' => ($notes || $message->kind !== 'facts' ? array_diff_key($message->data ?? [], ['ids' => 1]) : Facts::readable($message, $ticket->server, $person)) ?: null,
                    'files' => $message->files->map(function (File $file) use ($zip): string {
                        $inside = "files/{$file->uuid}/{$file->name}";
                        if (Storage::disk('local')->exists($file->place())) {
                            $zip->addFile(Storage::disk('local')->path($file->place()), $inside);
                        }

                        return $inside;
                    })->all() ?: null,
                ], fn ($value): bool => $value !== null);
            }
            $all[] = ['id' => $ticket->uuid, 'subject' => $ticket->subject_name, 'server' => $ticket->server_name, 'state' => $ticket->state, 'opened' => $ticket->created_at?->toAtomString(), 'solved' => $ticket->solved_at?->toAtomString(),
                'answers' => $ticket->answers, 'rating' => $ticket->rating, 'rating_text' => $ticket->rating_text, 'messages' => $messages];
        }
        $elsewhere = Message::query()->where('user_id', $person->id)->where('kind', 'text')->whereHas('ticket', fn ($ticket) => $ticket->where('user_id', '!=', $person->id))->when(! $notes, fn ($some) => $some->where('inner', false))->orderBy('id')
            ->get()->map(fn (Message $message): array => ['at' => $message->created_at->toAtomString(), 'text' => $message->text])->all();
        $zip->addFromString('requests.json', (string) json_encode(['person' => $person->username, 'made' => now()->toAtomString(), 'requests' => $all, 'written_in_requests_of_others' => $elsewhere], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        if (! $zip->close()) {
            throw new Refused('not_exported', 500);
        }

        return response()->download($path, "support-{$person->username}.zip", ['Content-Type' => 'application/zip', 'Cache-Control' => 'private, no-store'])->deleteFileAfterSend();
    }

    /**
     * Their requests go, and their files everywhere. What they wrote in requests of others is replaced by a sentence that something was deleted.
     * Their place in the team, their views and what was given to them go too.
     */
    public static function forget(int $person): int
    {
        $count = 0;
        foreach (Ticket::query()->where('user_id', $person)->lazyById(50) as $ticket) {
            $count += $ticket->merged_into === null ? 1 : 0;
            Desk::delete($ticket);
        }
        $files = File::query()->where('user_id', $person)->get();
        File::query()->whereKey($files->modelKeys())->delete();
        Store::drop($files);
        $wrote = Message::query()->where('user_id', $person);
        $touched = (clone $wrote)->distinct()->pluck('ticket_id');
        (clone $wrote)->where('kind', '!=', 'event')->update(['kind' => 'gone', 'text' => '', 'data' => null]);
        $wrote->update(['user_id' => null, 'name' => null]);
        $touched = $touched->merge(self::unname($person));
        Guest::query()->where('user_id', $person)->delete();
        Seen::query()->where('user_id', $person)->delete();
        Member::query()->where('user_id', $person)->delete();
        View::query()->where('user_id', $person)->delete();
        foreach (Subject::query()->whereJsonContains('team', $person)->get() as $subject) {
            $subject->update(['team' => array_values(array_diff($subject->team, [$person]))]);
        }
        Ticket::query()->where('assigned_id', $person)->update(['assigned_id' => null, 'team_rev' => DB::raw('team_rev + 1')]);
        Ticket::query()->where('access_by', $person)->update(['access_by' => null, 'access_until' => null]);
        // Open pages fetch the conversation again.
        Ticket::query()->whereKey($touched->unique()->all())->update(['rev' => DB::raw('rev + 1')]);

        return $count;
    }

    /** Takes a name out of the lines about who was invited and who was given a request. @return list<int> the requests with such lines */
    private static function unname(int $person): array
    {
        $touched = [];
        foreach (Message::query()->where('kind', 'event')->whereJsonContains('data->ids', $person)->lazyById(100) as $line) {
            $data = $line->data;
            $at = array_search($person, $data['ids'], true);
            unset($data['ids'][$at]);
            $data['ids'] = array_values($data['ids']);
            if (isset($data['to'])) {
                $data['to'] = '';
            } else {
                $names = explode(', ', $data['who'] ?? '');
                unset($names[$at]);
                $data['who'] = implode(', ', $names);
            }
            $line->update(['data' => $data]);
            $touched[] = $line->ticket_id;
        }

        return $touched;
    }

    /** People we still know something of, but whose accounts went without the panel telling us. @return list<int> */
    public static function strays(bool $named): array
    {
        $columns = [[Ticket::class, 'user_id'], [Ticket::class, 'assigned_id'], [Ticket::class, 'access_by'], [Message::class, 'user_id'], [File::class, 'user_id'], [Guest::class, 'user_id'], [Seen::class, 'user_id'], [Member::class, 'user_id'], [View::class, 'user_id']];
        $all = collect($columns)->flatMap(fn (array $one) => $one[0]::query()->whereNotNull($one[1])->whereNotIn($one[1], User::query()->select('id'))->distinct()->pluck($one[1]));
        if (! $named) {
            return $all->unique()->values()->all();
        }
        // Names in lines about invitations. There can be many, so not every time.
        $named = Message::query()->where('kind', 'event')->whereNotNull('data->ids')->toBase()->pluck('data')->flatMap(fn (string $data): array => json_decode($data, true)['ids'] ?? [])->unique();

        return $all->merge($named->diff(User::query()->whereKey($named->all())->pluck('id')))->unique()->values()->all();
    }
}
