<?php

namespace App\Social\Contracts;

use App\Models\Integration;

/**
 * Optional capability: implement this on a provider whose network lets the
 * app remove a post it published. Nothing in the publish pipeline calls it;
 * it exists for operator tooling (e.g. the `post:delete` console command)
 * and for providers whose review process demands a delete call.
 */
interface SupportsDeletion
{
    /**
     * Delete a published post by the release id the provider returned from
     * post(). Throws a ProviderException when the network refuses.
     */
    public function deletePost(Integration $integration, string $releaseId): void;
}
