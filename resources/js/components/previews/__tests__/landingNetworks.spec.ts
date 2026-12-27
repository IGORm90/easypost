import { readFileSync } from 'node:fs';
import { LANDING } from '../../../content/landing';
import { AVAILABLE_NETWORKS, UPCOMING_NETWORKS } from '../landingNetworks';

/**
 * The landing page is static copy about facts that live in PHP. Nothing else
 * would notice a network added to config/social.php and never announced, or a
 * character limit that changed under the page, so these read the PHP itself
 * (the way palette.spec.ts reads color.md).
 */
const providers = new Map(
    [...readFileSync('config/social.php', 'utf8').matchAll(/'([a-z-]+)' => (\w+Provider)::class/g)].map((match) => [match[1], match[2]]),
);

it('places every network the backend ships in exactly one of the two lists', () => {
    const listed = [...AVAILABLE_NETWORKS, ...UPCOMING_NETWORKS].map((network) => network.id);

    expect(providers.size).toBeGreaterThan(5);
    expect([...listed].sort()).toEqual([...providers.keys()].sort());
});

it('quotes the character limit the provider enforces', () => {
    for (const network of AVAILABLE_NETWORKS) {
        const source = readFileSync(`app/Social/Providers/${providers.get(network.id)}.php`, 'utf8');
        const limit = source.match(/maxCharacters: ([\d_]+)/)?.[1].replaceAll('_', '');

        expect(network.maxCharacters, network.id).toBe(Number(limit));
    }
});

it('quotes the limits of config/plans.php', () => {
    const plans = [
        ...readFileSync('config/plans.php', 'utf8').matchAll(
            /'name' => '(\w+)',\s*'limits' => \['channels' => (\w+), 'posts_per_month' => (\w+), 'media_storage_mb' => (\w+)\]/g,
        ),
    ].map(([, name, channels, posts, media]) => ({
        name,
        channels: Number(channels),
        postsPerMonth: posts === 'null' ? null : Number(posts),
        mediaMb: Number(media),
    }));

    expect(plans).toHaveLength(3);
    expect(LANDING.plans.items.map(({ name, channels, postsPerMonth, mediaMb }) => ({ name, channels, postsPerMonth, mediaMb }))).toEqual(plans);
});
