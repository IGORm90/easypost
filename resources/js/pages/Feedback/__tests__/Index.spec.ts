import { flushPromises, mount } from '@vue/test-utils';
import { createPinia, setActivePinia } from 'pinia';
import Index from '../Index.vue';
import en from '../../../i18n/en.json';
import { i18n } from '../../../i18n';

/** The message as the page renders it, with its placeholders filled in. */
function msg(key: string, params: Record<string, unknown> = {}): string {
    return i18n.global.t(key, params) as string;
}

/**
 * The "write to us" page. What it has to get right:
 *
 *  - One multipart request carries the text and every file, so a failed
 *    send leaves nothing half-uploaded on the server.
 *  - The limits the server enforces are checked first, before any bytes
 *    leave the browser — a 60 MB video should be refused in a sentence,
 *    not after a minute of uploading. The server stays the authority.
 *  - Each server refusal means something different (empty text, too many
 *    messages, an impersonated session), so they get separate sentences.
 */
const post = vi.fn();

vi.mock('../../../api/client', () => ({
    api: { post: (...args: unknown[]) => post(...args) },
}));

vi.mock('../../../layouts/AppLayout.vue', () => ({
    default: { template: '<div><slot /></div>' },
}));

function file(name: string, type: string, sizeBytes = 1024): File {
    const f = new File(['x'], name, { type });
    Object.defineProperty(f, 'size', { value: sizeBytes });

    return f;
}

async function mountPage() {
    setActivePinia(createPinia());
    const w = mount(Index);
    await flushPromises();

    return w;
}

async function attach(w: Awaited<ReturnType<typeof mountPage>>, files: File[]) {
    const input = w.get('input[type="file"]');
    Object.defineProperty(input.element, 'files', { value: files, configurable: true });
    await input.trigger('change');
}

async function write(w: Awaited<ReturnType<typeof mountPage>>, text: string) {
    await w.get('textarea').setValue(text);
}

function formOf(call = 0): FormData {
    return post.mock.calls[call][1] as FormData;
}

beforeEach(() => {
    post.mockReset();
    post.mockResolvedValue({ data: { data: { id: 'f-1' } } });
});

it('labels the text field', async () => {
    const w = await mountPage();
    const textarea = w.get('textarea');

    expect(w.get(`label[for="${textarea.attributes('id')}"]`).text()).toBe(en.feedback.messageLabel);
});

it('sends the text and every file in one multipart request', async () => {
    const w = await mountPage();

    await write(w, 'The calendar is slow.');
    await attach(w, [file('shot.png', 'image/png'), file('clip.mp4', 'video/mp4')]);
    await w.get('form').trigger('submit');
    await flushPromises();

    expect(post).toHaveBeenCalledTimes(1);
    expect(post.mock.calls[0][0]).toBe('/feedback');

    const form = formOf();

    expect(form.get('body')).toBe('The calendar is slow.');
    expect(form.getAll('attachments[]').map((f) => (f as File).name)).toEqual(['shot.png', 'clip.mp4']);
});

it('does not send an empty message', async () => {
    const w = await mountPage();

    await write(w, '   ');

    expect(w.get('[data-test="feedback-submit"]').attributes('disabled')).toBeDefined();

    await w.get('form').trigger('submit');
    await flushPromises();

    expect(post).not.toHaveBeenCalled();
});

it('confirms and clears the form after a successful send', async () => {
    const w = await mountPage();

    await write(w, 'Thanks for the app');
    await attach(w, [file('shot.png', 'image/png')]);
    await w.get('form').trigger('submit');
    await flushPromises();

    expect(w.text()).toContain(en.feedback.sent);
    expect((w.get('textarea').element as HTMLTextAreaElement).value).toBe('');
    expect(w.findAll('[data-test="feedback-file"]')).toHaveLength(0);
});

it('lists the chosen files and lets one be removed before sending', async () => {
    const w = await mountPage();

    await attach(w, [file('a.png', 'image/png'), file('b.png', 'image/png')]);

    expect(w.findAll('[data-test="feedback-file"]')).toHaveLength(2);

    await w.findAll('[data-test="feedback-file-remove"]')[0].trigger('click');

    expect(w.findAll('[data-test="feedback-file"]')).toHaveLength(1);
    expect(w.text()).toContain('b.png');
    expect(w.text()).not.toContain('a.png');
});

