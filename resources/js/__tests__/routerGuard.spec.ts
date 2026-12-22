import { createPinia, setActivePinia } from 'pinia';

/**
 * The admin screen is the one route in this app that is not open to every
 * signed-in user (Task 1.7). The real gate is the `superadmin` middleware
 * on the API — this guard exists so that a user who cannot use the screen
 * is not shown a page that would only fill up with 403s.
 */
const get = vi.fn();
const post = vi.fn();

vi.mock('../api/client', () => ({
    api: {
        get: (...args: unknown[]) => get(...args),
        post: (...args: unknown[]) => post(...args),
    },
}));

function meResponds({ superadmin }: { superadmin: boolean }): void {
    get.mockImplementation((url: string) => {
        if (url === '/auth/me') {
            return Promise.resolve({
                data: {
                    user: {
                        id: 'u-1',
                        name: 'Dana Levin',
                        email: 'dana@example.test',
                        timezone: 'UTC',
                        locale: 'en',
                        email_verified_at: null,
                        created_at: '',
                        updated_at: '',
                    },
                    organizations: [],
                    is_superadmin: superadmin,
                    impersonator: null,
                },
            });
        }

        return Promise.resolve({ data: [] });
    });
}

beforeEach(() => {
    // A fresh module registry per test: the router is a singleton that
    // resolves its guard against whatever the store held on first
    // navigation, so reusing it across tests would answer the second
    // question with the first test's session.
    vi.resetModules();
    setActivePinia(createPinia());
    get.mockReset();
    post.mockReset();
    localStorage.clear();
});

it('turns a signed-in user without the instance privilege away from the admin screen', async () => {
    meResponds({ superadmin: false });
    const { default: router } = await import('../router');

    await router.push('/admin/users');
    await router.isReady();

    expect(router.currentRoute.value.name).toBe('home');
});

it('lets a superadmin through to it', async () => {
    meResponds({ superadmin: true });
    const { default: router } = await import('../router');

    await router.push('/admin/users');
    await router.isReady();

    expect(router.currentRoute.value.name).toBe('admin-users');
});

it('sends a signed-out visitor to the login page, not to the calendar', async () => {
    get.mockRejectedValue(new Error('unauthenticated'));
    const { default: router } = await import('../router');

    await router.push('/admin/users');
    await router.isReady();

    expect(router.currentRoute.value.name).toBe('login');
});

it('allows a signed-in user without any workspace to open workspace creation', async () => {
    meResponds({ superadmin: false });
    const { default: router } = await import('../router');
    await router.push('/workspaces/create');
    await router.isReady();
    expect(router.currentRoute.value.name).toBe('workspace-create');
});

it('requires a session to create a workspace', async () => {
    get.mockRejectedValue(new Error('unauthenticated'));
    const { default: router } = await import('../router');
    await router.push('/workspaces/create');
    await router.isReady();
    expect(router.currentRoute.value.name).toBe('login');
});

it('allows a signed-in user without any workspace to open the workspace list', async () => {
    meResponds({ superadmin: false });
    const { default: router } = await import('../router');
    await router.push('/workspaces');
    await router.isReady();
    expect(router.currentRoute.value.name).toBe('workspaces');
});

it('requires a session to view workspaces', async () => {
    get.mockRejectedValue(new Error('unauthenticated'));
    const { default: router } = await import('../router');
    await router.push('/workspaces');
    await router.isReady();
    expect(router.currentRoute.value.name).toBe('login');
});

/*
 * The public landing page took over `/`. The calendar — the app's home
 * screen — moved to `/calendar` and kept its route name, so every
 * `{ name: 'home' }` in the app (login, invites, workspace creation, the
 * guard above) follows it without being touched.
 */
it('shows the landing page at the root to a signed-out visitor instead of bouncing them to login', async () => {
    get.mockRejectedValue(new Error('unauthenticated'));
    const { default: router } = await import('../router');

    await router.push('/');
    await router.isReady();

    expect(router.currentRoute.value.name).toBe('landing');
});

it('shows the landing page at the root to a signed-in user too', async () => {
    meResponds({ superadmin: false });
    const { default: router } = await import('../router');

    await router.push('/');
    await router.isReady();

    expect(router.currentRoute.value.name).toBe('landing');
});

it('serves the calendar home screen at /calendar', async () => {
    meResponds({ superadmin: false });
    const { default: router } = await import('../router');

    await router.push('/calendar');
    await router.isReady();

    expect(router.currentRoute.value.name).toBe('home');
    expect(router.resolve({ name: 'home' }).path).toBe('/calendar');
});

it('still requires a session for the calendar', async () => {
    get.mockRejectedValue(new Error('unauthenticated'));
    const { default: router } = await import('../router');

    await router.push('/calendar');
    await router.isReady();

    expect(router.currentRoute.value.name).toBe('login');
});

/*
 * The post editor is a page of its own, not a modal over the calendar: a
 * link can open it, the browser's Back leaves it, and the sidebar's
 * "New post" reaches it from anywhere in the app.
 */
it('serves the post editor at /posts/new and /posts/:id/edit', async () => {
    meResponds({ superadmin: false });
    const { default: router } = await import('../router');

    await router.push('/posts/new');
    await router.isReady();
    expect(router.currentRoute.value.name).toBe('post-create');

    await router.push('/posts/group-1/edit');
    expect(router.currentRoute.value.name).toBe('post-edit');
    expect(router.currentRoute.value.params.id).toBe('group-1');
});

it('requires a session for the post editor', async () => {
    get.mockRejectedValue(new Error('unauthenticated'));
    const { default: router } = await import('../router');

    await router.push('/posts/new');
    await router.isReady();

    expect(router.currentRoute.value.name).toBe('login');
});

/*
 * Feedback: the page that writes to the platform is open to every signed-in
 * person — including one with no workspace at all — and the operator's inbox
 * is gated exactly like the user list.
 */
it('lets a signed-in user without any workspace open the feedback form', async () => {
    meResponds({ superadmin: false });
    const { default: router } = await import('../router');
    await router.push('/feedback');
    await router.isReady();
    expect(router.currentRoute.value.name).toBe('feedback');
});

it('requires a session to write feedback', async () => {
    get.mockRejectedValue(new Error('unauthenticated'));
    const { default: router } = await import('../router');
    await router.push('/feedback');
    await router.isReady();
    expect(router.currentRoute.value.name).toBe('login');
});

it('turns a user without the instance privilege away from the feedback inbox', async () => {
    meResponds({ superadmin: false });
    const { default: router } = await import('../router');
    await router.push('/admin/feedback');
    await router.isReady();
    expect(router.currentRoute.value.name).toBe('home');
});

it('lets a superadmin into the feedback inbox', async () => {
    meResponds({ superadmin: true });
    const { default: router } = await import('../router');
    await router.push('/admin/feedback');
    await router.isReady();
    expect(router.currentRoute.value.name).toBe('admin-feedback');
});
