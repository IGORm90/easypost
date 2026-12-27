<?php

namespace App\Social\Contracts;

/**
 * Marker: an account on this network can be connected by ONE organization
 * at a time.
 *
 * It exists for networks whose refresh token rotates and is tied to the
 * account: the second organization's sign-in would mint a new token pair
 * and the network invalidates the first organization's, silently breaking
 * a channel that was publishing. Refusing the second connection, with a
 * message, is the only way to keep both from failing in confusing ways.
 *
 * It says nothing about the SAME organization: reconnecting an account it
 * already has renews that channel, as for every provider. A channel an
 * organization has disconnected no longer holds the account, so another
 * organization may connect it.
 */
interface ExclusiveAccount {}
