<?php

declare(strict_types=1);

namespace Support;

use Illuminate\Support\Facades\DB;
use Support\Models\Article;
use Support\Models\Reply;
use Support\Models\Subject;

/**
 * Sets to begin with. The owner sees what comes, one press adds it in the language of the owner, and from then on it is theirs.
 * Adds only: whatever has the same name already is left as it is.
 */
final class Begin
{
    /** The parts of each set; their words stand under "begin" in the languages. */
    public const array SETS = [
        'hosting' => ['subjects' => ['bill', 'move'], 'replies' => ['hello', 'restart', 'log', 'done'], 'articles' => ['start', 'connect', 'plugin', 'lag']],
        'friends' => ['subjects' => ['wish'], 'replies' => ['hello', 'done'], 'articles' => ['start', 'connect']],
    ];

    /** @return array<string, array<string, list<string>>> names of what each set would add now */
    public static function offer(): array
    {
        return array_map(fn (array $set): array => [
            'subjects' => self::missing('subjects', $set['subjects'], Subject::query()->pluck('name')->all()),
            'replies' => self::missing('replies', $set['replies'], Reply::query()->pluck('name')->all()),
            'articles' => self::missing('articles', $set['articles'], Article::query()->pluck('title')->all()),
        ], self::SETS);
    }

    public static function add(string $name): void
    {
        $set = self::SETS[$name] ?? throw new Refused('gone', 404);
        DB::transaction(function () use ($set): void {
            $offer = fn (string $kind, array $there): array => array_filter($set[$kind], fn (string $one): bool => ! in_array(self::name($kind, $one), $there, true));
            $place = (int) Subject::query()->max('place');
            foreach ($offer('subjects', Subject::query()->pluck('name')->all()) as $one) {
                Subject::query()->create(['name' => self::name('subjects', $one), 'help' => Words::say("ui.begin.subjects.{$one}_text"), 'server' => $one === 'move' ? 'need' : 'may', 'questions' => [], 'place' => ++$place]);
            }
            // "Something else" stays the last one, unless the owner made it a subject of their own.
            Subject::query()->where('preset', 'other')->update(['place' => ++$place]);
            foreach ($offer('replies', Reply::query()->pluck('name')->all()) as $one) {
                Reply::query()->create(['name' => self::name('replies', $one), 'text' => self::text("replies.{$one}_text")]);
            }
            $place = (int) Article::query()->max('place');
            foreach ($offer('articles', Article::query()->pluck('title')->all()) as $one) {
                Article::query()->create(['title' => self::name('articles', $one), 'text' => self::text("articles.{$one}_text"), 'words' => Words::say("ui.begin.articles.{$one}_words"), 'place' => ++$place,
                    'subject_id' => $one === 'start' ? Subject::query()->where('preset', 'start')->value('id') : null]);
            }
        });
    }

    /** @param list<string> $some @param list<string> $there @return list<string> */
    private static function missing(string $kind, array $some, array $there): array
    {
        return array_values(array_diff(array_map(fn (string $one): string => self::name($kind, $one), $some), $there));
    }

    private static function name(string $kind, string $one): string
    {
        return Words::say("ui.begin.$kind.$one");
    }

    /** One word is one line in the files of the languages; "|" stands for a new line. */
    private static function text(string $key): string
    {
        return str_replace('|', "\n", Words::say("ui.begin.$key"));
    }
}
