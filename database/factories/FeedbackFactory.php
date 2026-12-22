<?php

namespace Database\Factories;

use App\Enums\FeedbackStatus;
use App\Models\Feedback;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Feedback>
 */
class FeedbackFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $author = User::factory()->create();

        return [
            'user_id' => $author->id,
            'organization_id' => null,
            'author_name' => $author->name,
            'author_email' => $author->email,
            'body' => fake()->paragraph(),
            'status' => FeedbackStatus::NEW,
        ];
    }

    public function handled(): static
    {
        return $this->state(['status' => FeedbackStatus::HANDLED]);
    }
}
