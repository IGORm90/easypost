<?php

namespace App\Http\Resources;

use App\Models\Feedback;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * One piece of feedback as a row of the operator's list: who, from which
 * workspace, how it starts, how many files, and where it stands. No full
 * text and no file links — those belong to the detail
 * (AdminFeedbackDetailResource), so the list stays cheap to build and
 * never signs a link nobody opens.
 *
 * Expects `organization` loaded and `attachments_count` counted (see
 * AdminFeedbackController::index()).
 *
 * @mixin Feedback
 */
class AdminFeedbackResource extends JsonResource
{
    private const int EXCERPT_LENGTH = 140;

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'author_name' => $this->author_name,
            'author_email' => $this->author_email,
            'organization' => $this->organization?->name,
            'status' => $this->status->value,
            'excerpt' => Str::limit($this->body, self::EXCERPT_LENGTH),
            'attachments_count' => (int) ($this->attachments_count ?? 0),
            'created_at' => $this->created_at,
        ];
    }
}
