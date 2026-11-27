<script setup lang="ts">
import { computed, ref, useId } from 'vue';

// 'color' renders the browser's native picker. Tag colours are free-form
// #rrggbb (the API validates that shape), so a swatch grid would have had
// to hardcode hex literals — which palette.spec.ts forbids outside the
// values listed in color.md.
type InputType = 'text' | 'email' | 'password' | 'search' | 'number' | 'url' | 'color';

// Attrs like `autocomplete`/`required`/`maxlength` a form page passes must
// land on the actual <input>, not on this component's wrapping <div> (the
// template root) — Vue's default fallthrough would otherwise put them
// there, where a native "required" or "autocomplete" is a silent no-op.
defineOptions({ inheritAttrs: false });

const props = withDefaults(
    defineProps<{
        modelValue?: string | number | null;
        type?: InputType;
        label?: string;
        error?: string;
        placeholder?: string;
        disabled?: boolean;
        id?: string;
        /**
         * Opt-in "show password" toggle. Only a `type="password"` field that
         * is handed the (already translated) button labels grows the button;
         * every other caller renders exactly as before. The labels come from
         * the caller so this component stays free of i18n.
         */
        reveal?: { show: string; hide: string };
    }>(),
    {
        modelValue: '',
        type: 'text',
        label: undefined,
        error: undefined,
        placeholder: undefined,
        disabled: false,
        id: undefined,
        reveal: undefined,
    },
);

defineEmits<{ 'update:modelValue': [string] }>();

/**
 * Final review, Important 11: `id` was optional but the template bound
 * `<label :for="id">`/`<input :id="id">` unconditionally, so the four
 * call sites that pass no `id` rendered both as `undefined` — a label
 * pointing at nothing. Falling back to a generated id makes the
 * association hold for every caller without any of them changing, and
 * an explicitly passed `id` still wins.
 */
const generatedId = useId();
const inputId = computed(() => props.id ?? generatedId);
/**
 * `aria-invalid="true"` with nothing to read out told a screen reader
 * only that the field was wrong, never why; this points it at the very
 * <p> that is already on screen.
 */
const errorId = computed(() => `${inputId.value}-error`);
const describedBy = computed(() => (props.error ? errorId.value : undefined));

const revealable = computed(() => props.type === 'password' && props.reveal !== undefined);
const revealed = ref(false);
// Flipping `type` keeps the same <input> element, so the typed value, the
// caret and the focus all survive the toggle.
const effectiveType = computed(() => (revealable.value && revealed.value ? 'text' : props.type));
</script>

<template>
    <div class="flex flex-col gap-1">
        <label v-if="label" :for="inputId" class="text-[13px] font-medium text-text">{{ label }}</label>
        <div class="relative">
            <input
                :id="inputId"
                v-bind="$attrs"
                :type="effectiveType"
                :value="modelValue"
                :placeholder="placeholder"
                :disabled="disabled"
                :aria-invalid="Boolean(error)"
                :aria-describedby="describedBy"
                class="w-full rounded-xl border border-border-strong bg-surface px-3 py-2.5 text-sm text-text placeholder:text-muted focus:outline-none focus:ring-2 focus:ring-primary disabled:cursor-not-allowed disabled:bg-surface-2 disabled:text-muted"
                :class="[error ? 'border-danger focus:ring-danger' : '', revealable ? 'pr-11' : '']"
                @input="$emit('update:modelValue', ($event.target as HTMLInputElement).value)"
            />
            <button
                v-if="revealable && reveal"
                type="button"
                data-test="reveal-password"
                :aria-label="revealed ? reveal.hide : reveal.show"
                :aria-pressed="revealed"
                :disabled="disabled"
                class="absolute inset-y-0 right-0 flex items-center rounded-r-xl px-3 text-muted transition hover:text-text focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-primary disabled:cursor-not-allowed"
                @click="revealed = !revealed"
            >
                <svg v-if="!revealed" class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path d="M10 12.5a2.5 2.5 0 100-5 2.5 2.5 0 000 5z" />
                    <path
                        fill-rule="evenodd"
                        d="M.664 10.59a1.651 1.651 0 010-1.186A10.004 10.004 0 0110 3c4.257 0 7.893 2.66 9.336 6.41.147.381.146.804 0 1.186A10.004 10.004 0 0110 17c-4.257 0-7.893-2.66-9.336-6.41zM14 10a4 4 0 11-8 0 4 4 0 018 0z"
                        clip-rule="evenodd"
                    />
                </svg>
                <svg v-else class="h-5 w-5" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                    <path
                        fill-rule="evenodd"
                        d="M3.28 2.22a.75.75 0 00-1.06 1.06l14.5 14.5a.75.75 0 101.06-1.06l-1.745-1.745a10.029 10.029 0 003.3-4.38 1.651 1.651 0 000-1.185A10.004 10.004 0 009.999 3a9.956 9.956 0 00-4.744 1.194L3.28 2.22zM7.752 6.69l1.092 1.092a2.5 2.5 0 013.374 3.373l1.091 1.092a4 4 0 00-5.557-5.557z"
                        clip-rule="evenodd"
                    />
                    <path d="M10.748 13.93l2.523 2.523a9.987 9.987 0 01-3.27.547c-4.258 0-7.894-2.66-9.337-6.41a1.651 1.651 0 010-1.186A10.007 10.007 0 012.839 6.02L6.07 9.252a4 4 0 004.678 4.678z" />
                </svg>
            </button>
        </div>
        <p v-if="error" :id="errorId" class="flex items-center gap-1 text-xs text-danger">
            <svg class="h-4 w-4 shrink-0" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true">
                <path
                    fill-rule="evenodd"
                    d="M8.257 3.099c.765-1.36 2.72-1.36 3.486 0l6.516 11.59c.75 1.334-.213 2.98-1.743 2.98H3.483c-1.53 0-2.492-1.646-1.743-2.98l6.517-11.59zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z"
                    clip-rule="evenodd"
                />
            </svg>
            {{ error }}
        </p>
    </div>
</template>
