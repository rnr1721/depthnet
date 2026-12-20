<template>
    <div :class="['rounded-lg p-3 font-mono text-xs space-y-1', isDark ? 'bg-gray-900 text-gray-200' : 'bg-gray-100 text-gray-800']">
        <div v-for="(fp, type) in fps" :key="type" class="flex flex-wrap gap-x-3">
            <span :class="['w-20 shrink-0', isDark ? 'text-cyan-400' : 'text-cyan-700']">{{ type }}</span>
            <span class="break-all">{{ fp }}</span>
        </div>
        <div v-if="!fps || Object.keys(fps).length === 0">—</div>
    </div>
</template>

<script setup>
defineProps({
    fps: { type: [Object, Array], default: () => ({}) },
    isDark: { type: Boolean, default: false },
});
</script>
