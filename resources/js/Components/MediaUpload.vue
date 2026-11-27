<script setup lang="ts">
import { ref } from 'vue';
import axios from 'axios';
import { route } from '@/route-helper';
import { useToast } from '@/composables/useToast';

const { error: showError } = useToast();

defineProps<{
    modelValue?: number | string;
}>();

const emit = defineEmits(['update:modelValue']);

const fileInput = ref<HTMLInputElement | null>(null);
const uploadError = ref('');
const isUploading = ref(false);
const previewUrl = ref<string | null>(null);
const filename = ref<string | null>(null);

// If we have an initial value (ID), we ideally want to fetch the file info
// For MVP, we might display "File ID: 123" unless we pass the full object or fetch it.
// Let's assume for now we just show the ID or trigger a fetch if needed.

const upload = async (event: Event) => {
    const target = event.target as HTMLInputElement;
    if (!target.files || target.files.length === 0) return;

    uploadError.value = '';
    const file = target.files[0];

    // Check file size (server limit is 2MB)
    if (file.size > 2 * 1024 * 1024) {
        uploadError.value = 'File size exceeds the server limit of 2 MB.';
        showError(uploadError.value);
        target.value = '';
        return;
    }

    const formData = new FormData();
    formData.append('file', file);

    isUploading.value = true;

    try {
        const response = await axios.post(route('admin.media.store'), formData, {
            headers: {
                'Content-Type': 'multipart/form-data'
            }
        });

        const { id, url, filename: name } = response.data;

        previewUrl.value = url;
        filename.value = name;
        emit('update:modelValue', id);
    } catch (error: any) {
        console.error('Upload failed', error);

        let message = 'Upload failed. Please try again.';

        if (error.response) {
            if (error.response.status === 422) {
                // Validation error - show specific message
                message = error.response.data.message || message;
            } else if (error.response.status >= 500) {
                // Server error - hide details from user for security
                message = 'A server error occurred. Please check the logs.';
            } else {
                // Other errors (403, 404, etc) - use message from server or default
                message = error.response.data?.message || message;
            }
        }

        uploadError.value = message;
        showError(message);
    } finally {
        isUploading.value = false;
        if (fileInput.value) fileInput.value.value = '';
    }
};

const remove = () => {
    emit('update:modelValue', null);
    previewUrl.value = null;
    filename.value = null;
};
</script>

<template>
    <div
        class="border-2 border-dashed border-gray-300 dark:border-gray-600 rounded-lg p-6 flex flex-col items-center justify-center bg-gray-50 dark:bg-gray-800 hover:bg-gray-100 dark:hover:bg-gray-700 transition-colors">
        <p v-if="uploadError" role="alert" class="text-red-600 mb-3">{{ uploadError }}</p>
        <div v-if="modelValue" class="text-center">
            <div v-if="previewUrl" class="mb-2">
                <img v-if="previewUrl.match(/\.(jpeg|jpg|gif|png)$/i)" :src="previewUrl"
                    class="max-h-32 mx-auto rounded shadow-sm" />
                <div v-else
                    class="text-gray-500 dark:text-gray-400 text-sm p-4 bg-white dark:bg-gray-900 rounded border dark:border-gray-700">
                    {{ filename }}</div>
            </div>
            <div v-else class="text-sm text-gray-500 dark:text-gray-400 mb-2">
                Media ID: {{ modelValue }}
            </div>
            <button type="button" @click="remove" class="text-red-600 dark:text-red-400 text-sm hover:underline">Remove
                Media</button>
        </div>

        <div v-else class="text-center w-full">
            <template v-if="isUploading">
                <div class="animate-pulse flex flex-col items-center">
                    <div class="h-4 w-4 bg-indigo-500 rounded-full mb-2"></div>
                    <span class="text-sm text-gray-500 dark:text-gray-400">Uploading...</span>
                </div>
            </template>
            <template v-else>
                <input ref="fileInput" type="file" class="hidden" @change="upload" />
                <button type="button" @click="fileInput?.click()"
                    class="bg-white dark:bg-gray-700 border border-gray-300 dark:border-gray-600 text-gray-700 dark:text-gray-200 px-4 py-2 rounded-md hover:bg-gray-50 dark:hover:bg-gray-600 focus:outline-none focus:ring-2 focus:ring-indigo-500 focus:ring-offset-2">
                    Select File
                </button>
                <p class="text-xs text-gray-500 dark:text-gray-400 mt-2">Files up to 2 MB</p>
            </template>
        </div>
    </div>
</template>
