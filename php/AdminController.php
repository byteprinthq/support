<?php

declare(strict_types=1);

namespace Support;

use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Pterodactyl\Facades\Activity;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\User;
use Support\Models\Article;
use Support\Models\Member;
use Support\Models\Reply;
use Support\Models\Subject;
use Support\Models\Ticket;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/** The owner's side. The panel lets only administrators in here. */
final class AdminController
{
    public function start(): JsonResponse
    {
        return new JsonResponse([
            'options' => Options::all(),
            'subjects' => Subject::query()->orderBy('place')->orderBy('id')->get()->map(Subjects::showOwner(...))->all(),
            'members' => Member::query()->with('user')->get()->filter(fn (Member $one): bool => $one->user !== null)->sortBy('user.username')->map(self::member(...))->values()->all(),
            'eggs' => Egg::query()->orderBy('name')->get(['id', 'name'])->map(fn (Egg $egg): array => ['id' => $egg->id, 'name' => $egg->name])->all(),
            'articles' => Article::query()->orderBy('place')->orderBy('id')->get()->map(Articles::showOwner(...))->all(),
            'team' => Team::answering()->map(fn (User $one): array => ['id' => $one->id, 'name' => $one->username])->all(),
            'replies' => Reply::query()->count(),
            'begin' => Begin::offer(),
            'zrzur' => Tell::zrzur(),
            'zones' => DateTimeZone::listIdentifiers(),
            'upload_mb' => self::uploadLimit(),
        ]);
    }

    public function saveOptions(Request $request): JsonResponse
    {
        $before = Options::all();
        Options::save($request->all());
        $after = Options::all();
        $this->log('options', ['changed' => implode(', ', array_keys(array_filter($after, fn ($value, string $key): bool => $value != $before[$key], ARRAY_FILTER_USE_BOTH))) ?: '-']);

        return new JsonResponse(['options' => $after]);
    }

    public function saveSubject(Request $request, ?int $subject = null): JsonResponse
    {
        $values = Subjects::check($request->all());
        $kept = $subject === null ? new Subject(['place' => (int) Subject::query()->max('place') + 1]) : (Subject::query()->find($subject) ?? throw new Refused('gone', 404));
        // One of ours keeps its words in seven languages until the owner writes something else.
        $same = $kept->preset !== null && $values['name'] === Subjects::name($kept) && $values['help'] === Subjects::help($kept);
        $kept->fill($values + ['preset' => $same ? $kept->preset : null]);
        if ($same) {
            $kept->fill(['name' => $kept->preset, 'help' => '']);
        }
        $kept->save();
        $this->log('subject', ['name' => $values['name']]);

        return new JsonResponse(Subjects::showOwner($kept->refresh()), $subject === null ? 201 : 200);
    }

