<?php

namespace App\Http\Resources;

use App\Models\Feedback;
use App\Models\FeedbackAttachment;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One piece of feedback in full, for the operator: the whole text and a
 * short-lived signed link per attachment.
 *
 * Attachments are private objects, so there is no stable URL to expose —
 * each `url` expires (config('feedback.url_ttl_minutes')) and is minted per
 * request, which is why it lives only on the detail and never on the list.
 *
 * @mixin Feedback
 */
class AdminFeedbackDetailResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $expiresAt = now()->addMinutes((int) config('feedback.url_ttl_minutes'));

        return [
            'id' => $this->id,
            'author_name' => $this->author_name,
            'author_email' => $this->author_email,
            'organization' => $this->organization?->name,
            'status' => $this->status->value,
            'body' => $this->body,
            'created_at' => $this->created_at,
            'attachments' => $this->attachments->map(fn (FeedbackAttachment $attachment) => [
                'id' => $attachment->id,
                'mime' => $attachment->mime_type,
                'size_bytes' => $attachment->size_bytes,
                'original_filename' => $attachment->original_filename,
                'url' => $attachment->temporaryUrl($expiresAt),
            ])->values(),
        ];
    }
}
