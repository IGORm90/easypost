import { defineStore } from 'pinia';
import { api } from '../api/client';

/** What the editor preselects: the channels last picked for a new post, if the person asked it to remember. */
export interface RememberedChannels {
    enabled: boolean;
    integration_ids: string[];
}

/** The scheduling mode the editor opens on. «Publish now» is never remembered: it is the one mode that cannot be undone. */
export type ScheduleModePreference = 'at' | 'queue';

/** Every key the server knows (`App\Enums\PreferenceKey`) and the shape of its value. */
export interface PreferenceValues {
    'editor.remembered_channels': RememberedChannels;
    'editor.schedule_mode': ScheduleModePreference;
}

export type PreferenceKey = keyof PreferenceValues;

interface PreferencesState {
    values: Partial<PreferenceValues>;
    /** How many writes of a key have started, to tell a stale failure from the current one. */
    writes: Partial<Record<PreferenceKey, number>>;
    /** Keys with a write still in flight. A fetch must not put an older answer over them. */
    inFlight: Partial<Record<PreferenceKey, number>>;
}

/**
 * What the app shows before the server has answered — the same defaults
 * `PreferenceKey::default()` hands out, so the first paint and the loaded
 * state agree.
 */
const DEFAULTS: PreferenceValues = {
    'editor.remembered_channels': { enabled: false, integration_ids: [] },
    'editor.schedule_mode': 'at',
};

/**
 * What the app remembers about the signed-in person. Preferences are a
 * convenience, never the data itself, so both directions fail quietly:
 * a failed read keeps what was there, and a failed write puts the old value
 * back with no message — a toast for "we could not remember your last mode"
 * would be louder than the thing it is about.
 *
 * `set()` is optimistic: the new value is on screen before the request goes
 * out, and the server's answer replaces it (the server may normalise — turning
 * the remembered-channels switch off empties the list).
 */
export const usePreferencesStore = defineStore('preferences', {
    state: (): PreferencesState => ({ values: {}, writes: {}, inFlight: {} }),
    getters: {
        rememberedChannels(state): RememberedChannels {
            return state.values['editor.remembered_channels'] ?? DEFAULTS['editor.remembered_channels'];
        },
        scheduleMode(state): ScheduleModePreference {
            return state.values['editor.schedule_mode'] ?? DEFAULTS['editor.schedule_mode'];
        },
    },
    actions: {
        /** Reads every key for the current organization. Call it again after the organization changes. */
        async fetch(): Promise<void> {
            try {
                const { data } = await api.get<PreferenceValues>('/me/preferences');
                const next: Partial<PreferenceValues> = {};

                for (const key of Object.keys(data) as PreferenceKey[]) {
                    // A key being written right now already holds what the
                    // person chose; the answer to an older question loses.
                    if (!this.inFlight[key]) {
                        (next as Record<string, unknown>)[key] = data[key];
                    }
                }

                this.values = { ...this.values, ...next };
            } catch {
                // Keep what we had.
            }
        },

        async set<K extends PreferenceKey>(key: K, value: PreferenceValues[K]): Promise<void> {
            const previous = this.values[key];
            const attempt = (this.writes[key] ?? 0) + 1;

            this.writes[key] = attempt;
            this.inFlight[key] = (this.inFlight[key] ?? 0) + 1;
            this.values = { ...this.values, [key]: value };

            try {
                const { data } = await api.put<{ key: K; value: PreferenceValues[K] }>(`/me/preferences/${key}`, { value });

                if (this.writes[key] === attempt) {
                    this.values = { ...this.values, [key]: data.value };
                }
            } catch {
                // Only the newest write may roll back: an older one failing
                // late must not undo what the person chose after it.
                if (this.writes[key] === attempt) {
                    const { [key]: _dropped, ...rest } = this.values;
                    this.values = previous === undefined ? rest : { ...rest, [key]: previous };
                }
            } finally {
                this.inFlight[key] = (this.inFlight[key] ?? 1) - 1;
            }
        },
    },
});
