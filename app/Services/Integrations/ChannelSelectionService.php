<?php

namespace App\Services\Integrations;

use App\Models\Organization;
use App\Models\User;
use App\Services\Integrations\Exceptions\ChannelSelectionExpiredException;
use App\Services\Integrations\Exceptions\ChannelSelectionForbiddenException;
use App\Social\Dto\AuthResultDto;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * Holds the sign-in credential between the callback and the user's choice
 * of channels, for networks where one sign-in yields several possible
 * channels (RequiresChannelSelection).
 *
 * The same shape of trust as OAuthStateService, deliberately: a random
 * opaque id, a ten-minute lifetime, and a binding to the user, the
 * organization and the provider that started it, so a leaked id cannot be
 * used by anyone else or through another network's route. The one
 * difference is what it guards: the entry holds a live access token, so
 * the payload is encrypted before it reaches the cache (Redis is not a
 * place for a bearer token in plain text) and holds nothing but the
 * credential. Page-level tokens are never stored here: they are fetched
 * again at `select` time.
 *
 * `resolve()` does NOT consume the entry. A failed select (an unavailable
 * value, a plan limit) must leave the choice open so the user can change
 * the ticks; only `forget()` after a success ends it.
 */
class ChannelSelectionService
{
    private const int TTL_SECONDS = 600;

    private const string CACHE_PREFIX = 'integration_selection:';

    public function begin(Organization $organization, User $user, string $provider, AuthResultDto $auth): string
    {
        $id = Str::random(64);

        Cache::put(self::key($id), Crypt::encryptString((string) json_encode([
            'organization_id' => $organization->id,
            'user_id' => $user->id,
            'provider' => $provider,
            'auth' => [
                'internal_id' => $auth->internalId,
                'name' => $auth->name,
                'token' => $auth->token,
                'refresh_token' => $auth->refreshToken,
                'expires_at' => $auth->expiresAt?->toIso8601String(),
                'picture' => $auth->picture,
                'settings' => $auth->settings,
            ],
        ])), self::TTL_SECONDS);

        return $id;
    }

    /**
     * @throws ChannelSelectionExpiredException when the id is unknown, expired or already used
     * @throws ChannelSelectionForbiddenException when it belongs to another user or provider
     */
    public function resolve(string $id, User $user, string $provider): PendingChannelSelection
    {
        $stored = Cache::get(self::key($id));

        if (! is_string($stored)) {
            throw new ChannelSelectionExpiredException('This selection has expired. Start the connection again.');
        }

        try {
            $payload = json_decode(Crypt::decryptString($stored), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|\JsonException) {
            throw new ChannelSelectionExpiredException('This selection has expired. Start the connection again.');
        }

        if (($payload['user_id'] ?? null) !== $user->id || ($payload['provider'] ?? null) !== $provider) {
            throw new ChannelSelectionForbiddenException('This selection does not belong to you.');
        }

        $organization = Organization::query()->find($payload['organization_id'] ?? null);

        if (! $organization instanceof Organization) {
            throw new ChannelSelectionExpiredException('This selection has expired. Start the connection again.');
        }

        $auth = $payload['auth'];

        return new PendingChannelSelection($organization, new AuthResultDto(
            internalId: $auth['internal_id'],
            name: $auth['name'],
            token: $auth['token'],
            refreshToken: $auth['refresh_token'],
            expiresAt: $auth['expires_at'] !== null ? CarbonImmutable::parse($auth['expires_at']) : null,
            picture: $auth['picture'],
            settings: $auth['settings'],
        ));
    }

    public function forget(string $id): void
    {
        Cache::forget(self::key($id));
    }

    private static function key(string $id): string
    {
        return self::CACHE_PREFIX.$id;
    }
}
