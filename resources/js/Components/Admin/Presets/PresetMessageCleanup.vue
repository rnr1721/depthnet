<template>
    <div
        :class="['p-6 rounded-xl border', isDark ? 'bg-gray-700 bg-opacity-50 border-gray-600' : 'bg-gray-50 border-gray-200']">
        <h4 :class="['text-lg font-semibold mb-2', isDark ? 'text-white' : 'text-gray-900']">
            {{ t('msg_cleanup_title') }}
        </h4>
        <p :class="['text-xs mb-4', isDark ? 'text-gray-400' : 'text-gray-500']">
            {{ t('msg_cleanup_desc') }}
        </p>

        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div>
                <label for="message_cleanup" :class="labelClass">{{ t('msg_cleanup_mode') }}</label>
                <select id="message_cleanup" :value="modelValue.message_cleanup ?? 'keep'"
                    @change="updateField('message_cleanup', $event.target.value)" :class="fieldClass">
                    <option v-for="mode in ['keep', 'prompts', 'delete']" :key="mode" :value="mode">
                        {{ t(`msg_cleanup_${mode}`) }}
                    </option>
                </select>
            </div>
            <div v-if="mode !== 'keep'">
                <label for="message_cleanup_days" :class="labelClass">{{ t('msg_cleanup_days') }}</label>
                <input id="message_cleanup_days" type="number" min="1" max="3650" step="1"
                    :value="modelValue.message_cleanup_days ?? 30"
                    @input="updateField('message_cleanup_days', parseInt($event.target.value) || null)"
                    :class="fieldClass" />
            </div>
        </div>

        <p v-if="mode !== 'keep'"
            :class="['text-xs mt-3', mode === 'delete' ? (isDark ? 'text-amber-300' : 'text-amber-700') : (isDark ? 'text-gray-400' : 'text-gray-500')]">
            {{ t(`msg_cleanup_${mode}_hint`) }}
        </p>
    </div>
</template>

<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';

const { t } = useI18n();

const props = defineProps({
    modelValue: { type: Object, required: true },
    isDark: { type: Boolean, default: false },
});

const emit = defineEmits(['update:modelValue']);

const mode = computed(() => props.modelValue.message_cleanup ?? 'keep');

const labelClass = computed(() => ['block text-sm font-medium mb-2', props.isDark ? 'text-white' : 'text-gray-900']);

const fieldClass = computed(() => [
    'w-full rounded-xl border-0 ring-1 ring-inset focus:ring-2 focus:ring-indigo-500 transition-all px-4 py-3',
    props.isDark ? 'bg-gray-600 text-white ring-gray-500' : 'bg-white text-gray-900 ring-gray-300'
]);

const updateField = (field, value) => {
    emit('update:modelValue', { ...props.modelValue, [field]: value });
};
</script>
