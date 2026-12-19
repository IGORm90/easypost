import { createPinia, setActivePinia } from 'pinia'

const get = vi.fn()
const put = vi.fn()

vi.mock('../../api/client', () => ({
  api: {
    get: (...args: unknown[]) => get(...args),
    put: (...args: unknown[]) => put(...args),
  },
}))

beforeEach(() => {
  setActivePinia(createPinia())
  get.mockReset()
  put.mockReset()
})

const REMEMBERED = 'editor.remembered_channels'
const MODE = 'editor.schedule_mode'

async function makeStore() {
  const { usePreferencesStore } = await import('../preferences')
  return usePreferencesStore()
}

it('answers with the defaults until the server has been asked', async () => {
  const store = await makeStore()

  expect(store.rememberedChannels).toEqual({ enabled: false, integration_ids: [] })
  expect(store.scheduleMode).toBe('at')
})

it('fetch() reads every key from GET /me/preferences', async () => {
  const store = await makeStore()
  get.mockResolvedValueOnce({ data: { [REMEMBERED]: { enabled: true, integration_ids: ['a', 'b'] }, [MODE]: 'queue' } })

  await store.fetch()

  expect(get).toHaveBeenCalledWith('/me/preferences')
  expect(store.rememberedChannels).toEqual({ enabled: true, integration_ids: ['a', 'b'] })
  expect(store.scheduleMode).toBe('queue')
})

it('fetch() fails quietly and keeps what it had — a preference is a convenience, not the page', async () => {
  const store = await makeStore()
  get.mockRejectedValueOnce(new Error('offline'))

  await expect(store.fetch()).resolves.toBeUndefined()

  expect(store.scheduleMode).toBe('at')
})

it('set() shows the new value at once, before the server has answered', async () => {
  const store = await makeStore()
  let answer!: (value: unknown) => void
  put.mockReturnValueOnce(new Promise((resolve) => (answer = resolve)))

  const pending = store.set(MODE, 'queue')

  expect(store.scheduleMode).toBe('queue')
  expect(put).toHaveBeenCalledWith(`/me/preferences/${MODE}`, { value: 'queue' })

  answer({ data: { key: MODE, value: 'queue' } })
  await pending
  expect(store.scheduleMode).toBe('queue')
})

it('set() takes the value the server stored, which may differ from what was sent', async () => {
  const store = await makeStore()
  // Switching the remembered list off empties it on the server.
  put.mockResolvedValueOnce({ data: { key: REMEMBERED, value: { enabled: false, integration_ids: [] } } })

  await store.set(REMEMBERED, { enabled: false, integration_ids: ['a'] })

  expect(store.rememberedChannels).toEqual({ enabled: false, integration_ids: [] })
})

it('set() puts the old value back, without a word, when the server refuses', async () => {
  const store = await makeStore()
  get.mockResolvedValueOnce({ data: { [REMEMBERED]: { enabled: false, integration_ids: [] }, [MODE]: 'queue' } })
  await store.fetch()
  put.mockRejectedValueOnce(new Error('boom'))

  await expect(store.set(MODE, 'at')).resolves.toBeUndefined()

  expect(store.scheduleMode).toBe('queue')
})

it('a write that fails does not undo a newer write of the same key', async () => {
  const store = await makeStore()
  let failFirst!: (error: Error) => void
  put.mockReturnValueOnce(new Promise((_, reject) => (failFirst = reject)))
  put.mockResolvedValueOnce({ data: { key: MODE, value: 'queue' } })

  const first = store.set(MODE, 'queue')
  await store.set(MODE, 'queue')
  failFirst(new Error('late failure'))
  await first

  expect(store.scheduleMode).toBe('queue')
})

it('fetch() does not overwrite a key that is being written', async () => {
  const store = await makeStore()
  let answer!: (value: unknown) => void
  put.mockReturnValueOnce(new Promise((resolve) => (answer = resolve)))
  get.mockResolvedValueOnce({ data: { [REMEMBERED]: { enabled: false, integration_ids: [] }, [MODE]: 'at' } })

  const writing = store.set(MODE, 'queue')
  await store.fetch()
  expect(store.scheduleMode).toBe('queue')

  answer({ data: { key: MODE, value: 'queue' } })
  await writing
})
