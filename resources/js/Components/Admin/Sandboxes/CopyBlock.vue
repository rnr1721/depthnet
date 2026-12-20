<template>
    <div class="relative">
        <pre :class="[
            'text-xs p-3 pr-20 rounded-lg overflow-x-auto whitespace-pre-wrap break-all select-all font-mono',
            isDark ? 'bg-gray-900 text-gray-200' : 'bg-gray-100 text-gray-800'
        ]">{{ text }}</pre>
        <button @click="copy" :class="[
            'absolute top-2 right-2 px-2 py-1 rounded text-xs font-medium',
            isDark ? 'bg-gray-700 text-gray-200 hover:bg-gray-600' : 'bg-white text-gray-700 hover:bg-gray-200 border border-gray-300'
        ]">{{ copied ? t('hv_copied') : t('hv_copy') }}</button>
    </div>
</template>

<script setup>
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';

const props = defineProps({
    text: { type: String, required: true },
    isDark: { type: Boolean, default: false },
});
const { t } = useI18n();
const copied = ref(false);

const copy = async () => {
    try {
        await navigator.clipboard.writeText(props.text);
    } catch {
        // No clipboard API (plain http): fall back to a hidden textarea.
        const ta = document.createElement('textarea');
        ta.value = props.text;
        document.body.appendChild(ta);
        ta.select();
        document.execCommand('copy');
        document.body.removeChild(ta);
    }
    copied.value = true;
    setTimeout(() => (copied.value = false), 1500);
};
</script>
