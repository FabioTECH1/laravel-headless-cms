<script setup lang="ts">
import { nextTick, onMounted, onBeforeUnmount, ref, useId, watch } from 'vue';
import { lockDialog, unlockDialog } from './dialogState';
const dialogKey = Symbol('dialog');
const props = withDefaults(defineProps<{ show: boolean; drawer?: boolean; maxWidth?: 'sm' | 'md' | 'lg' | 'xl' | '2xl'; closeable?: boolean; title?: string; description?: string }>(), { closeable: true, maxWidth: '2xl', title: 'Dialog' });
const emit = defineEmits(['close']);
const dialog = ref<HTMLDialogElement>();
const titleId = useId();
const descriptionId = useId();
let invoker: HTMLElement | null = null;
const close = () => { if (props.closeable) emit('close'); };
const synchronize = async () => {
    await nextTick();
    if (props.show && dialog.value && !dialog.value.open) {
        invoker = document.activeElement as HTMLElement;
        dialog.value.showModal();
        lockDialog(dialogKey);
        const heading = dialog.value.querySelector('h2, h3');
        if (!props.title || props.title === 'Dialog') {
            if (heading) { heading.id ||= titleId; dialog.value.setAttribute('aria-labelledby', heading.id); }
        }
        const initial = dialog.value.querySelector('[data-safe-focus]') || dialog.value.querySelector('[autofocus]') || dialog.value.querySelector('button, input, select, textarea, [href]');
        (initial as HTMLElement | null)?.focus();
    } else if (!props.show && dialog.value?.open) {
        dialog.value.close();
        unlockDialog(dialogKey);
        if (invoker?.isConnected && invoker !== document.body && invoker !== document.documentElement) invoker.focus();
        if (!invoker?.isConnected || document.activeElement !== invoker || invoker === document.body) {
            const scope = document.querySelector('dialog[open]') || document.querySelector('main') || document;
            const candidates = scope.querySelectorAll<HTMLElement>('button:not([disabled]), a[href], input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])');
            for (const candidate of candidates) {
                if (candidate.tabIndex < 0 || !candidate.getClientRects().length || candidate.closest('[inert], [aria-hidden="true"]')) continue;
                candidate.focus();
                if (document.activeElement === candidate) break;
            }
        }
    }
};
watch(() => props.show, synchronize);
onMounted(synchronize);
onBeforeUnmount(() => { if (dialog.value?.open) dialog.value.close(); unlockDialog(dialogKey); });
const widths = { sm: 'max-w-sm', md: 'max-w-md', lg: 'max-w-lg', xl: 'max-w-xl', '2xl': 'max-w-2xl' };
</script>
<template>
    <Teleport to="body">
        <dialog ref="dialog" :aria-labelledby="titleId" :aria-describedby="description ? descriptionId : undefined"
            class="overflow-auto bg-white p-0 text-left text-gray-900 shadow-xl backdrop:bg-gray-900/60 dark:bg-gray-800 dark:text-gray-100"
            :class="drawer ? 'm-0 mr-auto h-dvh max-h-dvh w-72 max-w-[calc(100%_-_2rem)]' : ['m-auto max-h-[90dvh] w-[calc(100%_-_2rem)] rounded-lg', widths[maxWidth]]" @cancel.prevent="close" @click="event => { if (event.target === dialog) close(); }">
            <h2 :id="titleId" class="sr-only">{{ title }}</h2>
            <p v-if="description" :id="descriptionId" class="sr-only">{{ description }}</p>
            <slot />
        </dialog>
    </Teleport>
</template>
