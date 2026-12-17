<?php

namespace App\Services\Posts\Exceptions;

use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Thrown by `SlotFinderService` when "the next free slot" does not exist: no
 * selected channel has a schedule, or every slot in the search horizon is
 * taken. It is a user-fixable condition (add times to the channel's
 * schedule), so it ends up as a 422 — see `asValidationError()`.
 */
class NoFreeSlotException extends RuntimeException
{
    public static function withinDays(int $days): self
    {
        return new self("No free slot within the next {$days} days.");
    }

    /** The same refusal as a 422 keyed to the request field the caller owns. */
    public function asValidationError(string $field): ValidationException
    {
        return ValidationException::withMessages([$field => [__('posts.queue.no_free_slot')]]);
    }
}
