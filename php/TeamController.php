<?php

declare(strict_types=1);

namespace Support;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\User;
use Support\Models\Reply;
use Support\Models\Subject;
use Support\Models\Tag;
use Support\Models\Ticket;
use Support\Models\View;
use Symfony\Component\HttpFoundation\Response;

/** The side of the team. Every way in here asks first whether the reader belongs to it, and what they may do. */
final class TeamController
{
    public const array STATES = [Ticket::OPEN, Ticket::WAITING, Ticket::SOLVED];

    private const int MOST = 50;

    public function __construct(private readonly Team $team) {}

    public function index(Request $request): JsonResponse
    {
        $user = $this->reader($request);
        $filters = self::filters($request->query());
        $all = $this->filtered($filters, $user);
        $all = match ($filters['sort']) {
            'old' => $all->orderBy('last_at')->orderBy('id'),
            // Urgent ones first, and among the same the one whose time runs out first.
            'urgent' => $all->orderByDesc('priority')->orderByRaw('due_at is null')->orderBy('due_at')->orderBy('last_at')->orderBy('id'),
            default => $all->orderByDesc('last_at')->orderByDesc('id'),
        };
        $found = Show::withNewest(Show::withUnread($all, $user, true))->with('server', 'subject', 'user', 'assigned', 'tags')->paginate(25, ['*'], 'page', max(1, $request->integer('page', 1)));

        return new JsonResponse(['requests' => array_map(fn (Ticket $ticket): array => Show::line($ticket, $user, true), $found->items()), 'page' => $found->currentPage(), 'pages' => $found->lastPage(), 'total' => $found->total(), 'counts' => self::counts()]);
    }

    /** How many there are of each kind, the solved ones apart: nobody has to do anything about them. @return array<string, int> */
    private static function counts(): array
    {
        $row = Ticket::query()->whereNull('merged_into')->where('state', '!=', Ticket::SOLVED)->toBase()
            ->selectRaw("sum(state = 'open' and (later_until is null or later_until <= ?)) as open, sum(state = 'waiting' and (later_until is null or later_until <= ?)) as waiting, sum(later_until > ?) as later, sum(state = 'open' and due_at < ? and (later_until is null or later_until <= ?)) as late, sum(state = 'open' and assigned_id is null and (later_until is null or later_until <= ?)) as nobody", array_fill(0, 6, now()->toDateTimeString()))->first();

        return array_map(intval(...), (array) $row);
    }

    /** What stands beside the list: who can be given a request, ready answers, own views, subjects. */
    public function tools(Request $request): JsonResponse
    {
        $user = $this->reader($request);

        return new JsonResponse([
            'people' => Team::answering()->map(fn (User $one): array => ['id' => $one->id, 'name' => $one->username])->all(),
            'replies' => Reply::query()->orderBy('name')->get(['id', 'name', 'text'])->all(),
            'views' => View::query()->where('user_id', $user->id)->orderBy('name')->get(['id', 'name', 'filters'])->all(),
            'subjects' => Subject::query()->orderBy('place')->orderBy('id')->get()->map(fn (Subject $one): array => ['id' => $one->id, 'name' => Subjects::name($one)])->all(),
            'tags' => Tag::query()->orderBy('name')->get(['id', 'name'])->all(),
            'any' => Ticket::query()->exists(),
        ]);
    }

    public function count(Request $request): JsonResponse
    {
        $user = $request->user();

        return new JsonResponse(['open' => $this->team->may($user) ? Ticket::query()->where('state', Ticket::OPEN)->where(self::awake(...))->where(fn (Builder $any) => $any->whereNull('assigned_id')->orWhere('assigned_id', $user->id))->count() : 0]);
    }

    /** About requests, never about how much one of the team did. */
    public function numbers(Request $request): JsonResponse
    {
        $this->reader($request);

        return new JsonResponse(Numbers::all());
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        $user = $this->reader($request);
        $ticket = $this->ticket($uuid);
        if ($ticket->merged_into !== null) {
            return new JsonResponse(['merged' => Ticket::query()->whereKey($ticket->merged_into)->value('uuid')]);
        }
        $before = $request->query('before');

        return new JsonResponse(Show::ticket($this->marked($ticket, $user), $user, true, is_string($before) ? $before : null));
    }

    public function now(Request $request, string $uuid): JsonResponse
    {
        $user = $this->reader($request);

        return new JsonResponse(Show::now($this->ticket($uuid), $user, true));
    }

