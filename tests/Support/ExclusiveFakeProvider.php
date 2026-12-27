<?php

namespace Tests\Support;

use App\Social\Contracts\ExclusiveAccount;

/**
 * FakeProvider, but a network whose account only one organization may hold
 * at a time (ExclusiveAccount). Kept out of config/social.php like every
 * other test double: that file ships to production. Registered in
 * Tests\TestCase::setUp().
 */
class ExclusiveFakeProvider extends FakeProvider implements ExclusiveAccount
{
    public function identifier(): string
    {
        return 'exclusive-fake';
    }

    public function name(): string
    {
        return 'Fake (exclusive account)';
    }
}
