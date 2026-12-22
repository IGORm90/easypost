<?php

namespace App\Models;

use Database\Factories\FeedbackAttachmentFactory;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * An image or video attached to a piece of feedback. Not a `Media`: see the
 * `create_feedback_tables` migration for why the two must stay apart.
 *
 * The object is private on the `media` disk, so there is no permanent URL;
 * the operator is handed a short-lived signed one (`temporaryUrl()`).
 *
 * @property string $id
 * @property string $feedback_id
 * @property string $disk
 * @property string $path
 * @property string $mime_type
 * @property int $size_bytes
 * @property string $original_filename
 */
class FeedbackAttachment extends Model
{
    /** @use HasFactory<FeedbackAttachmentFactory> */
    use HasFactory, HasUlids;

    protected $table = 'feedback_attachments';

    /** @var list<string> */
    protected $fillable = [
        'feedback_id',
        'disk',
        'path',
        'mime_type',
        'size_bytes',
        'original_filename',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size_bytes' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Feedback, $this>
     */
    public function feedback(): BelongsTo
    {
        return $this->belongsTo(Feedback::class);
    }

    public function temporaryUrl(DateTimeInterface $expiresAt): string
    {
        return Storage::disk($this->disk)->temporaryUrl($this->path, $expiresAt);
    }
}
