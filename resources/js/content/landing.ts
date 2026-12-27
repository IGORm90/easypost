/**
 * The landing page's copy. English only, on purpose: the landing page is the one
 * surface that is not translated (the language is chosen inside the app, after
 * sign-in), so its text lives here as plain data instead of in the vue-i18n
 * catalogs, where LocaleParityTest would demand a Russian twin for every key.
 *
 * What the page says about each network is in
 * components/previews/landingNetworks.ts, the only place provider identifiers
 * may appear.
 *
 * `app` and `calendar` repeat the few strings the page borrows from the app's
 * own catalogs: those follow the visitor's interface language, and the landing
 * page must not.
 */
export const LANDING = {
    nav: {
        label: 'Sections',
        features: 'Features',
        channels: 'Channels',
        plans: 'Plans',
        faq: 'FAQ',
        login: 'Sign in',
        signup: 'Create account',
        openApp: 'Open calendar',
    },
    hero: {
        title: 'One post for all your channels',
        lead: 'Write it once, adjust it for each network and pick a time. EasyPost publishes it for you.',
        cta: 'Create account',
        ctaApp: 'Open calendar',
        note: (channels: number, posts: number) => `The Free plan covers ${channels} channels and ${posts} posts a month`,
    },
    mockup: {
        label: 'The EasyPost calendar: a row per channel across the days of the week, with posts in different states',
        week: 'Dec 28 – Jan 3',
        days: ['Mon 28', 'Tue 29', 'Wed 30', 'Thu 31', 'Fri 1', 'Sat 2', 'Sun 3'],
        states: {
            DRAFT: 'Draft',
            SCHEDULED: 'Scheduled',
            QUEUE: 'Publishing',
            PUBLISHED: 'Published',
            ERROR: 'Failed',
        },
        sidebar: {
            calendar: 'Calendar',
            channels: 'Channels',
            media: 'Media library',
            team: 'Team',
        },
    },
    features: {
        variants: {
            title: 'One text, a version for every network',
            body: 'Write the shared post, then change it only where you need to: shorter for one network, more formal for another. Limits are counted as you type.',
            link: 'See the available networks',
            example: 'Our studio is open to everyone this Saturday, 11 to 5. No booking needed.',
            limit: (characters: number) => `up to ${characters}`,
        },
        slots: {
            title: 'The right time is already there',
            body: 'Set the posting hours for a channel once, and the editor suggests the nearest free slots. You can also enter your own time, repeat a post or publish it right away.',
            heading: 'When to publish',
            times: ['Mon 18:00', 'Tue 10:00', 'Tue 18:00', 'Wed 12:30', 'Thu 10:00', 'Fri 18:00'],
            goesOut: 'Goes out',
        },
        statuses: {
            title: 'See what went out and what didn\'t',
            body: 'Every post has a status, and failed ones are gathered in a single list. You find out about a problem before your followers do.',
            posts: {
                week: 'Studio hours this week',
                question: 'Ever wanted to try a pottery wheel?',
                openDay: 'Open day on Saturday',
                story: 'How we grew from a single wheel',
            },
        },
    },
    channels: {
        title: 'Where you can publish',
        lead: 'Connect these networks today. More are on the way.',
        soon: 'Coming soon',
    },
    plans: {
        title: 'Plans',
        // The limits are config/plans.php's, checked by landingNetworks.spec.ts. No
        // prices: none are decided, and the app has no billing.
        items: [
            { name: 'Free', audience: 'To try it out', channels: 2, postsPerMonth: 30, mediaMb: 200 },
            { name: 'Standard', audience: 'For your own business', channels: 10, postsPerMonth: 500, mediaMb: 5000 },
            { name: 'Pro', audience: 'For agencies and teams', channels: 50, postsPerMonth: null, mediaMb: 50000 },
        ],
        channels: (count: number) => `${count} channels`,
        posts: (count: number | null) => (count === null ? 'Unlimited posts' : `${count} posts a month`),
        media: (mb: number) => `${mb >= 1000 ? `${mb / 1000} GB` : `${mb} MB`} of media`,
    },
    faq: {
        title: 'Questions and answers',
        items: [
            {
                q: 'Why is TikTok in private mode?',
                a: 'Until TikTok has reviewed our app, videos published through it are visible only to their author. The restriction is lifted after the review.',
            },
            {
                q: 'Do I have to share my social media passwords?',
                a: 'No. Telegram posts go out through your own bot, Bluesky uses a separate app password, and you sign in to the other networks on their own sites. Access tokens are stored encrypted.',
            },
            {
                q: 'Can each network get a different text?',
                a: 'Yes. There is one shared text, and you can change it for any channel without affecting the others.',
            },
            {
                q: 'What happens if a post fails to publish?',
                a: 'The calendar marks it as “Publishing failed”, and the post appears in the list of errors.',
            },
            {
                q: 'Can I keep several clients apart?',
                a: 'Yes. Give each client an organization of its own: channels, posts and media are never visible in another one.',
            },
        ],
    },
    cta: {
        title: 'Plan next week today',
        button: 'Create account',
        buttonApp: 'Open calendar',
    },
    footer: {
        copyright: (year: number) => `© ${year} EasyPost`,
        legal: 'Legal',
        terms: 'Terms of Service',
        privacy: 'Privacy Policy',
    },
    app: {
        name: 'EasyPost',
    },
    calendar: {
        state: {
            DRAFT: 'Draft',
            SCHEDULED: 'Scheduled',
            QUEUE: 'Publishing',
            PUBLISHED: 'Published',
            ERROR: 'Publishing failed',
        },
    },
} as const;
