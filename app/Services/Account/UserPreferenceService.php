<?php

namespace App\Services\Account;

use App\Enums\PreferenceKey;
use App\Enums\PreferenceScope;
use App\Models\User;
use App\Models\UserPreference;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Reads and writes what the app remembers about a person.
 *
 * The caller never says which scope a key lives in — the key does
 * (`PreferenceKey::scope()`) — so one request cannot file the same key under
 * two scopes. `$organizationId` is only used for keys scoped to an
 * organization.
 */
class UserPreferenceService
{
    /**
     * Every key, defaults filled in, for the person inside the organization.
     *
     * @return array<string, mixed>
     */
    public function all(User $user, string $organizationId): array
    {
        $stored = UserPreference::query()
            ->where('user_id', $user->id)
            ->where(fn ($query) => $query->whereNull('organization_id')->orWhere('organization_id', $organizationId))
            ->get()
            ->mapWithKeys(fn (UserPreference $row) => [$this->slot($row->key, $row->organization_id) => $row->value]);

        $result = [];

        foreach (PreferenceKey::cases() as $key) {
            $slot = $this->slot($key->value, $this->scopeOrganization($key, $organizationId));
            $result[$key->value] = $stored->has($slot) ? $stored[$slot] : $key->default();
        }

        return $result;
    }

    /**
     * Stores a value that already passed validation and returns it as stored
     * (normalised), which is what the client should show.
     *
     * One `INSERT … ON CONFLICT`, so two simultaneous writes of one key end
     * as one row holding the later value instead of a unique violation.
     */
    public function set(User $user, string $organizationId, PreferenceKey $key, mixed $value): mixed
    {
        $value = $key->normalize($value);
        $now = now();

        DB::table('user_preferences')->upsert(
            [[
                'id' => (string) Str::ulid(),
                'user_id' => $user->id,
                'organization_id' => $this->scopeOrganization($key, $organizationId),
                'key' => $key->value,
                'value' => json_encode($value, JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ]],
            ['user_id', 'organization_id', 'key'],
            ['value', 'updated_at'],
        );

        return $value;
    }

    private function scopeOrganization(PreferenceKey $key, string $organizationId): ?string
    {
        return $key->scope() === PreferenceScope::ORGANIZATION ? $organizationId : null;
    }

    private function slot(string $key, ?string $organizationId): string
    {
        return $key.'|'.($organizationId ?? '');
    }
}
