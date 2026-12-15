<?php

use App\Models\Integration;
use App\Support\OrganizationContext;
use Illuminate\Support\Facades\Http;

/*
 * `post:delete` — operator tool that removes one published post from its
 * network. Born from Meta's Threads app review, which wants a real
 * `threads_delete` call before the permission can leave testing mode. Like
 * every console command it runs with NO OrganizationContext, so it must
 * find the channel across tenants.
 */

beforeEach(function () {
    OrganizationContext::clear();
    Http::preventStrayRequests();
});

afterEach(function () {
    OrganizationContext::clear();
});

it('deletes the post on the channel\'s network', function () {
    Http::fake(['graph.threads.com/v1.0/9001*' => Http::response(['success' => true, 'deleted_id' => '9001'])]);
    $integration = Integration::factory()->create(['provider_identifier' => 'meta-threads', 'token' => 'threads-token']);

    $this->artisan('post:delete', ['integration' => $integration->id, 'release' => '9001'])
        ->expectsOutputToContain('9001')
        ->assertSuccessful();

    Http::assertSent(fn ($request) => $request->method() === 'DELETE'
        && str_starts_with($request->url(), 'https://graph.threads.com/v1.0/9001'));
});

it('fails without a request when the channel does not exist', function () {
    $this->artisan('post:delete', ['integration' => 'no-such-channel', 'release' => '9001'])->assertFailed();

    Http::assertNothingSent();
});

it('fails without a request when the provider cannot delete posts', function () {
    $integration = Integration::factory()->create(['provider_identifier' => 'fake']);

    $this->artisan('post:delete', ['integration' => $integration->id, 'release' => '9001'])->assertFailed();

    Http::assertNothingSent();
});

it('reports the network\'s refusal and exits non-zero', function () {
    Http::fake(['graph.threads.com/*' => Http::response(['error' => ['message' => 'Missing permission threads_delete', 'code' => 10]], 403)]);
    $integration = Integration::factory()->create(['provider_identifier' => 'meta-threads']);

    $this->artisan('post:delete', ['integration' => $integration->id, 'release' => '9001'])
        ->expectsOutputToContain('refused to delete [9001]')
        ->assertFailed();
});

it('fails cleanly when the channel names a provider that is no longer registered', function () {
    $integration = Integration::factory()->create(['provider_identifier' => 'retired-network']);

    $this->artisan('post:delete', ['integration' => $integration->id, 'release' => '9001'])
        ->expectsOutputToContain('retired-network')
        ->assertFailed();

    Http::assertNothingSent();
});