    public function orderSubjects(Request $request): Response
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'list', 'max:200'], 'ids.*' => ['integer:strict', 'distinct']])['ids'];
        DB::transaction(function () use ($ids): void {
            foreach ($ids as $place => $id) {
                Subject::query()->whereKey($id)->update(['place' => $place]);
            }
        });

        return response()->noContent();
    }

    public function deleteSubject(int $subject): Response
    {
        $kept = Subject::query()->find($subject) ?? throw new Refused('gone', 404);
        $name = Subjects::name($kept);
        DB::transaction(function () use ($kept, $name): void {
            Article::query()->where('subject_id', $kept->id)->update(['subject_id' => null]);
            Ticket::query()->where('subject_id', $kept->id)->update(['subject_id' => null, 'subject_name' => $name]);
            $kept->delete();
        });
        $this->log('subject-delete', ['name' => $name]);

        return response()->noContent();
    }

    public function begin(string $set): Response
    {
        Begin::add($set);
        $this->log('begin', ['name' => $set]);

        return response()->noContent();
    }

    public function saveArticle(Request $request, ?int $article = null): JsonResponse
    {
        $values = Articles::check($request->all());
        if ($article === null && Article::query()->count() >= Articles::MOST) {
            throw new Refused('articles_full', names: ['count' => Articles::MOST]);
        }
        $kept = $article === null ? new Article(['place' => (int) Article::query()->max('place') + 1]) : (Article::query()->find($article) ?? throw new Refused('article_gone', 404));
        $kept->fill($values)->save();
        $this->log('article', ['name' => $kept->title]);

        return new JsonResponse(Articles::showOwner($kept->refresh()), $article === null ? 201 : 200);
    }

    public function orderArticles(Request $request): Response
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'list', 'max:'.Articles::MOST], 'ids.*' => ['integer:strict', 'distinct']])['ids'];
        DB::transaction(function () use ($ids): void {
            foreach ($ids as $place => $id) {
                Article::query()->whereKey($id)->update(['place' => $place]);
            }
        });

        return response()->noContent();
    }

    public function deleteArticle(int $article): Response
    {
        $kept = Article::query()->find($article) ?? throw new Refused('article_gone', 404);
        $kept->delete();
        $this->log('article-delete', ['name' => $kept->title]);

        return response()->noContent();
    }

    /** People who can be let into the team, or whose data somebody asked about. */
    public function people(Request $request): JsonResponse
    {
        $q = trim((string) $request->string('q'));
        if ($q === '') {
            return new JsonResponse(['people' => []]);
        }
        $like = '%'.addcslashes(mb_substr($q, 0, 100), '\\%_').'%';
        $found = User::query()->where(fn ($any) => $any->where('username', 'like', $like)->orWhere('email', 'like', $like))->orderBy('username')->limit(10)->get();

        return new JsonResponse(['people' => $found->map(fn (User $one): array => ['id' => $one->id, 'name' => $one->username, 'email' => $one->email, 'admin' => $one->root_admin, 'requests' => Ticket::query()->where('user_id', $one->id)->whereNull('merged_into')->count()])->all()]);
    }

    public function saveMember(Request $request, int $person): JsonResponse
    {
        $user = User::query()->find($person) ?? throw new Refused('gone', 404);
        if ($user->root_admin) {
            throw new Refused('member_admin');
        }
        $rights = $request->validate(['answer' => ['required', 'boolean:strict'], 'assign' => ['required', 'boolean:strict'], 'manage' => ['required', 'boolean:strict']]);
        $member = Member::query()->updateOrCreate(['user_id' => $user->id], $rights);
        if (! $rights['answer']) {
            Ticket::query()->where('assigned_id', $user->id)->update(['assigned_id' => null, 'team_rev' => DB::raw('team_rev + 1')]);
        }
        $this->log('member', ['username' => $user->username, 'rights' => implode(', ', array_keys(array_filter($rights))) ?: 'read']);

        return new JsonResponse(self::member($member->load('user')));
    }

    public function deleteMember(int $person): Response
    {
        $member = Member::query()->where('user_id', $person)->with('user')->first() ?? throw new Refused('gone', 404);
        $member->delete();
        Ticket::query()->where('assigned_id', $person)->update(['assigned_id' => null, 'team_rev' => DB::raw('team_rev + 1')]);
        $this->log('member-delete', ['username' => $member->user->username ?? '?']);

        return response()->noContent();
    }

    public function export(int $person): BinaryFileResponse
    {
        $user = User::query()->find($person) ?? throw new Refused('gone', 404);
        $this->log('export', ['username' => $user->username]);

        return Privacy::export($user, notes: true);
    }

    public function forget(int $person): JsonResponse
    {
        $user = User::query()->find($person) ?? throw new Refused('gone', 404);
        $count = Privacy::forget($user->id);
        $this->log('forget', ['username' => $user->username, 'count' => $count]);

        return new JsonResponse(['deleted' => $count]);
    }

    /** @return array<string, mixed> */
    private static function member(Member $member): array
    {
        return ['id' => $member->user_id, 'name' => $member->user?->username] + $member->only(['answer', 'assign', 'manage']);
    }

    /** What PHP itself lets through, in MB. A higher limit of ours would be an empty promise. */
    private static function uploadLimit(): int
    {
        $bytes = array_filter(array_map(fn (string $name): int => ini_parse_quantity((string) ini_get($name)), ['upload_max_filesize', 'post_max_size']));

        return $bytes === [] ? 0 : intdiv(min($bytes), 1024 * 1024);
    }

    /** @param array<string, mixed> $values */
    private function log(string $what, array $values): void
    {
        Activity::event("admin:support.$what")->withRequestMetadata()->property($values)->log();
    }
}