    /** The same as now(), and it says that the reader has the request open: colleagues see that. */
    public function here(Request $request, string $uuid): JsonResponse
    {
        $user = $this->reader($request);
        $ticket = $this->ticket($uuid);

        return new JsonResponse(Show::now($ticket, $user, true) + ['here' => Show::here($ticket, $user)]);
    }

    public function left(Request $request, string $uuid): Response
    {
        $user = $this->reader($request);
        Show::gone($this->ticket($uuid), $user);

        return response()->noContent();
    }

    /** Who asks, and the server it is about. What the node says is shown to administrators, or while the person allows it. */
    public function about(Request $request, string $uuid): JsonResponse
    {
        $user = $this->reader($request);
        $ticket = $this->ticket($uuid);

        return new JsonResponse(About::of($ticket, $user));
    }

    public function seen(Request $request, string $uuid): Response
    {
        $user = $this->reader($request);
        Show::seen($this->ticket($uuid), $user);

        return response()->noContent();
    }

    public function writing(Request $request, string $uuid): Response
    {
        $user = $this->reader($request, 'answer');
        Show::writes($this->ticket($uuid), $user, true, $request->boolean('note'));

        return response()->noContent();
    }

    public function write(Request $request, string $uuid): JsonResponse
    {
        $user = $this->reader($request, 'answer');
        $ticket = $this->ticket($uuid);
        $note = $request->boolean('note');
        $then = $request->input('then', Ticket::WAITING);
        if (! in_array($then, self::STATES, true)) {
            throw new Refused('state_wrong');
        }
        Coming::once($request, $user, function () use ($request, $user, $ticket, $note, $then): string {
            $files = Coming::files($request, $user, true);

            return Desk::write($ticket, $user, 'team', Coming::text($request, $files === []), $files, $note, $note ? null : $then)->uuid;
        });
        Show::doneWriting($ticket, $user);

        return $this->again($user, $uuid, 201);
    }

    /** One request or several at once: give to somebody, solve, open again, answer. */
    public function many(Request $request): JsonResponse
    {
        $do = $request->input('do');
        $user = $this->reader($request, $do === 'assign' ? 'assign' : 'answer');
        $ids = $request->input('ids');
        if (! is_array($ids) || $ids === [] || count($ids) > self::MOST || array_filter($ids, fn ($id): bool => ! is_string($id)) !== []) {
            throw new Refused('many_wrong', names: ['count' => self::MOST]);
        }
        $tickets = Ticket::query()->whereIn('uuid', $ids)->whereNull('merged_into')->get();
        $to = null;
        if ($do === 'assign' && ($given = $request->input('to')) !== null) {
            $to = Team::answering()->firstWhere('id', $given) ?? throw new Refused('member_wrong');
        }
        $level = $request->input('level');
        if ($do === 'priority' && ! in_array($level, [0, 1, 2, 3], true)) {
            throw new Refused('priority_wrong');
        }
        $until = $do === 'later' ? self::until($request->input('until')) : null;
        [$add, $remove] = $do === 'tags' ? [self::tagIds($request->input('add') ?? [], $this->team->may($user, 'manage')), self::tagIds($request->input('remove') ?? [], false)] : [[], []];
        $run = function () use ($request, $user, $tickets, $do, $to, $level, $until, $add, $remove): string {
            $text = $do === 'answer' ? Coming::text($request) : '';
            foreach ($tickets as $ticket) {
                match ($do) {
                    'assign' => Desk::assign($ticket, $to, $user),
                    'solve' => Desk::solve($ticket, $user, 'team'),
                    'open' => Desk::reopen($ticket, $user, 'team'),
                    'priority' => Desk::priority($ticket, $level, $user),
                    'later' => Desk::later($ticket, $until, $user),
                    'tags' => Desk::tags($ticket, $add, $remove),
                    'answer' => Desk::write($ticket, $user, 'team', self::filled($text, $ticket, $user), then: $request->input('then') === Ticket::SOLVED ? Ticket::SOLVED : Ticket::WAITING),
                    default => throw new Refused('many_wrong', names: ['count' => self::MOST]),
                };
            }

            return (string) $tickets->count();
        };

        return new JsonResponse(['done' => (int) Coming::once($request, $user, $run)]);
    }

