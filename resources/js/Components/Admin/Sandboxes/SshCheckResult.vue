<template>
    <div class="space-y-3">
        <div :class="[
            'p-3 rounded-lg text-sm font-medium',
            result.check.ok
                ? (isDark ? 'bg-green-900 bg-opacity-50 text-green-200' : 'bg-green-50 text-green-800')
                : (isDark ? 'bg-red-900 bg-opacity-50 text-red-200' : 'bg-red-50 text-red-800')
        ]">
            {{ result.check.ok ? t('hv_ssh_ready') : result.check.error }}
        </div>

        <div v-if="account" :class="['text-sm', isDark ? 'text-gray-300' : 'text-gray-700']">
            {{ t('hv_ssh_account', { user: account.user, uid: account.uid, home: account.home }) }}
            <span v-if="account.sudo" :class="['ml-2 font-semibold', isDark ? 'text-yellow-300' : 'text-yellow-700']">
                {{ t('hv_ssh_has_sudo') }}
            </span>
        </div>

        <ul v-if="result.check.items?.length" class="grid grid-cols-1 sm:grid-cols-2 gap-1 text-sm">
            <li v-for="item in result.check.items" :key="item.key" class="flex items-center space-x-2">
                <span :class="item.ok ? 'text-green-500' : (item.required ? 'text-red-500' : 'text-yellow-500')">
                    {{ item.ok ? '✓' : (item.required ? '✗' : '–') }}
                </span>
                <span :class="isDark ? 'text-gray-300' : 'text-gray-700'">
                    {{ item.label }}<span v-if="!item.required" class="opacity-60"> ({{ t('hv_ssh_recommended') }})</span>
                </span>
            </li>
        </ul>

        <div v-if="result.hints?.length">
            <div :class="['text-sm mb-1', isDark ? 'text-gray-400' : 'text-gray-600']">{{ t('hv_ssh_install_on_host') }}</div>
            <CopyBlock :text="result.hints.join('\n')" :isDark="isDark" />
        </div>

        <div v-if="result.setup?.length">
            <div :class="['text-sm mb-1', isDark ? 'text-gray-400' : 'text-gray-600']">{{ t('hv_ssh_key_not_installed') }}</div>
            <CopyBlock :text="result.setup.join('\n')" :isDark="isDark" />
        </div>
    </div>
</template>

<script setup>
import { computed } from 'vue';
import { useI18n } from 'vue-i18n';
import CopyBlock from './CopyBlock.vue';

const props = defineProps({
    // { check: {ok, error, account, items}, hints: [], setup: [] }
    result: { type: Object, required: true },
    isDark: { type: Boolean, default: false },
});
const { t } = useI18n();
const account = computed(() => props.result.check.account && props.result.check.account.user ? props.result.check.account : null);
</script>
