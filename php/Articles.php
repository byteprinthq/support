<?php

declare(strict_types=1);

namespace Support;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Support\Models\Article;
use Support\Models\Subject;

/** Help articles: which ones fit what somebody is writing. */
final class Articles
{
    public const int MOST = 300;

    /** Words that stand in every request and say nothing about it. */
    private const string EMPTY_WORDS = ' the and for not does with that this have has was are but you can how what when why its server der die das und nicht ist mit ein eine ich wie was wenn les des une pas est que pour avec los las una que con por como para это как что не на при من في على إلى لا ما هل ';

    /** @return Collection<int, Article> what this reader can see */
    public static function open(string $language): Collection
    {
        return Article::query()->where('active', true)->whereIn('language', ['', $language])->orderBy('place')->orderBy('id')->limit(self::MOST)->get();
    }

    /** @return list<Article> the best first, none that does not fit */
    public static function fitting(string $text, ?int $subject, string $language, int $most = 3): array
    {
        $words = self::words($text);
        $found = [];
        foreach (self::open($language) as $at => $one) {
            $points = 0;
            [$title, $more, $body] = array_map(mb_strtolower(...), [$one->title, $one->words, $one->text]);
            foreach ($words as $word) {
                $points += match (true) {
                    str_contains($title, $word), str_contains($more, $word) => 3,
                    str_contains($body, $word) => 1,
                    default => 0,
                };
            }
            if ($subject !== null && $one->subject_id === $subject) {
                // With nothing written yet, those of the subject are a fair guess.
                $points += $words === [] ? 2 : ($points > 0 ? 2 : 0);
            }
            if ($points >= 2) {
                $found[] = [$points, -$at, $one];
            }
        }
        rsort($found);

        return array_column(array_slice($found, 0, $most), 2);
    }

    /** @return list<string> without endings, so that "plugins" finds "plugin" */
    private static function words(string $text): array
    {
        preg_match_all('~[\p{L}\p{N}]+~u', mb_strtolower(mb_substr($text, 0, 2000)), $all);
        $words = [];
        foreach ($all[0] as $word) {
            // Chinese is written without spaces: two signs side by side stand for a word.
            if (preg_match('~\p{Han}~u', $word)) {
                for ($n = 0; $n < mb_strlen($word) - 1; $n++) {
                    $words[] = mb_substr($word, $n, 2);
                }
            } elseif (mb_strlen($word) >= 3 && ! str_contains(self::EMPTY_WORDS, " $word ")) {
                $words[] = mb_strlen($word) > 5 ? mb_substr($word, 0, -2) : $word;
            }
        }

        return array_slice(array_values(array_unique($words)), 0, 40);
    }

    /** @return array<string, mixed> */
    public static function show(Article $one, bool $whole = true): array
    {
        return ['id' => $one->id, 'title' => $one->title] + ($whole ? ['text' => $one->text] : ['begins' => Str::limit(trim((string) preg_replace(['~^\s*(?:[-*]|\d+[.)])\s+~mu', '~[`*_>#\s]+~u'], [' ', ' '], $one->text)), 140, '…')]);
    }

    /** @return array<string, mixed> */
    public static function showOwner(Article $one): array
    {
        return $one->only(['id', 'title', 'text', 'words', 'language', 'subject_id', 'active', 'helped']);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function check(array $input): array
    {
        $values = Validator::make($input, [
            'title' => ['required', 'string', 'max:120'],
            'text' => ['required', 'string', 'max:10000'],
            'words' => ['present', 'nullable', 'string', 'max:300'],
            'language' => ['present', 'nullable', Rule::in(['', ...Words::LANGUAGES])],
            'subject_id' => ['present', 'nullable', 'integer:strict', Rule::exists(Subject::class, 'id')],
            'active' => ['required', 'boolean:strict'],
        ])->validate();

        return ['title' => Coming::plain($values['title']), 'text' => Coming::plain($values['text']), 'words' => Coming::plain((string) $values['words']), 'language' => (string) $values['language']] + $values;
    }
}