    private static function until(mixed $given): ?CarbonImmutable
    {
        if ($given === null) {
            return null;
        }
        $until = is_string($given) && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d/', $given) === 1 ? rescue(fn () => CarbonImmutable::parse($given), null, false) : null;
        if ($until === null || $until->isPast() || $until->greaterThan(now()->addYear())) {
            throw new Refused('later_wrong');
        }

        return $until->setTimezone((string) config('app.timezone'));
    }

    /**
     * Tags by number, and new ones by name for those who may manage.
     *
     * @return list<int>
     */
    private static function tagIds(mixed $given, bool $new): array
    {
        if (! is_array($given) || count($given) > 20) {
            throw new Refused('tag_wrong');
        }
        $ids = [];
        foreach ($given as $one) {
            $name = is_string($one) ? trim(Coming::plain($one)) : '';
            $tag = is_int($one) ? Tag::query()->find($one) : ($name !== '' && mb_strlen($name) <= 40 ? Tag::query()->where('name', $name)->first() : null);
            if ($tag === null && $new && $name !== '' && mb_strlen($name) <= 40) {
                if (Tag::query()->count() >= 200) {
                    throw new Refused('tag_full', names: ['count' => 200]);
                }
                $tag = Tag::query()->create(['name' => $name]);
            }
            $ids[] = $tag->id ?? throw new Refused('tag_wrong');
        }

        return array_values(array_unique($ids));
    }

    public function deleteTag(Request $request, int $tag): Response
    {
        $this->reader($request, 'manage');
        Tag::query()->whereKey($tag)->delete();

        return response()->noContent();
    }

    /** Other requests of the same person, which could be about the same thing. */
    public function others(Request $request, string $uuid): JsonResponse
    {
        $user = $this->reader($request);
        $ticket = $this->ticket($uuid);
        $found = Ticket::query()->where('user_id', $ticket->user_id)->whereKeyNot($ticket->id)->whereNull('merged_into')->with('server', 'subject', 'user', 'assigned', 'tags')->orderByDesc('last_at')->limit(20)->get();

        return new JsonResponse(['requests' => $found->map(fn (Ticket $one): array => Show::line($one, $user, true))->all()]);
    }

    public function merge(Request $request, string $uuid): JsonResponse
    {
        $user = $this->reader($request, 'manage');
        $into = $request->input('into');
        Desk::merge($this->ticket($uuid), $this->ticket(is_string($into) ? $into : ''), $user);

        return $this->again($user, (string) $into);
    }

    public function delete(Request $request, string $uuid): Response
    {
        $this->reader($request, 'manage');
        $ticket = $this->ticket($uuid);
        Desk::delete($ticket);
        Activity::event('admin:support.delete')->withRequestMetadata()->property(['username' => $ticket->user->username ?? '?'])->log();

        return response()->noContent();
    }

    /** The access was given to get an answer. Whoever only reads the conversations does not look into servers. */
    public function server(Request $request, string $uuid): JsonResponse
    {
        $user = $this->reader($request, 'answer');

        return new JsonResponse(Access::server($this->ticket($uuid), $user));
    }

    public function folder(Request $request, string $uuid): JsonResponse
    {
        $user = $this->reader($request, 'answer');

        return new JsonResponse(Access::folder($this->ticket($uuid), $user, (string) $request->string('path')));
    }

    public function look(Request $request, string $uuid): JsonResponse
    {
        $user = $this->reader($request, 'answer');

        return new JsonResponse(Access::file($this->ticket($uuid), $user, (string) $request->string('path')));
    }

    public function saveReply(Request $request, ?int $reply = null): JsonResponse
    {
        $this->reader($request, 'manage');
        $values = $request->validate(['name' => ['required', 'string', 'max:80'], 'text' => ['required', 'string', 'max:5000']]);
        $kept = $reply === null ? new Reply : (Reply::query()->find($reply) ?? throw new Refused('gone', 404));
        $kept->fill(array_map(Coming::plain(...), $values))->save();

        return new JsonResponse($kept->only(['id', 'name', 'text']), $reply === null ? 201 : 200);
    }

    public function deleteReply(Request $request, int $reply): Response
    {
        $this->reader($request, 'manage');
        Reply::query()->whereKey($reply)->delete();

        return response()->noContent();
    }

    public function saveView(Request $request): JsonResponse
    {
        $user = $this->reader($request);
        $name = $request->validate(['name' => ['required', 'string', 'max:60'], 'filters' => ['present', 'array']])['name'];
        $view = View::query()->where(['user_id' => $user->id, 'name' => $name])->first();
        if ($view === null && View::query()->where('user_id', $user->id)->count() >= 20) {
            throw new Refused('views_count', names: ['count' => 20]);
        }
        $view ??= new View(['user_id' => $user->id, 'name' => $name]);
        $view->fill(['filters' => self::filters($request->input('filters'))])->save();

        return new JsonResponse($view->only(['id', 'name', 'filters']), 201);
    }

