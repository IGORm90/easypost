<?php

namespace App\Social\Providers;

use App\Social\Exceptions\ProviderPermanentException;
use Closure;
use Illuminate\Http\Client\Response;

/**
 * The one piece of the three Meta-backed providers (Facebook Page,
 * Instagram, Threads — Block 5) that is genuinely shared: how a Graph
 * API URL is built, and the one place a Graph call is sent
 * (`call()`, via ProviderCall with the MetaGraphErrors adapter). The
 * token-exchange step stays out of shared code (UsesOAuth2Pkce's
 * docblock explains why: different hosts, different grant param names,
 * different client auth).
 *
 * Threads lives on a different host (`graph.threads.net`, not
 * `graph.facebook.com`) but answers with the same envelope shape, which
 * is why `graphHost()` is overridable rather than a fixed constant.
 */
trait UsesMetaGraph
{
    /**
     * Meta retires Graph versions on a fixed schedule, so the version is
     * operator config (`META_GRAPH_VERSION`) rather than a literal: bumping
     * it must not need a deploy of code. Threads versions its API
     * independently of the main Graph API (`v1.0`), so this is overridable
     * the same way `graphHost()` is.
     */
    protected function graphVersion(): string
    {
        $version = config('services.meta.graph_version');

        return is_string($version) && $version !== '' ? $version : 'v26.0';
    }

    /**
     * The Facebook Login dialog lives on www.facebook.com but is versioned
     * exactly like the Graph API, so it follows the same setting.
     */
    protected function facebookDialogUrl(): string
    {
        return 'https://www.facebook.com/'.$this->graphVersion().'/dialog/oauth';
    }

    /**
     * The display host a subclass' Graph calls target. Facebook Page and
     * Instagram share graph.facebook.com; ThreadsProvider overrides this
     * to graph.threads.net.
     */
    protected function graphHost(): string
    {
        return 'graph.facebook.com';
    }

    protected function graphUrl(string $path): string
    {
        return 'https://'.$this->graphHost().'/'.$this->graphVersion().'/'.ltrim($path, '/');
    }

    /**
     * The `config()` key prefix a provider's credentials live under, e.g.
     * `services.instagram`.
     */
    abstract protected function configPrefix(): string;

    /**
     * Every Graph call goes through here: the request closure is built by
     * the provider with `http()`/`uploadHttp()`, and ProviderCall owns the
     * rest (transport errors, redirect refusal, Graph's error envelope via
     * MetaGraphErrors, decoding).
     *
     * @param  Closure(): Response  $call
     * @return array<string, mixed>
     */
    private function call(Closure $call, string $context): array
    {
        return (new ProviderCall($this->name(), new MetaGraphErrors($this->name(), $this->extraAuthErrorCodes())))->json($call, $context);
    }

    /**
     * Top-level Graph error codes that, for this network only, also mean the
     * credential no longer works (see MetaGraphErrors).
     *
     * @return list<int>
     */
    protected function extraAuthErrorCodes(): array
    {
        return [];
    }

    /**
     * Implements ReportsConfiguration for every provider composing this
     * trait: usable only when the operator has put every key from
     * `requiredConfigKeys()` in `.env`.
     */
    public function isConfigured(): bool
    {
        foreach ($this->requiredConfigKeys() as $key) {
            $value = config("{$this->configPrefix()}.{$key}");

            if (! is_string($value) || $value === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * The app credentials every Meta provider needs; one that also needs
     * something else (Instagram's login configuration id) extends the list.
     *
     * @return list<string>
     */
    protected function requiredConfigKeys(): array
    {
        return ['client_id', 'client_secret'];
    }

    private function requireConfig(string $key): string
    {
        $value = config("{$this->configPrefix()}.{$key}");

        if (! is_string($value) || $value === '') {
            throw new ProviderPermanentException("{$this->name()} is not configured: missing {$this->configPrefix()}.{$key}.");
        }

        return $value;
    }
}
