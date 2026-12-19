<?php

namespace App\Enums;

/**
 * The only preference keys that exist. An unknown key is a 422, never a new
 * row — without this list the table becomes a dumping ground nobody can
 * reason about.
 *
 * Each key owns everything about its value: the scope it lives in, the
 * default a reader gets when nothing was saved, how a value is validated and
 * how it is normalised before it is stored. Adding a key is adding a case and
 * filling in the four matches below.
 */
enum PreferenceKey: string
{
    /** `{enabled: bool, integration_ids: list<ulid>}` — the channels the editor preselects. */
    case EDITOR_REMEMBERED_CHANNELS = 'editor.remembered_channels';

    /** `'at'` (pick a time) or `'queue'` — the scheduling mode the editor opens on. */
    case EDITOR_SCHEDULE_MODE = 'editor.schedule_mode';

    /** The most channels a remembered selection can hold. */
    public const MAX_REMEMBERED_CHANNELS = 100;

    public function scope(): PreferenceScope
    {
        return match ($this) {
            self::EDITOR_REMEMBERED_CHANNELS => PreferenceScope::ORGANIZATION,
            self::EDITOR_SCHEDULE_MODE => PreferenceScope::USER,
        };
    }

    /** What a reader gets when nothing was saved. */
    public function default(): mixed
    {
        return match ($this) {
            self::EDITOR_REMEMBERED_CHANNELS => ['enabled' => false, 'integration_ids' => []],
            self::EDITOR_SCHEDULE_MODE => 'at',
        };
    }

    /**
     * Validation rules, keyed relative to the value itself: the empty key is
     * the value, any other key is a path inside it. `FormRequest` prefixes them
     * with `value`.
     *
     * Channel ids are checked for shape only, not for existence: the value is
     * read back by the same person, and the editor drops ids that no longer
     * resolve against the channels it has loaded.
     *
     * @return array<string, list<mixed>>
     */
    public function rules(): array
    {
        return match ($this) {
            self::EDITOR_REMEMBERED_CHANNELS => [
                '' => ['required', 'array:enabled,integration_ids'],
                'enabled' => ['required', 'boolean'],
                'integration_ids' => ['present', 'array', 'max:'.self::MAX_REMEMBERED_CHANNELS],
                'integration_ids.*' => ['string', 'ulid', 'distinct'],
            ],
            self::EDITOR_SCHEDULE_MODE => [
                '' => ['required', 'string', 'in:at,queue'],
            ],
        };
    }

    /**
     * The value as it will be stored. Turning the remembered-channels switch
     * off also empties the list, so an old selection cannot resurface the next
     * time it is switched on.
     */
    public function normalize(mixed $value): mixed
    {
        return match ($this) {
            self::EDITOR_REMEMBERED_CHANNELS => [
                'enabled' => (bool) $value['enabled'],
                'integration_ids' => $value['enabled'] ? array_values($value['integration_ids']) : [],
            ],
            self::EDITOR_SCHEDULE_MODE => $value,
        };
    }
}
