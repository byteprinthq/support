<?php

declare(strict_types=1);

namespace Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Server;
use Pterodactyl\Models\User;
use Support\Models\Article;
use Support\Models\File;
use Support\Models\Subject;
use Support\Models\Ticket;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/** The side of those who ask. Every way in here starts with the requests of the person who is signed in. */
final class PersonController
{
    public function __construct(private readonly Team $team) {}

    /** What the pages have to know: what can be asked, about which servers, and what this person may do. */
    public function start(Request $request): JsonResponse
    {
        $user = $request->user();
        $options = Options::all();

        return new JsonResponse([
            'subjects' => Subject::query()->where('active', true)->orderBy('place')->orderBy('id')->get()->map(Subjects::show(...))->all(),
            'servers' => Person::servers($user)->map(fn (Server $server): array => ['id' => $server->uuid, 'name' => $server->name, 'console' => $user->can('websocket.connect', $server)])->all(),
            'welcome' => $options['welcome'],
            'hours' => Hours::now(),
            'files' => $options['files'],
            'longest' => Coming::LONGEST,
            'access_hours' => $options['access_hours'],
            'silent_days' => $options['silent_days'],
            'mail' => ['on' => $options['mail'], 'wanted' => Tell::wants($user, false)],
            'articles' => Articles::open(Words::of($user))->count(),
            // What people can expect, from what really happened. Too few requests say nothing.
            'usual' => Numbers::usual(),
            'zrzur' => Tell::zrzur(),
            'person' => $user->uuid,
            'team' => $this->team->rights($user) === null ? null : $this->team->rights($user) + ['mail' => ['on' => $options['mail_team'], 'wanted' => Tell::wants($user, true)], 'admin' => $user->root_admin, 'id' => $user->id],
        ]);
    }

    /** The words of our pages, for any language but English. See src/words.ts. */
    public function words(string $language): JsonResponse
    {
        return new JsonResponse(['words' => Words::ui($language)]);
    }

    /** Help that fits what somebody is writing, or all of it when nothing is asked. */
    public function help(Request $request): JsonResponse
    {
        $language = Words::of($request->user());
        $text = $request->query('q');
        $subject = $request->query('subject');
        // An empty word arrives as null. Whoever searches for nothing finds nothing; only without a search is it the whole list.
        $found = $request->query->has('q') || is_string($subject)
            ? Articles::fitting(is_string($text) ? $text : '', is_string($subject) && ctype_digit($subject) ? (int) $subject : null, $language)
            : Articles::open($language)->all();

        return new JsonResponse(['articles' => array_map(fn (Article $one): array => Articles::show($one, false), $found)]);
    }

    public function article(Request $request, int $article): JsonResponse
    {
        return new JsonResponse(Articles::show($this->seenArticle($request, $article)));
    }

    /** Somebody found the answer here and did not have to ask. Counted once a day for each person. */
    public function helped(Request $request, int $article): Response
    {
        $one = $this->seenArticle($request, $article);
        if (Cache::add("support:helped:{$one->id}:{$request->user()->id}", 1, now()->addDay())) {
            Article::query()->whereKey($one->id)->increment('helped');
        }

        return response()->noContent();
    }

    private function seenArticle(Request $request, int $article): Article
    {
        return Article::query()->where('active', true)->whereIn('language', ['', Words::of($request->user())])->find($article) ?? throw new Refused('article_gone', 404);
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $page = max(1, $request->integer('page', 1));
        $all = Person::tickets($user)->whereNull('merged_into');
        if (is_string($server = $request->query('server'))) {
            $all->whereHas('server', fn ($one) => $one->where('uuid', $server));
        }
        if (in_array($state = $request->query('state'), ['going', 'solved'], true)) {
            $all->where('state', $state === 'solved' ? '=' : '!=', Ticket::SOLVED);
        }
        $found = Show::withUnread($all, $user, false)->with('server', 'subject')->orderByRaw("state = 'solved'")->orderByDesc('last_at')->orderByDesc('id')->paginate(20, ['*'], 'page', $page);

        return new JsonResponse(['requests' => array_map(fn (Ticket $ticket): array => Show::line($ticket, $user, false), $found->items()), 'page' => $found->currentPage(), 'pages' => $found->lastPage(), 'total' => $found->total(), 'solved' => Person::tickets($user)->whereNull('merged_into')->where('state', Ticket::SOLVED)->exists()]);
    }

