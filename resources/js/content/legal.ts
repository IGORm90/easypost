/**
 * The Terms of Service and the Privacy Policy. English only, on purpose: they are
 * public documents shown without a session, so they are plain data here and not
 * in the vue-i18n catalogs (which LocaleParityTest keeps in step across languages).
 *
 * Paragraphs may contain `{operator}`, `{country}`, `{email}` and `{date}`; the
 * values come from utils/legal.ts and LegalDocument fills them in. Keep
 * `LEGAL.updated` in step with any edit made here.
 */
export const LEGAL_COPY = {
    updated: 'Last updated: {date}',
    back: 'Back to the site',
    navLabel: 'Legal documents',
    terms: {
        title: 'Terms of Service',
        intro: 'These Terms govern your use of EasyPost, a service operated by {operator}. By creating an account or using the service you agree to them. If you do not agree, do not use EasyPost.',
        sections: [
            {
                title: 'What EasyPost is',
                body: [
                    'EasyPost is a tool for composing, scheduling and publishing posts to social channels you connect yourself, such as Telegram, Bluesky, Facebook, Instagram, Threads, LinkedIn, Reddit and TikTok. We do not own those channels and are not affiliated with the platforms behind them.',
                ],
            },
            {
                title: 'Your account and workspaces',
                body: [
                    'You must provide accurate information and keep your sign-in details secret. You are responsible for everything done through your account and for the people you invite into your workspace and the role you give them.',
                    'You must be old enough to enter a binding agreement where you live, and in any case at least 16 years old.',
                ],
            },
            {
                title: 'Connecting your channels',
                body: [
                    'When you connect a channel you authorise EasyPost to publish to it on your behalf, and only what you schedule or publish through the service. You may disconnect a channel at any time, which stops further publishing to it.',
                    'Each platform has its own terms and rules, and they apply to you as well. You are responsible for staying within them. A platform may limit, suspend or revoke access at its own discretion, and we are not responsible for that.',
                ],
            },
            {
                title: 'Your content',
                body: [
                    'You keep ownership of everything you upload or write in EasyPost, including text and media. You grant us a limited licence to store, process and transmit it only as needed to run the service for you, including publishing it to the channels you choose.',
                    'You confirm that you have the rights to what you publish and that it does not infringe anyone else\'s rights.',
                ],
            },
            {
                title: 'Acceptable use',
                body: [
                    'You may not use EasyPost to publish unlawful, deceptive, abusive or infringing content, to send spam, to bypass a platform\'s limits or rules, or to harm, overload or probe the service or other people\'s accounts. We may remove content or suspend access if we reasonably believe these rules are broken.',
                ],
            },
            {
                title: 'Plans and payments',
                body: [
                    'EasyPost currently has no online payment system. Plans and limits are assigned by the operator. If paid plans are introduced, their price, billing period and refund terms will be shown before you pay and will apply only from that moment.',
                ],
            },
            {
                title: 'Availability and publishing',
                body: [
                    'We work to publish your posts at the scheduled time, but we cannot guarantee it. Publishing depends on third-party platforms and your connections to them, and may be delayed or fail, for example when a platform is down, rejects a post or a sign-in expires. The service shows the status of each post so that you can react.',
                ],
            },
            {
                title: 'Ending your use',
                body: [
                    'You can stop using EasyPost and delete your account at any time. We may suspend or end your access if you breach these Terms or if the law requires it. What happens to your data afterwards is described in the Privacy Policy.',
                ],
            },
            {
                title: 'Disclaimer and liability',
                body: [
                    'The service is provided as it is and as it is available, without warranties of any kind to the extent the law allows. To the extent the law allows, {operator} is not liable for indirect or consequential loss, lost profit or lost reach, or for what happens on third-party platforms. Nothing in these Terms limits liability that cannot be limited by law.',
                ],
            },
            {
                title: 'Changes to these Terms',
                body: [
                    'We may update these Terms. When a change is material we will tell you by email or inside the app before it applies. If you keep using the service after that, you accept the new version.',
                ],
            },
            {
                title: 'Governing law',
                body: [
                    'These Terms are governed by the law of {country}, and disputes are resolved by the competent courts there, without prejudice to any mandatory consumer rights you have where you live.',
                ],
            },
            {
                title: 'Contact',
                body: ['Questions about these Terms: {email}.'],
            },
        ],
    },
    privacy: {
        title: 'Privacy Policy',
        intro: 'This policy explains what personal data EasyPost collects, why, and what you can do about it. The controller of your data is {operator}.',
        sections: [
            {
                title: 'Information we collect',
                body: [
                    'Account: your name, email address, time zone, language and a hashed password. If you sign in with GitHub, Google or another identity provider, we receive the profile details that provider shares (such as name and email) and its identifier for you.',
                    'Connected channels: the access tokens and account details needed to publish for you, such as the channel name, its identifier and its picture. We never see passwords of the platforms you connect.',
                    'Content: the posts you write, their schedule and settings, comments, tags and the media you upload.',
                    'Messages: what you send us through the feedback form and support.',
                    'Usage: technical data such as IP address, browser and device type, and the pages and actions in the app, recorded in server logs.',
                ],
            },
            {
                title: 'How we use it',
                body: [
                    'We use your data to run the service: to sign you in, to schedule and publish your posts, to show their results, to send notices such as a failed post or a connection that needs renewing, to answer you, to keep the service secure and to fix problems.',
                    'We do not sell your personal data and we do not use it for advertising.',
                ],
            },
            {
                title: 'Channel tokens and security',
                body: [
                    'Channel access tokens are stored encrypted, and traffic between you and the service is encrypted in transit. Access to production data is limited to the people who need it. No system is perfectly secure, so we cannot promise absolute protection, but we use reasonable safeguards and act on problems we find.',
                ],
            },
            {
                title: 'Who we share data with',
                body: [
                    'With the platforms you connect, when you publish: your post content and media go to them, and their own privacy policies govern what they do with it.',
                    'With service providers that host and run EasyPost, such as servers, file storage and email delivery. They process data on our instructions and only to provide those services.',
                    'With authorities, when the law requires it. We do not share your data with third parties for their own marketing.',
                ],
            },
            {
                title: 'Cookies',
                body: [
                    'We use a session cookie to keep you signed in, security cookies that protect forms against forgery, and local storage in your browser to remember your language and theme. We do not use advertising or cross-site tracking cookies.',
                ],
            },
            {
                title: 'Data retention',
                body: [
                    'Account data is kept while your account is active. Channel tokens are kept until you disconnect the channel or delete your account. Posts and media are kept until you delete them. Server logs are kept for a limited period needed for security and troubleshooting.',
                    'When you delete your account we delete your personal data within 30 days, except what we must keep by law.',
                ],
            },
            {
                title: 'Your choices and rights',
                body: [
                    'You can disconnect a channel, delete posts and media, change your profile and delete your account in the app. You can also revoke our access from the settings of each platform you connected.',
                    'You may ask us for access to your data, to correct it, to export it or to delete it, and to object to or restrict some processing. Write to {email}. If you are in a place with a data protection law, such as the EU or the UK, you may also complain to your local authority.',
                ],
            },
            {
                title: 'Children',
                body: [
                    'EasyPost is not intended for people under 16, and we do not knowingly collect their data. If you think a child has given us data, write to us and we will delete it.',
                ],
            },
            {
                title: 'International transfers',
                body: [
                    'Our providers and the platforms you connect may process data in other countries. Where the law requires it, we rely on appropriate safeguards for such transfers.',
                ],
            },
            {
                title: 'Changes to this policy',
                body: [
                    'We may update this policy. When a change is material we will tell you by email or inside the app. The date at the top shows when it was last changed.',
                ],
            },
            {
                title: 'Contact',
                body: ['Questions or requests about your data: {email}.'],
            },
        ],
    },
} as const;
