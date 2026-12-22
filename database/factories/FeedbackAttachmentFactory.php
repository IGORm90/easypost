<?php

namespace Database\Factories;

use App\Models\Feedback;
use App\Models\FeedbackAttachment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<FeedbackAttachment>
 */
class FeedbackAttachmentFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $ulid = (string) Str::ulid();

        return [
            'feedback_id' => Feedback::factory(),
            'disk' => 'media',
            'path' => "feedback/{$ulid}/{$ulid}.png",
            'mime_type' => 'image/png',
            'size_bytes' => 1024,
            'original_filename' => 'shot.png',
        ];
    }
}
