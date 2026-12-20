<template>
    <!-- Where the metadata block used to be: how the agent chose to appear. Nothing when it has no self-image. -->
    <div v-if="image" :class="['flex-shrink-0 p-4 border-t flex flex-col items-center text-center gap-2',
        isDark ? 'border-gray-600' : 'border-gray-200']">
        <SelfImageAvatar :image="image" :size="112" :isDark="isDark" :name="name" @open="$emit('open')" />
        <div class="min-w-0 w-full">
            <div :class="['text-sm font-medium truncate', isDark ? 'text-gray-200' : 'text-gray-800']">{{ name }}</div>
            <p v-if="image.caption" :title="image.caption"
                :class="['text-xs italic line-clamp-2 mt-0.5', isDark ? 'text-gray-400' : 'text-gray-500']">
                “{{ image.caption }}”
            </p>
        </div>
    </div>
</template>

<script setup>
import SelfImageAvatar from './SelfImageAvatar.vue';

defineProps({
    image: { type: Object, default: null },
    name: { type: String, default: '' },
    isDark: { type: Boolean, default: false },
});

defineEmits(['open']);
</script>
