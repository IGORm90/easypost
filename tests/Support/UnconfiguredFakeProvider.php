<?php

namespace Tests\Support;

use App\Social\Contracts\ReportsConfiguration;

/**
 * A provider that says it has no credentials. Exists so the availability
 * tests can prove an unconfigured network is hidden and unconnectable
 * without any real network provider in the picture. Registered ad hoc by
 * the test that needs it, like NoOptionsFakeProvider.
 */
class UnconfiguredFakeProvider extends NoOptionsFakeProvider implements ReportsConfiguration
{
    public function identifier(): string
    {
        return 'fake-unconfigured';
    }

    public function isConfigured(): bool
    {
        return false;
    }
}
