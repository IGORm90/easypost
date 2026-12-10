<?php

namespace App\Services\Integrations;

use App\Models\Organization;
use App\Social\Dto\AuthResultDto;

/**
 * What a still-valid channel selection resolves to: the organization the
 * channels will be created in (bound at sign-in, never taken from the
 * request) and the credential the provider uses to list and build them.
 */
final readonly class PendingChannelSelection
{
    public function __construct(
        public Organization $organization,
        public AuthResultDto $auth,
    ) {}
}
