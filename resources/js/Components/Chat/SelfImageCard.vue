<template>
    <Transition enter-active-class="transition-opacity duration-200" enter-from-class="opacity-0"
        enter-to-class="opacity-100" leave-active-class="transition-opacity duration-150"
        leave-from-class="opacity-100" leave-to-class="opacity-0">
        <div v-if="show && image" class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black bg-opacity-70"
            @click.self="$emit('close')">
            <div :class="['w-full max-w-sm rounded-2xl shadow-2xl overflow-hidden',
                isDark ? 'bg-gray-800 text-gray-100' : 'bg-white text-gray-900']">
                <img :src="`${image.url}&size=512`" :alt="image.caption || name"
                    class="w-full aspect-square object-cover" draggable="false" />
                <div class="p-4 space-y-2">
                    <div class="flex items-baseline justify-between gap-3">
                        <h3 class="font-semibold truncate">{{ name }}</h3>
                        <span v-if="since" :class="['text-xs flex-shrink-0', isDark ? 'text-gray-400' : 'text-gray-500']">
                            {{ t('self_image_since', { date: since }) }}
                        </span>
                    </div>
                    <p v-if="image.caption" :class="['text-sm italic', isDark ? 'text-gray-300' : 'text-gray-700']">
                        “{{ image.caption }}”
                    </p>
                    <p :class="['text-xs', isDark ? 'text-gray-500' : 'text-gray-400']">
                        {{ t('self_image_about') }}
                    </p>
                    <div class="flex justify-end gap-2 pt-2">
                        <button v-if="isAdmin" type="button" @click="remove" :disabled="removing" :class="[
                            'px-3 py-1.5 text-sm rounded-md transition-colors disabled:opacity-50',
                            isDark ? 'text-red-300 hover:bg-red-900 hover:bg-opacity-40' : 'text-red-600 hover:bg-red-50'
                        ]">{{ t('self_image_remove') }}</button>
                        <button type="button" @click="$emit('close')" :class="[
                            'px-3 py-1.5 text-sm rounded-md transition-colors',
                            isDark ? 'bg-gray-700 hover:bg-gray-600' : 'bg-gray-100 hover:bg-gray-200'
                        ]">{{ t('self_image_close') }}</button>
                    </div>
                </div>
            </div>
        </div>
    </Transition>
</template>

<script setup>
import { ref, computed } from 'vue';
import { useI18n } from 'vue-i18n';

const { t, locale } = useI18n();

const props = defineProps({
    show: { type: Boolean, default: false },
    image: { type: Object, default: null },
    name: { type: String, default: '' },
    isDark: { type: Boolean, default: false },
    isAdmin: { type: Boolean, default: false },
});

const emit = defineEmits(['close', 'remove']);
const removing = ref(false);

const since = computed(() => {
    if (!props.image?.set_at) return '';
    try {
        return new Date(props.image.set_at).toLocaleDateString(locale.value, { day: 'numeric', month: 'long', year: 'numeric' });
    } catch {
        return '';
    }
});

/**
 * Moderation, not authorship: the admin can take it down, never choose one.
 * The agent is told the next time it looks at its self-image.
 */
function remove() {
    if (!window.confirm(t('self_image_remove_confirm'))) return;
    removing.value = true;
    emit('remove');
}
</script>
