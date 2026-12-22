import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import Feedback from '../Feedback.vue';
import en from '../../../i18n/en.json';

/**
 * The operator's feedback list. What it has to get right:
 *
 *  - It opens on the messages that still need attention ("New"), with
 *    "All" one click away — a list of everything ever sent would bury them.
 *  - The row only carries a start of the text; the whole message and the
 *    attached files are fetched when it is opened, because the file links
 *    are signed per request and short-lived.
 *  - Marking a message handled is a manual, reversible toggle.
 */
const get = vi.fn();
const patch = vi.fn();

vi.mock('../../../api/client', () => ({
    api: {
        get: (...args: unknown[]) => get(...args),
        patch: (...args: unknown[]) => patch(...args),
    },
}));

vi.mock('../../../layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));

interface Row {
    id: string;
    author_name: string;
    author_email: string;
    organization: string | null;
    status: 'NEW' | 'HANDLED';
    excerpt: string;
    attachments_count: number;
    created_at: string;
}

function row(overrides: Partial<Row> = {}): Row {
    return {
        id: 'f-1',
        author_name: 'Dana Levin',
        author_email: 'dana@example.test',
        organization: 'Newsroom',
        status: 'NEW',
        excerpt: 'The calendar is slow.',
        attachments_count: 2,
        created_at: '2026-12-01T10:00:00.000000Z',
        ...overrides,
    };
}

function detail(overrides: Record<string, unknown> = {}) {
    return {
        ...row(),
        body: 'The calendar is slow when I scroll.',
        attachments: [
            { id: 'a-1', mime: 'image/png', size_bytes: 2048, original_filename: 'shot.png', url: 'https://files.test/shot.png?sig=1' },
            { id: 'a-2', mime: 'video/mp4', size_bytes: 4096, original_filename: 'clip.mp4', url: 'https://files.test/clip.mp4?sig=2' },
        ],
        ...overrides,
    };
}

function respond(rows: Row[], meta: Partial<{ current_page: number; last_page: number }> = {}, detailOverrides: Record<string, unknown> = {}) {
    get.mockImplementation((url: string) => {
        if (url === '/admin/feedback') {
            return Promise.resolve({ data: { data: rows, meta: { current_page: 1, last_page: 1, ...meta } } });
        }

        return Promise.resolve({ data: { data: detail(detailOverrides) } });
    });
}

beforeEach(() => {
    setActivePinia(createPinia());
    get.mockReset();
    patch.mockReset();
    respond([row()]);
});

async function mountPage() {
    const w = mount(Feedback, { attachTo: document.body });
    await flushPromises();

    return w;
}

async function openFirst(w: Awaited<ReturnType<typeof mountPage>>) {
    await w.get('[data-test="feedback-row"]').trigger('click');
    await flushPromises();
}

afterEach(() => {
    document.body.innerHTML = '';
});

it('opens on the new messages', async () => {
    await mountPage();

    expect(get).toHaveBeenCalledWith('/admin/feedback', { params: { page: 1, status: 'NEW' } });
});

it('shows everything when asked', async () => {
    const w = await mountPage();

    await w.get('[data-test="feedback-filter-all"]').trigger('click');
    await flushPromises();

    expect(get).toHaveBeenLastCalledWith('/admin/feedback', { params: { page: 1, status: undefined } });
});

it('lists who wrote, from which workspace, how it starts, and how many files', async () => {
    const w = await mountPage();
    const text = w.get('[data-test="feedback-row"]').text();

    expect(text).toContain('Dana Levin');
    expect(text).toContain('dana@example.test');
    expect(text).toContain('Newsroom');
    expect(text).toContain('The calendar is slow.');
    expect(text).toContain('2');
});

it('says so when a message came from a person with no workspace', async () => {
    respond([row({ organization: null })]);
    const w = await mountPage();

    expect(w.get('[data-test="feedback-row"]').text()).toContain(en.admin.feedback.noOrganization);
});

it('says there is nothing new, rather than leaving a blank table', async () => {
    respond([]);
    const w = await mountPage();

    expect(w.text()).toContain(en.admin.feedback.empty);
});

it('does not mistake a failed load for an empty list', async () => {
    get.mockRejectedValue(new Error('boom'));
    const w = await mountPage();

    expect(w.text()).toContain(en.admin.feedback.loadError);
    expect(w.text()).not.toContain(en.admin.feedback.empty);
});

it('appends the next page instead of replacing the rows', async () => {
    respond([row({ id: 'f-1' })], { last_page: 2 });
    const w = await mountPage();

    respond([row({ id: 'f-2', excerpt: 'Second page' })], { current_page: 2, last_page: 2 });
    await w.get('[data-test="feedback-more"]').trigger('click');
    await flushPromises();

    expect(w.findAll('[data-test="feedback-row"]')).toHaveLength(2);
    expect(get).toHaveBeenLastCalledWith('/admin/feedback', { params: { page: 2, status: 'NEW' } });
});

it('opens the whole message with its images and videos when a row is clicked', async () => {
    const w = await mountPage();
    await openFirst(w);

    expect(get).toHaveBeenCalledWith('/admin/feedback/f-1');

    const dialog = document.body;

    expect(dialog.textContent).toContain('The calendar is slow when I scroll.');
    expect(dialog.querySelector('img[src="https://files.test/shot.png?sig=1"]')).not.toBeNull();
    expect(dialog.querySelector('video[src="https://files.test/clip.mp4?sig=2"]')).not.toBeNull();
});

it('marks a message handled and drops it from the "New" list', async () => {
    patch.mockResolvedValue({ data: { data: detail({ status: 'HANDLED' }) } });
    const w = await mountPage();
    await openFirst(w);

    (document.body.querySelector('[data-test="feedback-toggle-status"]') as HTMLElement).click();
    await flushPromises();

    expect(patch).toHaveBeenCalledWith('/admin/feedback/f-1', { status: 'HANDLED' });
    expect(w.findAll('[data-test="feedback-row"]')).toHaveLength(0);
});

it('keeps a handled message in the "All" list and lets it be reopened', async () => {
    respond([row({ status: 'HANDLED' })], {}, { status: 'HANDLED' });
    patch.mockResolvedValue({ data: { data: detail({ status: 'NEW' }) } });
    const w = await mountPage();

    await w.get('[data-test="feedback-filter-all"]').trigger('click');
    await flushPromises();
    await openFirst(w);

    (document.body.querySelector('[data-test="feedback-toggle-status"]') as HTMLElement).click();
    await flushPromises();

    expect(patch).toHaveBeenCalledWith('/admin/feedback/f-1', { status: 'NEW' });
    expect(w.findAll('[data-test="feedback-row"]')).toHaveLength(1);
    expect(w.get('[data-test="feedback-row"]').text()).toContain(en.admin.feedback.statusNew);
});

it('tells the operator when the status could not be saved', async () => {
    patch.mockRejectedValue(new Error('boom'));
    const w = await mountPage();
    await openFirst(w);

    (document.body.querySelector('[data-test="feedback-toggle-status"]') as HTMLElement).click();
    await flushPromises();

    expect(document.body.textContent).toContain(en.admin.feedback.saveError);
    expect(w.findAll('[data-test="feedback-row"]')).toHaveLength(1);
});

it('tells the operator when the message could not be opened', async () => {
    const w = await mountPage();
    get.mockRejectedValue(new Error('boom'));

    await openFirst(w);

    expect(w.text()).toContain(en.admin.feedback.detailError);
});
