<?php

namespace App\Console\Commands;

use App\Models\Integration;
use App\Social\Contracts\SupportsDeletion;
use App\Social\Exceptions\ProviderException;
use App\Social\Exceptions\UnknownProviderException;
use App\Social\ProviderRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Deletes ONE published post from its network, by the channel id and the
 * release id the provider returned when it was published
 * (`posts.release_id`). Exists for Meta's app review, which only lets a
 * permission leave testing mode after a real call (Threads' `threads_delete`
 * wants exactly one), and doubles as a way to pull a bad post by hand.
 *
 * It does NOT touch the local `Post` row: PostState::PUBLISHED is terminal
 * and only PostGroupLifecycle moves a post between states, so the row keeps
 * saying "published" for a post that no longer exists upstream.
 *
 * Runs with NO OrganizationContext, like every console command, so the
 * channel is looked up across tenants by naming the scope to drop.
 */
class DeletePublishedPostCommand extends Command
{
    protected $signature = 'post:delete
        {integration : Id of the connected channel that published the post}
        {release : The network\'s id of the published post (posts.release_id)}';

    protected $description = 'Delete one published post from its network (needs a provider that supports deletion).';

    public function handle(ProviderRegistry $providers): int
    {
        $integration = Integration::query()
            ->withoutGlobalScope('organization')
            ->find((string) $this->argument('integration'));

        if (! $integration instanceof Integration) {
            $this->error('No channel found with that id.');

            return self::FAILURE;
        }

        // A channel whose network was removed from config('social.providers')
        // still exists as a row; say so instead of dying with a stack trace.
        try {
            $provider = $providers->get($integration->provider_identifier);
        } catch (UnknownProviderException) {
            $this->error("Provider [{$integration->provider_identifier}] is not registered.");

            return self::FAILURE;
        }

        if (! $provider instanceof SupportsDeletion) {
            $this->error("{$provider->name()} does not support deleting posts.");

            return self::FAILURE;
        }

        $release = (string) $this->argument('release');

        try {
            $provider->deletePost($integration, $release);
        } catch (ProviderException $e) {
            $this->error("{$provider->name()} refused to delete [{$release}]: {$e->getMessage()}");

            return self::FAILURE;
        }

        // By ids only: tokens and account names stay out of the logs.
        Log::info('post.deleted_on_network', ['integration_id' => $integration->id, 'release_id' => $release]);

        $this->info("Deleted [{$release}] from {$provider->name()}.");

        return self::SUCCESS;
    }
}
