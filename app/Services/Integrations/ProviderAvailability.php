<?php

namespace App\Services\Integrations;

use App\Social\Contracts\ReportsConfiguration;
use App\Social\Contracts\SocialProviderInterface;

/**
 * Decides which providers an organization may see and connect.
 *
 * Two independent gates, both generic (nothing here knows a network's
 * name; the lists come from config/social.php):
 *
 *  - configuration: a provider that implements ReportsConfiguration and
 *    reports false is unavailable to everyone;
 *  - restriction: a provider named in `social.restricted_providers` is
 *    available only to the organizations in `social.restricted_organizations`.
 *    An app in a network's development mode lets only its own testers
 *    connect, so showing the card to anyone else just produces a provider
 *    error. With no organization (`null`) a restricted provider is
 *    unavailable: the check fails closed.
 *
 * Every entry point asks this (the catalogue, auth-url, callback), so the
 * restriction is enforced on the server and not only by a hidden card.
 */
final class ProviderAvailability
{
    public function isAvailable(SocialProviderInterface $provider, ?string $organizationId): bool
    {
        if ($provider instanceof ReportsConfiguration && ! $provider->isConfigured()) {
            return false;
        }

        if (! in_array($provider->identifier(), $this->restrictedProviders(), true)) {
            return true;
        }

        return $organizationId !== null && in_array($organizationId, $this->allowedOrganizations(), true);
    }

    /**
     * @return list<string>
     */
    private function restrictedProviders(): array
    {
        return $this->stringList(config('social.restricted_providers'));
    }

    /**
     * @return list<string>
     */
    private function allowedOrganizations(): array
    {
        return $this->stringList(config('social.restricted_organizations'));
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }
}
