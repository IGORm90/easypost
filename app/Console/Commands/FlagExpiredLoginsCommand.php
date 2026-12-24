<?php

namespace App\Console\Commands;

use App\Services\Integrations\TokenRefreshService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Date;

/**
 * The hourly sweep that marks channels "reconnect needed" when a sign-in
 * the app cannot renew itself has run out (GLOSSARY: «Срок входа»). All
 * the rules live in TokenRefreshService::flagExpiredLogins().
 */
class FlagExpiredLoginsCommand extends Command
{
    protected $signature = 'integrations:flag-expired-logins';

    protected $description = 'Flag refresh_needed on every channel whose sign-in has expired and can only be renewed by reconnecting.';

    public function handle(TokenRefreshService $service): int
    {
        $count = $service->flagExpiredLogins(Date::now());

        $this->info("Flagged {$count} channel(s) for reconnect.");

        return self::SUCCESS;
    }
}
