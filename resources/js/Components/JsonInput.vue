<script setup lang="ts">
import { ref, useId, watch } from 'vue';
const props = defineProps<{ modelValue?: unknown; label: string; required?: boolean }>();
const emit = defineEmits(['update:modelValue']);
const id = useId();
const raw = ref(typeof props.modelValue === 'string' ? props.modelValue : props.modelValue == null ? '' : JSON.stringify(props.modelValue, null, 2));
const error = ref('');
watch(() => props.modelValue, value => { if (typeof value !== 'string') raw.value = value == null ? '' : JSON.stringify(value, null, 2); });
const update = (event: Event) => {
    const input = event.target as HTMLTextAreaElement;
    raw.value = input.value;
    error.value = '';
    let value: unknown = null;
    try {
        if (raw.value.trim()) {
            value = JSON.parse(raw.value);
            if ((value === null && props.required) || (value !== null && typeof value !== 'object')) throw new Error();
        }
    } catch { error.value = 'Enter valid JSON (an object or array).'; value = raw.value; }
    input.setCustomValidity(error.value);
    emit('update:modelValue', value);
};
</script>
<template>
    <div>
        <label :for="id" class="block text-sm font-medium mb-1.5">{{ label }} (JSON)<span v-if="required"> *</span></label>
        <textarea :id="id" :value="raw" :required="required" :aria-invalid="!!error" :aria-describedby="error ? id + '-error' : undefined" rows="5" class="w-full rounded border p-3 font-mono text-sm dark:bg-gray-900" @input="update" />
        <p v-if="error" :id="id + '-error'" role="alert" class="text-sm text-red-600">{{ error }}</p>
    </div>
</template>
