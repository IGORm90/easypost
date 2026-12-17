<script setup lang="ts">
import { computed } from 'vue';
import { useRoute } from 'vue-router';
import AppLayout from '../../layouts/AppLayout.vue';
import PublishResult from '../../components/posts/PublishResult.vue';

/**
 * /posts/:id/result — how a settled group went. The editor is for what can
 * still change; this is for what already happened. Keyed on the id so
 * moving from one result to another starts a fresh load and a fresh poll.
 */
const route = useRoute();

const groupId = computed(() => String(route.params.id));
</script>

<template>
    <AppLayout>
        <PublishResult :key="groupId" :group-id="groupId" />
    </AppLayout>
</template>
