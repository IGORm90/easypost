<?php

use App\Models\Integration;
use App\Models\Organization;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/*
 * A network whose accounts are ExclusiveAccount (TikTok: its refresh token
 * rotates and belongs to the account, so a second organization signing in
 * would invalidate the first one's token and quietly break a channel that
 * was publishing). The second connection is refused, in words, and nothing
 * of the first is touched.
 *
 * Exercised through the callback endpoint, the one place a sign-in becomes a
 * channel. `exclusive-fake` is the test double; `fake` is the control that
 * proves the rule is opt-in per network, not a change to every provider.
 */

/**
 * Starts and completes a connect flow for $org on $provider, as an admin of
 * that organization, and returns the callback response.
 *
 * @return TestResponse<Response>
 */
function connectAccount(Organization $org, string $provider, string $accountId, string $name = 'Channel'): TestResponse
{
    actingAsMember($org, 'ADMIN');
    $state = test()->postJson("/api/integrations/{$provider}/auth-url")->json('state');

    test()->withoutHeader('X-Organization');

    return test()->postJson("/api/integrations/{$provider}/callback", [
        'state' => $state,
        'internal_id' => $accountId,
        'name' => $name,
    ]);
}

function liveChannels(string $provider, string $accountId): int
{
    return Integration::withoutGlobalScope('organization')
        ->where('provider_identifier', $provider)
        ->where('internal_id', $accountId)
        ->count();
}

it('refuses the same account in a second organization, and says why', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();

    connectAccount($orgA, 'exclusive-fake', 'acc-1', 'Original')->assertCreated();
    $original = Integration::withoutGlobalScope('organization')->where('internal_id', 'acc-1')->firstOrFail();
    $token = $original->token;

    $response = connectAccount($orgB, 'exclusive-fake', 'acc-1', 'Intruder');

    $response->assertStatus(409);
    expect($response->json('message'))->toContain('already connected')
        // No second channel, and the first one is exactly as it was: its
        // token was not replaced and its name not overwritten.
        ->and(liveChannels('exclusive-fake', 'acc-1'))->toBe(1)
        ->and($original->fresh()->organization_id)->toBe($orgA->id)
        ->and($original->fresh()->token)->toBe($token)
        ->and($original->fresh()->name)->toBe('Original');
});

it('never tells the second organization which workspace holds the account', function () {
    $orgA = Organization::factory()->create(['name' => 'Rival Workspace Ltd']);
    $orgB = Organization::factory()->create();

    connectAccount($orgA, 'exclusive-fake', 'acc-1')->assertCreated();

    $response = connectAccount($orgB, 'exclusive-fake', 'acc-1');

    expect($response->getContent())->not->toContain('Rival Workspace')
        ->and($response->getContent())->not->toContain($orgA->id);
});

it('lets the organization that holds the account reconnect it', function () {
    $org = Organization::factory()->create();

    connectAccount($org, 'exclusive-fake', 'acc-1', 'First')->assertCreated();
    connectAccount($org, 'exclusive-fake', 'acc-1', 'Renewed')->assertCreated();

    expect(liveChannels('exclusive-fake', 'acc-1'))->toBe(1)
        ->and(Integration::withoutGlobalScope('organization')->where('internal_id', 'acc-1')->first()->name)->toBe('Renewed');
});

it('lets another organization connect the account once the first has disconnected it', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();

    connectAccount($orgA, 'exclusive-fake', 'acc-1')->assertCreated();
    Integration::withoutGlobalScope('organization')->where('internal_id', 'acc-1')->firstOrFail()->delete();

    connectAccount($orgB, 'exclusive-fake', 'acc-1')->assertCreated();

    expect(Integration::withoutGlobalScope('organization')->where('internal_id', 'acc-1')->firstOrFail()->organization_id)->toBe($orgB->id);
});

it('does not mind two organizations holding different accounts', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();

    connectAccount($orgA, 'exclusive-fake', 'acc-1')->assertCreated();
    connectAccount($orgB, 'exclusive-fake', 'acc-2')->assertCreated();

    expect(Integration::withoutGlobalScope('organization')->where('provider_identifier', 'exclusive-fake')->count())->toBe(2);
});

it('leaves every other network as it was: two organizations may still share an account there', function () {
    $orgA = Organization::factory()->create();
    $orgB = Organization::factory()->create();

    connectAccount($orgA, 'fake', 'acc-1')->assertCreated();
    connectAccount($orgB, 'fake', 'acc-1')->assertCreated();

    expect(liveChannels('fake', 'acc-1'))->toBe(2);
});
