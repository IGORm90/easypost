<script setup lang="ts">
// The app-wide "this is what just happened" notice — see stores/notice.ts's
// docblock for why it is one singleton in AppLayout rather than something the
// editor owns (the editor closes the moment it saves). Teleported to <body>
// and `z-[60]` for the same reason LimitToast.vue is: so it paints over an
// open modal's scrim instead of under it. `neutral`, not `success`: it states
// a fact (when the post goes out), it is not a celebration.
import Toast from './Toast.vue';
import { useNoticeStore } from '../../stores/notice';

const store = useNoticeStore();
</script>

<template>
    <Teleport to="body">
        <div v-if="store.message" data-test="notice-toast" class="fixed inset-x-0 top-4 z-[60] mx-auto flex w-full max-w-md px-4">
            <Toast variant="neutral" class="w-full" @dismiss="store.dismiss()">
                {{ store.message }}
            </Toast>
        </div>
    </Teleport>
</template>
