<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Validates GET /api/queue. `weeks` is how many weeks of the weekly slot grid
 * to list, this one included; capped because every channel × slot × week is a
 * row the page has to render.
 */
class QueueRequest extends FormRequest
{
    public const int DEFAULT_WEEKS = 2;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'weeks' => ['sometimes', 'integer', 'min:1', 'max:4'],
        ];
    }

    public function weeks(): int
    {
        return $this->integer('weeks', self::DEFAULT_WEEKS);
    }
}