    public function facts(Request $request): JsonResponse
    {
        $user = $request->user();

        return new JsonResponse(Facts::preview($user, Person::server($user, $request->input('server'))));
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $uuid = Coming::once($request, $user, function () use ($request, $user): string {
            Person::mayOpen($user);
            Person::mayWrite($user);
            $subject = Subject::query()->where('active', true)->find($request->integer('subject')) ?? throw new Refused('subject_missing', field: 'subject');
            $given = $request->input('server');
            $server = $subject->server === 'no' || ($subject->server === 'may' && ($given === null || $given === '')) ? null : Person::server($user, $given);
            $text = Coming::text($request);
            $answers = Subjects::answers($subject, $request->input('answers'));
            $facts = $this->agreed($request, $user, $server);
            $files = Coming::files($request, $user, false);

            return Desk::open($user, $subject, $server, $text, $answers, $files, $facts)->uuid;
        });

        return new JsonResponse(['id' => $uuid], 201);
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        $ticket = Person::ticket($request->user(), $uuid);
        if ($ticket->merged_into !== null) {
            // A guest of this one may not have been let into the other one. Then there is nothing here, not even its name.
            return new JsonResponse(['merged' => Person::tickets($request->user())->whereKey($ticket->merged_into)->value('uuid') ?? throw new Refused('gone', 404)]);
        }
        $before = $request->query('before');

        return new JsonResponse(Show::ticket($this->marked($ticket, $request->user()), $request->user(), false, is_string($before) ? $before : null));
    }

    public function now(Request $request, string $uuid): JsonResponse
    {
        return new JsonResponse(Show::now(Person::ticket($request->user(), $uuid), $request->user(), false));
    }

    public function seen(Request $request, string $uuid): Response
    {
        Show::seen(Person::ticket($request->user(), $uuid), $request->user());

        return response()->noContent();
    }

    public function writing(Request $request, string $uuid): Response
    {
        Show::writes(Person::ticket($request->user(), $uuid), $request->user(), false);

        return response()->noContent();
    }

    public function write(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $ticket = Person::ticket($user, $uuid);
        Coming::once($request, $user, function () use ($request, $user, $ticket): string {
            Person::mayWrite($user);
            $files = Coming::files($request, $user, false);

            return Desk::write($ticket, $user, 'person', Coming::text($request, $files === []), $files)->uuid;
        });
        Show::doneWriting($ticket, $user);

        return $this->again($user, $uuid, 201);
    }

    public function addFacts(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $ticket = Person::ticket($user, $uuid);
        Coming::once($request, $user, function () use ($request, $user, $ticket): string {
            Person::mayWrite($user);
            $server = $ticket->server ?? throw new Refused('server_none');
            $facts = $this->agreed($request, $user, Person::server($user, $server->uuid));
            Desk::facts($ticket, $user, $facts ?: throw new Refused('facts_old'));

            return '1';
        });

        return $this->again($user, $uuid, 201);
    }

    public function solve(Request $request, string $uuid): JsonResponse
    {
        Desk::solve(Person::own($request->user(), $uuid), $request->user(), 'person');

        return $this->again($request->user(), $uuid);
    }

    public function open(Request $request, string $uuid): JsonResponse
    {
        Desk::reopen(Person::own($request->user(), $uuid), $request->user(), 'person');

        return $this->again($request->user(), $uuid);
    }

    public function rate(Request $request, string $uuid): JsonResponse
    {
        $ticket = Person::own($request->user(), $uuid);
        if (! Options::get('rating')) {
            throw new Refused('gone', 404);
        }
        $rating = $request->input('rating');
        $text = $request->input('text') ?? '';
        if (! in_array($rating, ['good', 'okay', 'bad'], true) || ! is_string($text) || mb_strlen($text) > 1000) {
            throw new Refused('rating_wrong');
        }
        Desk::rate($ticket, $rating, Coming::plain($text));

        return $this->again($request->user(), $uuid);
    }

