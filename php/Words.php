<?php

declare(strict_types=1);

namespace Support;

use Illuminate\Support\Arr;
use Pterodactyl\Models\User;

/** Texts in the language of the person they are for. */
final class Words
{
    public const array LANGUAGES = ['en', 'ar', 'de', 'fr', 'es', 'ru', 'zh-Hans'];

    /** Our name for a language. "zh", "zh-CN" and "zh-Hans" are the same to us. */
    public static function known(?string $language): string
    {
        return array_find(self::LANGUAGES, fn (string $one): bool => substr($one, 0, 2) === strtolower(substr((string) $language, 0, 2))) ?? 'en';
    }

    /** @param array<string, string|int> $names */
    public static function say(string $key, array $names = [], ?string $language = null): string
    {
        return (string) trans("ext-support::$key", $names, self::known($language ?? app()->getLocale()));
    }

    public static function of(User $user): string
    {
        return self::known($user->language);
    }

    /**
     * The words of our pages, flat: "why.gone". English fills what is missing.
     *
     * @return array<string, string>
     */
    public static function ui(string $language): array
    {
        return Arr::dot((array) trans('ext-support::ui', [], self::known($language))) + Arr::dot((array) trans('ext-support::ui', [], 'en'));
    }
}
