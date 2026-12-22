<?php

namespace App\Models;

use App\Enums\FeedbackStatus;
use Database\Factories\FeedbackFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A message from a signed-in person to the platform operator.
 *
 * Deliberately NOT `BelongsToOrganization`: it belongs to its author and to
 * the platform. `organization_id` only records the workspace it was sent
 * from, as context for the operator, and gives that workspace no right to
 * read it — the tenant scope would be wrong here in both directions (it
 * would hide the very rows the operator needs, and imply tenants can see
 * them). Every read is behind the `superadmin` middleware.
 *
 * @property string $id
 * @property string|null $user_id
 * @property string|null $organization_id
 * @property string $author_name
 * @property string $author_email
 * @property string $body
 * @property FeedbackStatus $status
 */
class Feedback extends Model
{
    /** @use HasFactory<FeedbackFactory> */
    use HasFactory, HasUlids;

    protected $table = 'feedback';

    /** @var list<string> */
    protected $fillable = [
        'user_id',
        'organization_id',
        'author_name',
        'author_email',
        'body',
        'status',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => FeedbackStatus::class,
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return HasMany<FeedbackAttachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(FeedbackAttachment::class)->orderBy('created_at')->orderBy('id');
    }
}