it('adds to the files already chosen instead of replacing them', async () => {
    const w = await mountPage();

    await attach(w, [file('a.png', 'image/png')]);
    await attach(w, [file('b.png', 'image/png')]);

    expect(w.findAll('[data-test="feedback-file"]')).toHaveLength(2);
});

it('refuses a sixth file before sending anything', async () => {
    const w = await mountPage();

    await attach(w, Array.from({ length: 6 }, (_, i) => file(`a${i}.png`, 'image/png')));

    expect(w.findAll('[data-test="feedback-file"]')).toHaveLength(5);
    expect(w.text()).toContain(msg('feedback.errors.tooMany', { count: 5 }));
});

it('refuses a file over 50 MB and one that is not an image or an mp4', async () => {
    const w = await mountPage();

    await attach(w, [file('big.mp4', 'video/mp4', 51 * 1024 * 1024)]);
    expect(w.findAll('[data-test="feedback-file"]')).toHaveLength(0);
    expect(w.text()).toContain(msg('feedback.errors.tooBig', { max: 50, name: 'big.mp4' }));

    await attach(w, [file('notes.pdf', 'application/pdf')]);
    expect(w.findAll('[data-test="feedback-file"]')).toHaveLength(0);
    expect(w.text()).toContain(msg('feedback.errors.badType', { name: 'notes.pdf' }));
});

it('refuses files whose combined size is over 100 MB', async () => {
    const w = await mountPage();

    await attach(w, [
        file('a.mp4', 'video/mp4', 45 * 1024 * 1024),
        file('b.mp4', 'video/mp4', 45 * 1024 * 1024),
        file('c.mp4', 'video/mp4', 45 * 1024 * 1024),
    ]);

    expect(w.findAll('[data-test="feedback-file"]')).toHaveLength(2);
    expect(w.text()).toContain(msg('feedback.errors.tooBigTotal', { max: 100, name: 'c.mp4' }));
});

it('shows the server field error and keeps what was typed', async () => {
    post.mockRejectedValue({
        isAxiosError: true,
        response: { status: 422, data: { errors: { 'attachments.0': ['The file type [application/zip] is not supported.'] } } },
    });
    const w = await mountPage();

    await write(w, 'Hello');
    await w.get('form').trigger('submit');
    await flushPromises();

    expect(w.text()).toContain('The file type [application/zip] is not supported.');
    expect((w.get('textarea').element as HTMLTextAreaElement).value).toBe('Hello');
});

it('says so when too many messages were sent', async () => {
    post.mockRejectedValue({ isAxiosError: true, response: { status: 429, data: {} } });
    const w = await mountPage();

    await write(w, 'Hello');
    await w.get('form').trigger('submit');
    await flushPromises();

    expect(w.text()).toContain(en.feedback.errors.throttled);
});

it('says so when the session is an impersonated one', async () => {
    post.mockRejectedValue({ isAxiosError: true, response: { status: 403, data: {} } });
    const w = await mountPage();

    await write(w, 'Hello');
    await w.get('form').trigger('submit');
    await flushPromises();

    expect(w.text()).toContain(en.feedback.errors.forbidden);
});

it('falls back to a general error for anything else', async () => {
    post.mockRejectedValue(new Error('network'));
    const w = await mountPage();

    await write(w, 'Hello');
    await w.get('form').trigger('submit');
    await flushPromises();

    expect(w.text()).toContain(en.feedback.errors.generic);
});

it('cannot be sent twice while the first request is in flight', async () => {
    let resolve!: (value: unknown) => void;
    post.mockReturnValue(new Promise((r) => (resolve = r)));
    const w = await mountPage();

    await write(w, 'Hello');
    await w.get('form').trigger('submit');
    await w.get('form').trigger('submit');

    expect(post).toHaveBeenCalledTimes(1);

    resolve({ data: {} });
    await flushPromises();
});
