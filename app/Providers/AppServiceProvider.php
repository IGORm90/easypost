<?php

namespace App\Providers;

use App\Listeners\ClearOrganizationContext;
use App\Listeners\LogJobLifecycle;
use App\Listeners\LogUniqueJobSkipped;
use App\Models\PostGroup;
use App\Models\User;
use App\Policies\PostPolicy;
use App\Services\Auth\Socialite\OidcProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\UniqueJobSkipped;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Pulse\Facades\Pulse;
use Laravel\Socialite\Facades\Socialite;
use Opcodes\LogViewer\Facades\LogViewer;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Explicit binding, not naming-convention auto-discovery: this
        // policy is named `PostPolicy` per the task-20 brief, not
        // `PostGroupPolicy`, which is what Laravel's App\Models\X ->
        // App\Policies\XPolicy convention would look for on its own.
        Gate::policy(PostGroup::class, PostPolicy::class);

        // A named limiter, not `throttle:5,60`: an unnamed throttle keys on
        // the person alone, so it would share one counter with every other
        // unnamed throttle on their routes. Keyed by user id (never the
        // address) because the route is behind auth and people share
        // addresses.
        RateLimiter::for('feedback', fn (Request $request) => Limit::perHour((int) config('feedback.per_hour'))
            ->by((string) ($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // The one gate behind every platform dashboard (Horizon, and Pulse
        // and Log Viewer once installed). They show every organization's
        // jobs and logs, so access is the platform-wide `is_superadmin`
        // flag, never a role inside one organization. `?User` lets a
        // guest reach the callback and be refused explicitly.
        Gate::define('viewMonitoring', fn (?User $user) => $user?->is_superadmin === true);

        // Pulse defines `viewPulse` as "APP_ENV is local" unless the app
        // defines it first, and this stack is always `local`: left alone,
        // every guest could open /pulse.
        Gate::define('viewPulse', fn (?User $user) => Gate::forUser($user)->allows('viewMonitoring'));

        // Names on the active-users cards instead of bare ULIDs. Only a
        // platform admin can see the dashboard, so the email is not exposed.
        Pulse::user(fn (User $user) => ['name' => $user->name, 'extra' => $user->email]);

        // An auth callback, not a `viewLogViewer` gate: with neither, Log
        // Viewer lets everyone in outside production and 403s everyone in
        // it. The callback also satisfies its production guard.
        LogViewer::auth(fn ($request) => Gate::forUser($request->user())->allows('viewMonitoring'));

        // Read-only: logs are the only record of an incident, and Log
        // Viewer defines both delete abilities as `true` unless they exist
        // already. Rotation (LOG_DAILY_DAYS) is the only thing that removes
        // a file.
        Gate::define('deleteLogFile', fn (mixed $user) => false);
        Gate::define('deleteLogFolder', fn (mixed $user) => false);

        // LOG_PLAN.md Phase 1.4 — requirement 4 (job RPS/duration).
        // Registered before ClearOrganizationContext below so a future
        // org-derived field on the log line still sees a live context,
        // though today it doesn't touch OrganizationContext at all.
        Event::listen(JobProcessing::class, [LogJobLifecycle::class, 'handleProcessing']);
        Event::listen(JobProcessed::class, [LogJobLifecycle::class, 'handleProcessed']);
        Event::listen(JobFailed::class, [LogJobLifecycle::class, 'handleFailed']);

        // See App\Listeners\ClearOrganizationContext for why all three events.
        Event::listen(
            [JobProcessing::class, JobProcessed::class, JobFailed::class],
            ClearOrganizationContext::class,
        );

        // See App\Listeners\LogUniqueJobSkipped: a swallowed ShouldBeUnique
        // dispatch (PublishPostJob's lock, or any future unique job's)
        // must never be invisible.
        Event::listen(UniqueJobSkipped::class, LogUniqueJobSkipped::class);

        // laravel/socialite ships no generic OpenID Connect driver (only
        // provider-specific ones), so "oidc" is registered here against
        // App\Services\Auth\Socialite\OidcProvider — see that class's
        // docblock for why.
        Socialite::extend('oidc', function (Application $app) {
            /** @var array<string, mixed> $config */
            $config = $app['config']['services.oidc'];

            return new OidcProvider(
                $app['request'],
                $config['client_id'],
                $config['client_secret'],
                $config['redirect'],
                $config['base_url'],
            );
        });
    }
}
