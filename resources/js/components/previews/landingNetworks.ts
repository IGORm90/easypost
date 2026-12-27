/**
 * The networks the public landing page names, and what it says about each.
 *
 * It lives here and not in content/landing.ts because every entry is keyed by a
 * provider's identifier, and components/previews/ is the only directory
 * providerIsolation.spec.ts lets those appear in. The page itself never names a
 * network: it loops over these lists and draws each mark through
 * resolveProviderIcon().
 *
 * The page has no session, so it cannot ask GET /api/providers (that answer
 * depends on the organization). Which list a network belongs to is therefore an
 * editorial decision made here: `AVAILABLE` means that any new customer can
 * connect it today. A network still restricted to test organizations
 * (SOCIAL_RESTRICTED_PROVIDERS), or one without credentials on the production
 * install, belongs in `UPCOMING`. Moving one is a single edit, and
 * landingNetworks.spec.ts fails if a network from config/social.php is in
 * neither list or a character limit no longer matches the provider's own.
 */
export interface UpcomingNetwork {
    id: string;
    name: string;
}

export interface AvailableNetwork extends UpcomingNetwork {
    /** What the network accepts, in a few words, for its card. */
    about: string;
    /** How the example post is adapted for this network. */
    variant: string;
    maxCharacters: number;
}

export const AVAILABLE_NETWORKS: readonly AvailableNetwork[] = [
    {
        id: 'telegram',
        name: 'Telegram',
        about: 'Channels: text, photos and video, threads',
        variant: 'Full text and six photos',
        maxCharacters: 4096,
    },
    {
        id: 'bluesky',
        name: 'Bluesky',
        about: 'Profiles: text, up to 4 photos, threads',
        variant: 'Cut down to one line',
        maxCharacters: 300,
    },
    {
        id: 'meta-threads',
        name: 'Threads',
        about: 'Profiles: text, a photo or a video, threads',
        variant: 'Opens with a question',
        maxCharacters: 500,
    },
    {
        id: 'linkedin',
        name: 'LinkedIn',
        about: 'Personal profiles: text, photos or a video',
        variant: 'The story behind the studio',
        maxCharacters: 3000,
    },
    {
        id: 'tiktok',
        name: 'TikTok',
        // True until TikTok audits the app (TIKTOK_AUDITED). Drop the second half,
        // and the matching answer in content/landing.ts, once it has.
        about: 'Video, in private mode for now',
        variant: 'A video with a caption',
        maxCharacters: 2200,
    },
];

export const UPCOMING_NETWORKS: readonly UpcomingNetwork[] = [
    { id: 'facebook-page', name: 'Facebook Pages' },
    { id: 'instagram', name: 'Instagram' },
    { id: 'reddit', name: 'Reddit' },
];
