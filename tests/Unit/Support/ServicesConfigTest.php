<?php

use Illuminate\Support\Env;

/*
 * Provider tests set `services.meta.*` at runtime with config([...]), which
 * hides a config file that never produces those keys: PHP keeps only the LAST
 * of two identical keys in an array literal, so a second `'meta' => [...]`
 * block silently dropped `graph_version` and made META_GRAPH_VERSION a no-op.
 * This loads the file the way the framework does.
 *
 * The expected value is read back from the environment instead of being set
 * here: under Docker Compose `.env` is exported as real process variables,
 * which Laravel's immutable Env repository will not let a test override.
 */

it('reads the Graph API version from META_GRAPH_VERSION, defaulting to v26.0', function () {
    $fromEnv = Env::get('META_GRAPH_VERSION');
    $meta = (require config_path('services.php'))['meta'];

    expect($meta)->toHaveKey('graph_version')
        ->and($meta['graph_version'])->toBe(is_string($fromEnv) && $fromEnv !== '' ? $fromEnv : 'v26.0');
});

it('keeps the container poll tuning next to the Graph API version', function () {
    $meta = (require config_path('services.php'))['meta'];

    expect($meta)->toHaveKeys(['graph_version', 'container_poll_max_attempts', 'container_poll_delay_seconds']);
});
