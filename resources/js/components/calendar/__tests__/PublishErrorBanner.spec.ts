import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import PublishErrorBanner from '../PublishErrorBanner.vue';
import { i18n } from '../../../i18n';

const get = vi.fn();
const post = vi.fn();

vi.mock('../../../api/client', () => ({
    api: {
        get: (...args: unknown[]) => get(...args),
        post: (...args: unknown[]) => post(...args),
    },
}));

const RANGE = { from: '2026-09-01', to: '2026-09-30' };

function failure(overrides: Record<string, unknown> = {}) {
    return {
        id: 'grp-1',
        publish_date: '2026-09-10T09:00:00Z',
        error: 'Publishing failed on 1 of 2 channels.',
        channels: [
            { integration: { id: 'int-1', name: 'Marketing feed' }, error: 'channel_not_found' },
        ],
        ...overrides,
    };
}

async function mountBanner(range: { from: string; to: string } | null = RANGE) {
    setActivePinia(createPinia());

    const wrapper = mount(PublishErrorBanner, {
        props: { range },
        global: { plugins: [i18n] },
    });

    await flushPromises();

    return wrapper;
}

beforeEach(() => {
    get.mockReset();
    post.mockReset();
    get.mockResolvedValue({ data: [failure()] });
    post.mockResolvedValue({ data: {} });
});

/*
 * docs/ACCEPTANCE.md §8 instructs a human to find a failed post in the UI
 * and click retry. Both endpoints existed since Task 32 and had zero
 * callers anywhere in the SPA, so the step could not be performed at all
 * — final review, batch 4 (coverage and gates).
 */
it('asks only about the range the calendar is showing', async () => {
    await mountBanner();

    expect(get).toHaveBeenCalledWith('/posts/errors', { params: RANGE });
});

it('does not ask before the calendar has reported a range', async () => {
    await mountBanner(null);

    expect(get).not.toHaveBeenCalled();
});

it('shows the group reason and the per-channel detail', async () => {
    const w = await mountBanner();

    // Both, not either: "which post failed" and "which of its channels"
    // are different questions, and a partially-failed group needs both.
    expect(w.text()).toContain('Publishing failed on 1 of 2 channels.');
    expect(w.text()).toContain('Marketing feed');
    expect(w.text()).toContain('channel_not_found');
});

it('says something readable when no reason was recorded', async () => {
    get.mockResolvedValue({ data: [failure({ error: null, channels: [{ integration: { id: 'i', name: 'X' }, error: null }] })] });

    const w = await mountBanner();

    expect(w.text()).toContain(i18n.global.t('calendar.errors.unknownReason'));
});

it('renders nothing at all when there are no failures', async () => {
    get.mockResolvedValue({ data: [] });

    const w = await mountBanner();

    expect(w.find('[data-test="publish-error-banner"]').exists()).toBe(false);
});

it('retries the group and tells the page to refresh', async () => {
    const w = await mountBanner();

    await w.get('[data-test="retry-grp-1"]').trigger('click');
    await flushPromises();

    expect(post).toHaveBeenCalledWith('/posts/grp-1/retry');
    expect(w.emitted('retried')).toHaveLength(1);
    // Dropped locally so a second click cannot re-send while the page
    // reload is still in flight.
    expect(w.find('[data-test="retry-grp-1"]').exists()).toBe(false);
});

it('explains a 409 as "no longer retryable", not as a generic failure', async () => {
    post.mockRejectedValue({ isAxiosError: true, response: { status: 409 } });

    const w = await mountBanner();

    await w.get('[data-test="retry-grp-1"]').trigger('click');
    await flushPromises();

    expect(w.get('[data-test="retry-error"]').text()).toBe(i18n.global.t('calendar.errors.retryConflict'));
    expect(w.emitted('retried')).toBeUndefined();
});

it('keeps the calendar usable when the error list itself cannot be loaded', async () => {
    // This banner annotates the calendar; a calendar that loaded fine
    // must not be replaced by an error because its annotation failed.
    get.mockRejectedValue(new Error('errors endpoint is down'));

    const w = await mountBanner();

    expect(w.find('[data-test="publish-error-banner"]').exists()).toBe(false);
});

/*
 * Closing the banner is remembered by the server, organisation-wide: the "×"
 * stamps the failures it showed (`error_dismissed_at`), and the banner only
 * ever lists failures that carry no stamp. A failure that arrives later has no
 * stamp and so brings the banner back on its own.
 */
it('offers a way to close the banner', async () => {
    const w = await mountBanner();

    expect(w.get('[data-test="dismiss-publish-errors"]').attributes('aria-label')).toBe(
        i18n.global.t('ui.close'),
    );
});

it('tells the server which failures were on screen and hides the banner', async () => {
    get.mockResolvedValue({ data: [failure({ id: 'grp-1' }), failure({ id: 'grp-2' })] });

    const w = await mountBanner();

    await w.get('[data-test="dismiss-publish-errors"]').trigger('click');
    await flushPromises();

    expect(post).toHaveBeenCalledWith('/posts/errors/dismiss', { ids: ['grp-1', 'grp-2'] });
    expect(w.find('[data-test="publish-error-banner"]').exists()).toBe(false);
});

it('does not render failures that were already dismissed', async () => {
    get.mockResolvedValue({
        data: [failure({ id: 'grp-1', error_dismissed_at: '2026-09-11T08:00:00Z' })],
    });

    const w = await mountBanner();

    // Not even an empty shell: a banner about nothing unread is just noise.
    expect(w.find('[data-test="publish-error-banner"]').exists()).toBe(false);
});

it('shows only the unread failures and dismisses only those', async () => {
    get.mockResolvedValue({
        data: [
            failure({ id: 'old', error_dismissed_at: '2026-09-11T08:00:00Z' }),
            failure({ id: 'new', error: 'Publishing failed on the new post.' }),
        ],
    });

    const w = await mountBanner();

    expect(w.text()).toContain('Publishing failed on the new post.');
    expect(w.text()).not.toContain('Publishing failed on 1 of 2 channels.');

    await w.get('[data-test="dismiss-publish-errors"]').trigger('click');
    await flushPromises();

    // The read one is not re-sent: only what the person actually saw.
    expect(post).toHaveBeenCalledWith('/posts/errors/dismiss', { ids: ['new'] });
});

it('comes back for a failure that arrives after the banner was closed', async () => {
    get.mockResolvedValue({ data: [failure({ id: 'grp-1' })] });
    const w = await mountBanner();

    await w.get('[data-test="dismiss-publish-errors"]').trigger('click');
    await flushPromises();
    expect(w.find('[data-test="publish-error-banner"]').exists()).toBe(false);

    // The calendar moves; the server now also reports a failure nobody has seen.
    get.mockResolvedValue({
        data: [
            failure({ id: 'grp-1', error_dismissed_at: '2026-09-11T08:00:00Z' }),
            failure({ id: 'grp-2', error: 'A brand new failure.' }),
        ],
    });
    await w.setProps({ range: { from: '2026-10-01', to: '2026-10-31' } });
    await flushPromises();

    expect(w.find('[data-test="publish-error-banner"]').exists()).toBe(true);
    expect(w.text()).toContain('A brand new failure.');
});

it('still closes the banner when remembering that on the server fails', async () => {
    // Worst case the banner shows again on the next load; a "×" that does
    // nothing would be worse.
    post.mockRejectedValue(new Error('network down'));

    const w = await mountBanner();

    await w.get('[data-test="dismiss-publish-errors"]').trigger('click');
    await flushPromises();

    expect(w.find('[data-test="publish-error-banner"]').exists()).toBe(false);
});
