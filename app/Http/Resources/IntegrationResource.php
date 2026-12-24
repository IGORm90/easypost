<?php

namespace App\Http\Resources;

use App\Models\Integration;
use App\Social\Contracts\SupportsRefresh;
use App\Social\ProviderRegistry;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin Integration
 *
 * Deliberately whitelists fields rather than spreading `toArray()`/casting
 * the model wholesale: `token`/`refresh_token` are never referenced here
 * at all, so this resource cannot leak them even if `Integration::$hidden`
 * were ever removed or bypassed — see IntegrationApiTest's
 * "GET /api/integrations never exposes token/refresh_token" case, which
 * asserts against this endpoint's actual HTTP response, not the model.
 */
class IntegrationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'provider_identifier' => $this->provider_identifier,
            'name' => $this->name,
            'picture' => $this->picture,
            'profile' => $this->profile,
            'settings' => $this->settings,
            'customer_name' => $this->customer_name,
            'group_name' => $this->group_name,
            'disabled' => $this->disabled,
            'refresh_needed' => $this->refresh_needed,
            'login_expires_at' => $this->loginExpiresAt(),
            'time_slots' => $this->whenLoaded(
                'timeSlots',
                fn () => $this->timeSlots->pluck('minutes_from_week_start')->values(),
            ),
            'created_at' => $this->created_at,
            'updated_at' => $this->updated_at,
        ];
    }

    /**
     * When this channel's sign-in runs out and only a reconnect can renew
     * it (GLOSSARY: «Срок входа») — null for a channel whose provider
     * refreshes its token silently (SupportsRefresh), because warning the
     * user about an expiry the app handles itself would be a false alarm,
     * and null when the expiry is unknown. Decided by instanceof, never a
     * provider name.
     */
    private function loginExpiresAt(): ?string
    {
        if ($this->token_expires_at === null) {
            return null;
        }

        $providers = app(ProviderRegistry::class);

        if (! $providers->has($this->provider_identifier)
            || $providers->get($this->provider_identifier) instanceof SupportsRefresh) {
            return null;
        }

        return $this->token_expires_at->toJSON();
    }
}
