<?php

declare(strict_types=1);

namespace Support;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Pterodactyl\Models\User;

/** What arrives with a message, checked the same way for people and for the team. */
final class Coming
{
    public const int LONGEST = 10_000;

    public static function text(Request $request, bool $needed = true): string
    {
        $text = $request->input('text');
        $text = is_string($text) ? self::plain($text) : '';
        if ($text === '' && $needed) {
            throw new Refused('text_missing', field: 'text');
        }
        if (mb_strlen($text) > self::LONGEST) {
            throw new Refused('text_long', names: ['count' => self::LONGEST], field: 'text');
        }

        return $text;
    }

    /** Without signs nobody can see, apart from the line break and the tab, and without those that turn the direction of a text and make it read as something else. */
    public static function plain(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", mb_scrub($text, 'UTF-8'));

        return trim((string) preg_replace('~[\x00-\x08\x0b-\x1f\x7f\x{202a}-\x{202e}\x{2066}-\x{2069}]~u', '', $text));
    }

    /** @return list<array{name: string, kind: string, mime: string, bytes: string|null, path: string, width: int|null, height: int|null}> */
    public static function files(Request $request, User $from, bool $team): array
    {
        $files = $request->file('files') ?? [];
        $files = array_values(array_filter(is_array($files) ? $files : [$files], fn ($file): bool => $file instanceof UploadedFile));
        if ($files === []) {
            return [];
        }
        $rules = Options::get('files');
        if (! $rules['on']) {
            throw new Refused('files_off', field: 'files');
        }
        if (count($files) > $rules['max_count']) {
            throw new Refused('files_count', names: ['count' => $rules['max_count']], field: 'files');
        }
        if (! $team) {
            Person::maySend($from, (int) array_sum(array_map(fn (UploadedFile $file): int => (int) $file->getSize(), $files)));
        }

        return array_map(fn (UploadedFile $file): array => Store::look($file, $rules), $files);
    }

    /**
     * One after the other for each person, and the same thing only once: a second press, or a browser that asks again after a lost answer,
     * gets the first answer.
     *
     * @param  Closure(): string  $do
     */
    public static function once(Request $request, User $user, Closure $do): string
    {
        $key = $request->input('once');
        $key = is_string($key) && preg_match('/^[\w-]{8,64}$/D', $key) === 1 ? "support:once:{$user->id}:$key" : null;

        $lock = Cache::lock("support:person:{$user->id}", 40);
        try {
            $lock->block(10);
        } catch (LockTimeoutException) {
            throw new Refused('busy', 409);
        }
        try {
            $before = $key === null ? null : Cache::get($key);
            if (is_string($before)) {
                return $before;
            }
            $made = $do();
            if ($key !== null) {
                Cache::put($key, $made, now()->addMinutes(15));
            }

            return $made;
        } finally {
            $lock->release();
        }
    }
}
