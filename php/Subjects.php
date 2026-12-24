<?php

declare(strict_types=1);

namespace Support;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Support\Models\Subject;

/** What people can ask about, and the questions the owner has for each of them. */
final class Subjects
{
    public static function name(Subject $subject, ?string $language = null): string
    {
        return $subject->preset === null ? $subject->name : Words::say("ui.preset.{$subject->preset}", [], $language);
    }

    public static function help(Subject $subject): string
    {
        return $subject->preset === null ? $subject->help : Words::say("ui.preset.{$subject->preset}_help");
    }

    /** @return array<string, mixed> */
    public static function show(Subject $subject): array
    {
        return ['id' => $subject->id, 'name' => self::name($subject), 'help' => self::help($subject), 'server' => $subject->server, 'questions' => $subject->questions, 'active' => $subject->active, 'preset' => $subject->preset !== null];
    }

    /** @return array<string, mixed> with what only the owner sees */
    public static function showOwner(Subject $subject): array
    {
        return self::show($subject) + ['team' => $subject->team ?? [], 'turn' => $subject->turn, 'target_hours' => $subject->target_hours, 'priority' => $subject->priority, 'first' => (string) $subject->first];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public static function check(array $input): array
    {
        $values = Validator::make($input, [
            'name' => ['required', 'string', 'max:80'],
            'help' => ['present', 'nullable', 'string', 'max:300'],
            'server' => ['required', Rule::in(['need', 'may', 'no'])],
            'active' => ['required', 'boolean:strict'],
            'questions' => ['present', 'array', 'list', 'max:8'],
            'questions.*' => ['array:key,label,kind,options,required'],
            'questions.*.key' => ['required', 'string', 'distinct:strict', 'regex:/^[a-z0-9]{4,16}$/D'],
            'questions.*.label' => ['required', 'string', 'max:120'],
            'questions.*.kind' => ['required', Rule::in(['line', 'text', 'choice'])],
            'questions.*.options' => ['present', 'array', 'list', 'max:30', 'required_if:questions.*.kind,choice'],
            'questions.*.options.*' => ['string', 'min:1', 'max:80'],
            'questions.*.required' => ['required', 'boolean:strict'],
            'team' => ['sometimes', 'array', 'list', 'max:200'],
            'team.*' => ['integer:strict', 'distinct', Rule::in(Team::answering()->modelKeys())],
            'turn' => ['sometimes', 'boolean:strict'],
            'target_hours' => ['sometimes', 'nullable', 'integer:strict', 'between:0,720'],
            'priority' => ['sometimes', 'integer:strict', 'between:0,3'],
            'first' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ])->validate();
        $values['help'] = trim((string) $values['help']);
        if (array_key_exists('first', $values)) {
            $values['first'] = Coming::plain((string) $values['first']);
        }

        return $values;
    }

    /**
     * The answers to the questions of a subject, checked against them.
     *
     * @return list<array{label: string, value: string}>
     */
    public static function answers(Subject $subject, mixed $given): array
    {
        $given = is_array($given) ? $given : [];
        $answers = [];
        foreach ($subject->questions as $question) {
            $value = $given[$question['key']] ?? '';
            $value = is_string($value) ? Coming::plain($value) : '';
            $field = "answers.{$question['key']}";
            if ($value === '') {
                if ($question['required']) {
                    throw new Refused('answer_missing', field: $field);
                }

                continue;
            }
            if (mb_strlen($value) > ($question['kind'] === 'text' ? 2000 : 200)) {
                throw new Refused('answer_long', field: $field);
            }
            if ($question['kind'] === 'choice' && ! in_array($value, $question['options'], true)) {
                throw new Refused('answer_missing', field: $field);
            }
            $answers[] = ['label' => $question['label'], 'value' => $value];
        }

        return $answers;
    }
}
