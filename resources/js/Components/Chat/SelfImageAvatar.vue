<template>
    <!--
      The agent's self-image as a small circle. Renders nothing at all when the
      agent has none: no initials, no placeholder face — absence, not a face
      the system chose for it.
    -->
    <button v-if="image" type="button" @click.stop="$emit('open')" :title="title"
        :class="['flex-shrink-0 rounded-full overflow-hidden ring-1 focus:outline-none focus:ring-2',
            isDark ? 'ring-gray-600 focus:ring-indigo-400' : 'ring-gray-300 focus:ring-indigo-500']"
        :style="{ width: size + 'px', height: size + 'px' }">
        <img :src="src" :alt="title" class="w-full h-full object-cover" loading="lazy" draggable="false" />
    </button>
</template>

<script setup>
import { computed } from 'vue';

const props = defineProps({
    image: { type: Object, default: null },   // { url, caption, set_at } | null
    size: { type: Number, default: 24 },
    isDark: { type: Boolean, default: false },
    name: { type: String, default: '' },
});

defineEmits(['open']);

/** Thumbnail twice the shown size (sharp on hi-dpi), from the server's sizes. */
const src = computed(() => {
    const want = props.size * 2;
    const size = [64, 128, 256, 512].find(s => s >= want) ?? 512;
    return `${props.image.url}&size=${size}`;
});

const title = computed(() => props.image?.caption || props.name);
</script>
