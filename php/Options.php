<?php

declare(strict_types=1);

namespace Support;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Pterodactyl\Facades\Extensions;
use Pterodactyl\Models\Egg;
use Pterodactyl\Models\Server;
use Pterodactyl\Services\Extensions\ExtensionSettings;

/** What the owner has chosen. */
final class Options
{
    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'welcome' => '',
            // From when to when somebody is there, Monday first. null: nobody on that day.
            'hours' => ['on' => false, 'zone' => (string) config('app.timezone', 'UTC'), 'days' => [...array_fill(0, 5, ['09:00', '18:00']), null, null], 'note' => ''],
            'max_open' => 5,
            'max_new_day' => 10,
            'max_messages_hour' => 30,
            'files' => ['on' => true, 'kinds' => ['picture', 'text', 'archive', 'pdf'], 'max_mb' => 8, 'max_count' => 5, 'day_mb' => 100],
            'silent_days' => 7,
            'keep_days' => 365,
            'mail' => true,
            'mail_team' => true,
            // The first words of a request in the subject of a letter show up on locked phones and in lists.
            'mail_title' => false,
            'rating' => true,
            'names' => true,
            'own_delete' => true,
            'access' => true,
            'access_hours' => 72,
            'console_lines' => 50,
            'without_eggs' => [],
            // Hours of support until the team wants to have answered. 0: no target.
            'target_hours' => 24,
            // How many days before a silent request counts as solved the person is reminded. 0: not at all.
            'remind_days' => 2,
        ];
    }

    /**
     * A queue worker lives for hours, and the panel reads the settings once per process. A job therefore asks for them fresh.
     *
     * @return array<string, mixed>
     */
    public static function all(bool $fresh = false): array
    {
        $kept = ($fresh ? new ExtensionSettings('support') : Extensions::settings('support'))->get('options', []);
        $defaults = self::defaults();
        $all = (is_array($kept) ? array_intersect_key($kept, $defaults) : []) + $defaults;
        foreach (['hours', 'files'] as $part) {
            $all[$part] = array_intersect_key((array) $all[$part], $defaults[$part]) + $defaults[$part];
        }

        return $all;
    }

    public static function get(string $key): mixed
    {
        return data_get(self::all(), $key);
    }

    /** @param array<string, mixed> $input */
    public static function save(array $input): void
    {
        $time = ['string', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/D'];
        $whole = fn (int $from, int $to): array => ['required', 'integer:strict', "between:$from,$to"];
        $yes = ['required', 'boolean:strict'];
        $values = Validator::make($input, [
            'welcome' => ['present', 'nullable', 'string', 'max:500'],
            'hours' => ['required', 'array:on,zone,days,note'],
            'hours.on' => $yes,
            'hours.zone' => ['required', 'timezone:all'],
            'hours.days' => ['required', 'array', 'list', 'size:7'],
            'hours.days.*' => ['nullable', 'array', 'list', 'size:2'],
            'hours.days.*.0' => $time,
            // 24:00 is not a time of the clock, so a day that goes on until midnight ends at 23:59.
            'hours.days.*.1' => $time,
            'hours.note' => ['present', 'nullable', 'string', 'max:300'],
            'max_open' => $whole(1, 100),
            'max_new_day' => $whole(1, 200),
            'max_messages_hour' => $whole(3, 500),
            'files' => ['required', 'array:on,kinds,max_mb,max_count,day_mb'],
            'files.on' => $yes,
            'files.kinds' => ['present', 'array', 'list'],
            'files.kinds.*' => ['distinct', Rule::in(['picture', 'text', 'archive', 'pdf'])],
            'files.max_mb' => $whole(1, 50),
            'files.max_count' => $whole(1, 10),
            'files.day_mb' => $whole(1, 5000),
            'silent_days' => $whole(0, 365),
            'keep_days' => $whole(0, 3650),
            'mail' => $yes, 'mail_team' => $yes, 'mail_title' => $yes, 'rating' => $yes, 'names' => $yes, 'own_delete' => $yes, 'access' => $yes,
            'access_hours' => $whole(1, 720),
            'console_lines' => $whole(5, 100),
            'target_hours' => $whole(0, 720),
            'remind_days' => $whole(0, 30),
            'without_eggs' => ['present', 'array', 'list', 'max:1000'],
            'without_eggs.*' => ['integer:strict', 'distinct', Rule::exists(Egg::class, 'id')],
        ])->after(function (\Illuminate\Validation\Validator $check) use ($input): void {
            $hours = $input['hours'] ?? [];
            if (($hours['on'] ?? false) === true && is_array($hours['days'] ?? null) && array_filter($hours['days']) === []) {
                $check->errors()->add('hours.days', Words::say('ui.why.no_hours'));
            }
            foreach (is_array($hours['days'] ?? null) ? $hours['days'] : [] as $day => $times) {
                if (is_array($times) && is_string($times[0] ?? null) && is_string($times[1] ?? null) && strcmp($times[1], $times[0]) <= 0) {
                    $check->errors()->add("hours.days.$day.1", Words::say('ui.why.hours_order'));
                }
            }
        })->validate();
        $values['welcome'] = Coming::plain((string) $values['welcome']);
        $values['hours']['note'] = Coming::plain((string) $values['hours']['note']);
        Extensions::settings('support')->set('options', $values);
    }

    public static function leavesOut(Server $server): bool
    {
        // The extension Plans can close the server's page and questions about it; the account pages for help never close.
        return ! Allowed::open($server) || in_array((int) $server->egg_id, array_map(intval(...), self::get('without_eggs')), true);
    }
}
