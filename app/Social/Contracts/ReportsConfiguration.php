<?php

namespace App\Social\Contracts;

/**
 * A provider that needs operator-supplied credentials (an OAuth app's
 * client id and secret) and can say whether they are present.
 *
 * Without this, a network whose keys are not in `.env` still shows a
 * "Connect" card and fails with a provider error the moment someone clicks
 * it. A provider that implements it is hidden, and unconnectable, until
 * `isConfigured()` is true. Providers with nothing to configure (a manual
 * bot token, say) simply do not implement it and are always available.
 */
interface ReportsConfiguration
{
    public function isConfigured(): bool;
}
