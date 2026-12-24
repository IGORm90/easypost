import { mount } from '@vue/test-utils';
import ChannelCard from '../ChannelCard.vue';
import { i18n } from '../../../i18n';
import { resolveProviderIcon } from '../../previews/registry';
import type { Integration } from '../../../stores/integrations';

const integration: Integration = {
    id: 'int-1',
    provider_identifier: 'telegram',
    name: 'Release notes',
    picture: null,
    profile: null,
    settings: null,
    customer_name: null,
    group_name: null,
    disabled: false,
    refresh_needed: false,
    created_at: '2026-09-01T00:00:00Z',
    updated_at: '2026-09-01T00:00:00Z',
};

function mountCard(overrides: Partial<Integration> = {}) {
    return mount(ChannelCard, { props: { integration: { ...integration, ...overrides }, provider: undefined } });
}

beforeEach(() => {
    i18n.global.locale.value = 'en';
});

it('shows the channel avatar the provider returned', () => {
    const w = mountCard({ picture: 'https://example.test/avatar.png' });

    expect(w.get('img').attributes('src')).toBe('https://example.test/avatar.png');
    expect(w.findComponent(resolveProviderIcon(integration.provider_identifier)).exists()).toBe(false);
});

it('falls back to the network brand mark when the channel has no avatar', () => {
    // Was a single-letter monogram, which said nothing a reader could
    // use — every Telegram channel showed the same "T".
    const w = mountCard({ picture: null });

    expect(w.find('img').exists()).toBe(false);
    expect(w.findComponent(resolveProviderIcon(integration.provider_identifier)).exists()).toBe(true);
});

it('still renders a channel whose network this build no longer ships', () => {
    const w = mountCard({ provider_identifier: 'some-removed-network', picture: null });

    expect(w.findComponent(resolveProviderIcon('some-removed-network')).exists()).toBe(true);
    expect(w.text()).toContain('Release notes');
});

// «Срок входа»: a sign-in only a reconnect can renew is announced on the
// card for its last 7 days, with the same Reconnect action a broken
// channel gets — so the user renews it before a post fails, not after.
describe('a sign-in that is about to expire', () => {
    beforeEach(() => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-24T12:00:00Z'));
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('says how many days are left and offers to reconnect', async () => {
        const w = mountCard({ login_expires_at: '2026-12-27T12:00:00Z' });

        expect(w.get('[data-test="login-expires"]').text()).toBe('Days until the sign-in expires: 3');

        const reconnect = w.findAll('button').find((button) => button.text() === 'Reconnect');
        expect(reconnect).toBeDefined();
        await reconnect!.trigger('click');
        expect(w.emitted('reconnect')).toHaveLength(1);
    });

    it('stays quiet while the expiry is further out than a week', () => {
        const w = mountCard({ login_expires_at: '2027-01-20T12:00:00Z' });

        expect(w.find('[data-test="login-expires"]').exists()).toBe(false);
        expect(w.findAll('button').some((button) => button.text() === 'Reconnect')).toBe(false);
    });

    it('leaves an already expired sign-in to the reconnect-needed state', () => {
        const w = mountCard({ login_expires_at: '2026-12-20T12:00:00Z', refresh_needed: true });

        expect(w.find('[data-test="login-expires"]').exists()).toBe(false);
        expect(w.findAll('button').filter((button) => button.text() === 'Reconnect')).toHaveLength(1);
    });
});
