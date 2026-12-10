<?php

namespace App\Social\Contracts;

use App\Social\Dto\AuthResultDto;

/**
 * Opt-in contract for a network where ONE sign-in yields SEVERAL possible
 * channels (a Facebook login owns many pages). Such a provider's
 * `authenticate()` result is not a channel: it is the credential the
 * provider uses afterwards to list the choices and to build the chosen
 * channels. The callback therefore never creates a channel for these
 * providers; it asks the user which ones to connect.
 *
 * Providers are pure adapters (no database), so nothing here knows which
 * choices are already connected: the service layer adds that to what
 * `selectableChannels()` returns.
 *
 * Both methods may call the network, and both are called with the
 * credential the sign-in produced, never with anything the browser sent
 * back: `select` re-lists the choices rather than trusting a value the
 * client could have altered.
 */
interface RequiresChannelSelection
{
    /**
     * The channels this sign-in may connect, limited to those the user can
     * actually publish to. An empty list is a valid answer, not an error.
     *
     * @return list<array{value: string, label: string, picture: ?string}>
     */
    public function selectableChannels(AuthResultDto $auth): array;

    /**
     * The channel to store for one of the values `selectableChannels()`
     * returned. Throws a ProviderPermanentException when the value is not
     * (or is no longer) available.
     */
    public function channelFor(AuthResultDto $auth, string $value): AuthResultDto;
}
