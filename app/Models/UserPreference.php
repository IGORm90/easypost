<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * One remembered setting of one person (see `PreferenceKey` for the keys).
 *
 * Deliberately NOT `BelongsToOrganization`: the row is owned by a user, and
 * `organization_id` is NULL for a setting that follows the person across
 * organizations — the tenant scope would hide exactly those rows. Every read
 * goes through `UserPreferenceService`, which filters on `user_id` itself.
 *
 * @property string $id
 * @property string $user_id
 * @property string|null $organization_id
 * @property string $key
 * @property mixed $value
 */
class UserPreference extends Model
{
    use HasUlids;

    protected $table = 'user_preferences';

    /** @var list<string> */
    protected $fillable = ['user_id', 'organization_id', 'key', 'value'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            // `json`, not `array`: a value can be a bare string ('queue').
            'value' => 'json',
        ];
    }
}