    public function deleteView(Request $request, int $view): Response
    {
        $user = $this->reader($request);
        View::query()->where('user_id', $user->id)->whereKey($view)->delete();

        return response()->noContent();
    }

    /** Values in a ready answer: {name}, {server}, {me}, {panel}. */
    public static function filled(string $text, Ticket $ticket, User $me): string
    {
        return Desk::filled($text, $ticket, $me);
    }

    /**
     * Only what we know, in the form we know.
     *
     * @param  array<string, mixed>  $given
     * @return array{state: string, who: string, subject: int|null, q: string, sort: string, tag?: int, priority?: int}
     */
    public static function filters(array $given): array
    {
        $text = fn (string $key): string => is_scalar($given[$key] ?? null) ? trim(mb_substr(mb_scrub((string) $given[$key], 'UTF-8'), 0, 100)) : '';
        $who = $text('who');

        return [
            'state' => in_array($text('state'), [...self::STATES, 'all', 'later'], true) ? $text('state') : 'going',
            'who' => in_array($who, ['me', 'nobody'], true) || ctype_digit($who) ? $who : '',
            'subject' => ctype_digit($text('subject')) ? (int) $text('subject') : null,
            'q' => $text('q'),
            'sort' => in_array($text('sort'), ['old', 'urgent'], true) ? $text('sort') : 'new',
        ] + (ctype_digit($text('tag')) ? ['tag' => (int) $text('tag')] : []) + (in_array($text('priority'), ['0', '1', '2', '3'], true) ? ['priority' => (int) $text('priority')] : []);
    }

    /**
     * @param  array{state: string, who: string, subject: int|null, q: string, sort: string}  $filters
     * @return Builder<Ticket>
     */
    private function filtered(array $filters, User $user): Builder
    {
        $all = Ticket::query()->whereNull('merged_into');
        match ($filters['state']) {
            'all' => null, 'going' => $all->where('state', '!=', Ticket::SOLVED),
            'later' => $all->where('state', '!=', Ticket::SOLVED)->where('later_until', '>', now()),
            Ticket::SOLVED => $all->where('state', Ticket::SOLVED),
            // Put off is out of the way.
            default => $all->where('state', $filters['state'])->where(self::awake(...))
        };
        match ($filters['who']) {
            '' => null, 'me' => $all->where('assigned_id', $user->id), 'nobody' => $all->whereNull('assigned_id'), default => $all->where('assigned_id', (int) $filters['who'])
        };
        if ($filters['subject'] !== null) {
            $all->where('subject_id', $filters['subject']);
        }
        if (isset($filters['tag'])) {
            $all->whereHas('tags', fn (Builder $tag) => $tag->whereKey($filters['tag']));
        }
        if (isset($filters['priority'])) {
            $all->where('priority', $filters['priority']);
        }
        if ($filters['q'] !== '') {
            $like = '%'.addcslashes($filters['q'], '\\%_').'%';
            $all->where(fn (Builder $any) => $any->where('title', 'like', $like)->orWhere('server_name', 'like', $like)
                ->orWhereHas('user', fn (Builder $person) => $person->where('username', 'like', $like))
                ->orWhereHas('messages', fn (Builder $message) => $message->where('kind', 'text')->where('text', 'like', $like)));
        }

        return $all;
    }

    /** @param Builder<Ticket> $any */
    private static function awake(Builder $any): void
    {
        $any->whereNull('later_until')->orWhere('later_until', '<=', now());
    }

    private function reader(Request $request, ?string $right = null): User
    {
        $this->team->need($request->user(), $right);

        return $request->user();
    }

    private function ticket(string $uuid): Ticket
    {
        return Ticket::query()->where('uuid', $uuid)->first() ?? throw new Refused('gone', 404);
    }

    private function marked(Ticket $ticket, User $user): Ticket
    {
        return Show::withUnread(Ticket::query()->whereKey($ticket->id), $user, true)->firstOrFail();
    }

    private function again(User $user, string $uuid, int $status = 200): JsonResponse
    {
        return new JsonResponse(Show::ticket($this->marked($this->ticket($uuid), $user), $user, true), $status);
    }
}
