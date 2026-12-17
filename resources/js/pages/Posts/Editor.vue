<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter } from 'vue-router';
import AppLayout from '../../layouts/AppLayout.vue';
import PostEditor from '../../components/editor/PostEditor.vue';

/**
 * The post editor as a page: /posts/new composes, /posts/:id/edit edits.
 * It replaced a full-screen modal over the calendar — a page has an
 * address, survives a reload of the URL bar, and the sidebar's "New post"
 * reaches it from anywhere.
 *
 * What a page loses against that modal is protection: the modal could
 * only be closed on purpose, while a page is left by any sidebar link. So
 * leaving with unsaved changes asks first — in the app (route guards) and
 * when closing or reloading the tab (`beforeunload`). After a save there
 * is nothing to lose, and the page goes to the calendar, where the post
 * now is.
 */
const { t } = useI18n();
const route = useRoute();
const router = useRouter();

const groupId = computed(() => (typeof route.params.id === 'string' ? route.params.id : null));

const dirty = ref(false);
const saved = ref(false);

function mayLeave(): boolean {
    return !dirty.value || saved.value || window.confirm(t('editor.leaveConfirm'));
}

function onBeforeUnload(event: BeforeUnloadEvent): void {
    if (dirty.value && !saved.value) {
        event.preventDefault();
    }
}

onBeforeRouteLeave(() => mayLeave());

// /posts/a/edit → /posts/new reuses this page, so it is a "leave" too.
onBeforeRouteUpdate(() => {
    if (!mayLeave()) {
        return false;
    }

    dirty.value = false;
    saved.value = false;

    return true;
});

onMounted(() => window.addEventListener('beforeunload', onBeforeUnload));
onBeforeUnmount(() => window.removeEventListener('beforeunload', onBeforeUnload));

function onSaved(): void {
    saved.value = true;
    void router.push({ name: 'home' });
}

/**
 * A fully published group has nothing left to edit; its result screen is
 * the page for it. `replace`, not `push`: Back from the result must not
 * land on an address that immediately redirects forward again.
 */
function onPublished(): void {
    if (groupId.value !== null) {
        void router.replace({ name: 'post-result', params: { id: groupId.value } });
    }
}

function onClose(): void {
    void router.push({ name: 'home' });
}
</script>

<template>
    <AppLayout>
        <PostEditor :group-id="groupId" @saved="onSaved" @close="onClose" @dirty="dirty = $event" @published="onPublished" />
    </AppLayout>
</template>