    public function giveAccess(Request $request, string $uuid): JsonResponse
    {
        $user = $request->user();
        $ticket = Person::own($user, $uuid);
        $hours = $request->input('hours');
        if (! Options::get('access') || $ticket->server === null || ! Access::mayGive($user, $ticket->server)) {
            throw new Refused('no_give', 403);
        }
        if (! is_int($hours) || $hours < 1 || $hours > Options::get('access_hours')) {
            throw new Refused('hours_wrong', names: ['count' => Options::get('access_hours')], field: 'hours');
        }
        Desk::giveAccess($ticket, $user, $hours);

        return $this->again($user, $uuid);
    }

    public function takeAccess(Request $request, string $uuid): JsonResponse
    {
        Desk::takeAccess(Person::own($request->user(), $uuid), $request->user());

        return $this->again($request->user(), $uuid);
    }

    public function guests(Request $request, string $uuid): JsonResponse
    {
        $ticket = Person::own($request->user(), $uuid);
        $in = $ticket->guests()->pluck('user_id')->all();

        return new JsonResponse(['people' => Person::besides($request->user(), $ticket)->map(fn (User $one): array => ['id' => $one->uuid, 'name' => $one->username, 'in' => in_array($one->id, $in, true)])->all()]);
    }

    public function saveGuests(Request $request, string $uuid): JsonResponse
    {
        $ticket = Person::own($request->user(), $uuid);
        $wanted = $request->input('people');
        $possible = Person::besides($request->user(), $ticket);
        $chosen = is_array($wanted) ? $possible->whereIn('uuid', array_filter($wanted, is_string(...))) : null;
        if ($chosen === null || $chosen->count() !== count($wanted)) {
            throw new Refused('guest_wrong');
        }
        Desk::guests($ticket, $chosen->pluck('id')->values()->all(), $request->user());

        return $this->again($request->user(), $uuid);
    }

    public function delete(Request $request, string $uuid): Response
    {
        $ticket = Person::own($request->user(), $uuid);
        if (! Options::get('own_delete')) {
            throw new Refused('no_delete', 403);
        }
        Desk::delete($ticket);

        return response()->noContent();
    }

    public function mail(Request $request): Response
    {
        $user = $request->user();
        foreach (['mail', 'mail_team'] as $one) {
            if (is_bool($request->input($one)) && ($one === 'mail' || $this->team->may($user))) {
                Extensions::settings('support')->forUser($user)->set($one, $request->input($one));
            }
        }

        return response()->noContent();
    }

    public function export(Request $request): BinaryFileResponse
    {
        return Privacy::export($request->user(), notes: false);
    }

    /** Files for both sides. Whoever may read the message may have its files. */
    public function file(Request $request, string $file): Response
    {
        $file = File::query()->where('uuid', $file)->with('message.ticket')->first();
        $message = $file?->message;
        $ticket = $message?->ticket;
        $user = $request->user();
        if ($file === null || $message === null || $ticket === null || ! ($this->team->may($user) || (! $message->inner && Person::tickets($user)->whereKey($ticket->id)->exists()))) {
            throw new Refused('gone', 404);
        }

        return Store::send($file, $request->boolean('download'));
    }

    /** @return array<string, mixed>|null */
    private function agreed(Request $request, User $user, ?Server $server): ?array
    {
        $key = $request->input('facts_key');
        $parts = $request->input('facts');
        if ($server === null || ! is_string($key) || $key === '' || ! is_array($parts) || $parts === []) {
            return null;
        }

        return Facts::shown($user, $server, $key, array_values(array_filter($parts, fn ($part): bool => in_array($part, Facts::PARTS, true)))) ?: null;
    }

    private function again(User $user, string $uuid, int $status = 200): JsonResponse
    {
        return new JsonResponse(Show::ticket($this->marked(Person::ticket($user, $uuid), $user), $user, false), $status);
    }

    private function marked(Ticket $ticket, User $user): Ticket
    {
        return Show::withUnread(Ticket::query()->whereKey($ticket->id), $user, false)->firstOrFail();
    }
}
