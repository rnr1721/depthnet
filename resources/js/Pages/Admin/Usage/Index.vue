<template>
    <PageTitle :title="t('usage_title')" />
    <div :class="['min-h-screen transition-colors duration-300', isDark ? 'bg-gray-900' : 'bg-gray-50']">
        <AdminHeader :title="t('usage_title')" :isAdmin="true" :sandbox-enabled="$page.props.sandboxEnabled" />

        <main class="max-w-7xl mx-auto py-8 px-4 sm:px-6 lg:px-8 space-y-6">
            <div v-if="$page.props.flash.success" :class="[
                'p-4 rounded-xl border-l-4',
                isDark ? 'bg-green-900 bg-opacity-50 border-green-400 text-green-200' : 'bg-green-50 border-green-400 text-green-800'
            ]">{{ $page.props.flash.success }}</div>
            <div v-if="$page.props.flash.error" :class="[
                'p-4 rounded-xl border-l-4',
                isDark ? 'bg-red-900 bg-opacity-50 border-red-400 text-red-200' : 'bg-red-50 border-red-400 text-red-800'
            ]">{{ $page.props.flash.error }}</div>

            <!-- Period and totals -->
            <section :class="[cardClass, 'p-6']">
                <div class="flex flex-wrap items-center gap-2 mb-6">
                    <select :value="presetId ?? ''" @change="setPreset($event.target.value)"
                        :aria-label="t('usage_agent')" :class="[
                            'w-full sm:w-64 rounded-xl border-0 ring-1 ring-inset focus:ring-2 focus:ring-indigo-500 px-4 py-2 text-sm',
                            isDark ? 'bg-gray-700 text-white ring-gray-600' : 'bg-gray-50 text-gray-900 ring-gray-300'
                        ]">
                        <option value="">{{ t('usage_all_agents') }}</option>
                        <option v-for="p in presets" :key="p.id" :value="p.id">{{ p.name }}</option>
                    </select>
                    <button v-for="p in periods" :key="p" type="button" @click="setPeriod(p)" :aria-pressed="p === days"
                        :class="[
                            'px-4 py-2 rounded-xl text-sm font-medium transition-colors focus:outline-none focus:ring-2 focus:ring-indigo-500',
                            p === days ? 'bg-indigo-600 text-white'
                                : (isDark ? 'bg-gray-700 text-gray-300 hover:bg-gray-600' : 'bg-gray-100 text-gray-700 hover:bg-gray-200')
                        ]">
                        {{ p === 1 ? t('usage_today') : t('usage_days', { n: p }) }}
                    </button>
                    <span :class="['ml-auto text-xs', mutedClass]">{{ t('usage_timezone', { tz: timezone }) }}</span>
                </div>

                <dl class="grid grid-cols-2 lg:grid-cols-5 gap-4">
                    <div v-for="item in totals" :key="item.label">
                        <dt :class="['text-xs mb-1', mutedClass]">{{ item.label }}</dt>
                        <dd :class="['text-2xl font-bold tabular-nums', isDark ? 'text-white' : 'text-gray-900']">
                            {{ item.value }}
                        </dd>
                    </div>
                </dl>

                <p v-if="report.total.unpriced > 0" :class="[
                    'mt-6 p-3 rounded-xl text-sm',
                    isDark ? 'bg-amber-900 bg-opacity-40 text-amber-200' : 'bg-amber-50 text-amber-800'
                ]">
                    {{ t('usage_unpriced_note', { n: num(report.total.unpriced) }) }}
                </p>
            </section>

            <p v-if="report.total.calls === 0" :class="[cardClass, 'p-8 text-center text-sm', mutedClass]">
                {{ t('usage_empty') }}
                <template v-if="presetId"><br>{{ t('usage_empty_helper') }}</template>
            </p>

            <!-- Breakdowns -->
            <template v-else>
                <section v-for="table in tables" :key="table.key" :class="cardClass">
                    <h2 :class="['px-6 pt-5 pb-3 text-lg font-semibold', isDark ? 'text-white' : 'text-gray-900']">
                        {{ table.title }}
                    </h2>
                    <div class="overflow-x-auto">
                        <table class="w-full text-sm">
                            <thead>
                                <tr :class="['text-left text-xs', mutedClass]">
                                    <th class="px-6 py-2 font-medium">{{ table.head }}</th>
                                    <th class="px-3 py-2 font-medium text-right">{{ t('usage_cost') }}</th>
                                    <th class="px-3 py-2 font-medium text-right">{{ t('usage_input') }}</th>
                                    <th class="px-3 py-2 font-medium text-right">{{ t('usage_cache') }}</th>
                                    <th class="px-3 py-2 font-medium text-right">{{ t('usage_output') }}</th>
                                    <th class="px-3 py-2 font-medium text-right">{{ t('usage_cycles') }}</th>
                                    <th class="px-6 py-2 font-medium text-right">{{ t('usage_calls') }}</th>
                                </tr>
                            </thead>
                            <tbody :class="['divide-y', isDark ? 'divide-gray-700 text-gray-200' : 'divide-gray-200 text-gray-800']">
                                <tr v-for="row in table.rows" :key="row.key">
                                    <td class="px-6 py-2 min-w-48">
                                        <button v-if="table.key === 'preset' && !row.deleted" type="button"
                                            @click="setPreset(row.preset_id)"
                                            :class="['text-left hover:underline', isDark ? 'text-indigo-400' : 'text-indigo-600']">
                                            {{ row.label }}
                                        </button>
                                        <div v-else>{{ row.label }}</div>
                                        <div :class="['mt-1 h-1 rounded', isDark ? 'bg-gray-700' : 'bg-gray-100']" aria-hidden="true">
                                            <div class="h-1 rounded bg-indigo-500" :style="{ width: row.share + '%' }"></div>
                                        </div>
                                    </td>
                                    <td class="px-3 py-2 text-right tabular-nums whitespace-nowrap">{{ cost(row) }}</td>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ num(row.input) }}</td>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ percent(row.cache_share) }}</td>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ num(row.output) }}</td>
                                    <td class="px-3 py-2 text-right tabular-nums">{{ num(row.cycles) }}</td>
                                    <td class="px-6 py-2 text-right tabular-nums">{{ num(row.calls) }}</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                </section>
            </template>

            <!-- Prices -->
            <section :class="cardClass">
                <div class="px-6 pt-5 pb-3 flex flex-wrap items-center justify-between gap-3">
                    <div>
                        <h2 :class="['text-lg font-semibold', isDark ? 'text-white' : 'text-gray-900']">
                            {{ t('usage_prices') }}
                        </h2>
                        <p :class="['text-sm', mutedClass]">{{ t('usage_prices_hint') }}</p>
                    </div>
                    <button type="button" @click="openPrice(null)"
                        class="px-4 py-2 rounded-xl font-medium bg-indigo-600 hover:bg-indigo-700 text-white focus:outline-none focus:ring-2 focus:ring-indigo-500">
                        {{ t('usage_price_add') }}
                    </button>
                </div>
                <p v-if="prices.length === 0" :class="['px-6 pb-6 text-sm', mutedClass]">{{ t('usage_prices_empty') }}</p>
                <div v-else class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr :class="['text-left text-xs', mutedClass]">
                                <th class="px-6 py-2 font-medium">{{ t('usage_model') }}</th>
                                <th class="px-3 py-2 font-medium">{{ t('usage_from') }}</th>
                                <th class="px-3 py-2 font-medium text-right">{{ t('usage_input') }}</th>
                                <th class="px-3 py-2 font-medium text-right">{{ t('usage_cache_read') }}</th>
                                <th class="px-3 py-2 font-medium text-right">{{ t('usage_output') }}</th>
                                <th class="px-3 py-2 font-medium">{{ t('usage_peak') }}</th>
                                <th class="px-6 py-2"></th>
                            </tr>
                        </thead>
                        <tbody :class="['divide-y', isDark ? 'divide-gray-700 text-gray-200' : 'divide-gray-200 text-gray-800']">
                            <tr v-for="p in prices" :key="p.id">
                                <td class="px-6 py-2">{{ p.provider }} / {{ modelName(p.model) }}</td>
                                <td class="px-3 py-2 whitespace-nowrap">{{ p.effective_from.replace('T', ' ') }}</td>
                                <td class="px-3 py-2 text-right tabular-nums">${{ p.input }}</td>
                                <td class="px-3 py-2 text-right tabular-nums">{{ p.cache_read === null ? '—' : '$' + p.cache_read }}</td>
                                <td class="px-3 py-2 text-right tabular-nums">${{ p.output }}</td>
                                <td class="px-3 py-2">
                                    <template v-if="p.peak">×{{ p.peak.multiplier }}, {{ windowsText(p.peak) }} {{ p.peak.timezone }}</template>
                                    <template v-else>—</template>
                                </td>
                                <td class="px-6 py-2 text-right whitespace-nowrap">
                                    <button type="button" @click="openPrice(p)"
                                        :class="['px-2 py-1 rounded hover:underline', isDark ? 'text-indigo-400' : 'text-indigo-600']">
                                        {{ t('usage_edit') }}
                                    </button>
                                    <button type="button" @click="removePrice(p)"
                                        :class="['px-2 py-1 rounded hover:underline', isDark ? 'text-red-400' : 'text-red-600']">
                                        {{ t('usage_delete') }}
                                    </button>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>
        </main>

        <PriceFormModal v-if="showPrice" :price="editing" :known="known" :templates="templates" :timezone="timezone"
            :is-dark="isDark" @close="showPrice = false" />
    </div>
</template>

<script setup>
import { computed, onMounted, onUnmounted, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import { router } from '@inertiajs/vue3';
import AdminHeader from '@/Components/AdminHeader.vue';
import PageTitle from '@/Components/PageTitle.vue';
import PriceFormModal from '@/Components/Admin/Usage/PriceFormModal.vue';

const { t, te, locale } = useI18n();

const props = defineProps({
    presets: { type: Array, default: () => [] },
    presetId: { type: Number, default: null },
    days: { type: Number, required: true },
    periods: { type: Array, required: true },
    timezone: { type: String, required: true },
    report: { type: Object, required: true },
    prices: { type: Array, default: () => [] },
    known: { type: Array, default: () => [] },
    templates: { type: Array, default: () => [] },
});

const isDark = ref(false);
const showPrice = ref(false);
const editing = ref(null);

const cardClass = computed(() => [
    'border shadow-xl rounded-2xl overflow-hidden',
    isDark.value ? 'bg-gray-800 border-gray-700' : 'bg-white border-gray-200',
]);
const mutedClass = computed(() => (isDark.value ? 'text-gray-400' : 'text-gray-600'));

// ── Formatting ───────────────────────────────────────────────────────────────
const num = (n) => new Intl.NumberFormat(locale.value).format(n);
const percent = (share) => (share === null ? '—' : (share * 100).toFixed(share > 0 && share < 0.1 ? 1 : 0) + '%');

// "≥" while some calls have no price: the real cost can only be higher
const cost = (row) => {
    if (row.calls > 0 && row.unpriced === row.calls) return t('usage_unknown');
    const value = row.cost > 0 && row.cost < 0.1 ? row.cost.toFixed(4) : row.cost.toFixed(2);
    return (row.unpriced > 0 ? '≥ $' : '$') + value;
};

const modelName = (model) => (model === '*' ? t('usage_any_model') : model);
const windowsText = (peak) => peak.windows.map((w) => w.join('–')).join(', ');

// ── Totals and tables ────────────────────────────────────────────────────────
const totals = computed(() => {
    const r = props.report.total;
    return [
        { label: t('usage_cost'), value: cost(r) },
        { label: t('usage_input'), value: num(r.input) },
        { label: t('usage_cache_share'), value: percent(r.cache_share) },
        { label: t('usage_output'), value: num(r.output) },
        { label: t('usage_cycles'), value: num(r.cycles) },
    ];
});

const phaseName = (phase) => (te('usage_phase_' + phase) ? t('usage_phase_' + phase) : phase);
const presetName = (row) => {
    if (row.name === null) return t('usage_no_preset');
    return row.deleted ? t('usage_deleted', { name: row.name }) : row.name;
};

// Bars compare cost, or input tokens while nothing in the table is priced
const withShare = (rows, key, label) => {
    const field = rows.some((r) => r.cost > 0) ? 'cost' : 'input';
    const max = Math.max(...rows.map((r) => r[field]), 0);
    return rows.map((r) => ({ ...r, key: key(r), label: label(r), share: max > 0 ? (r[field] / max) * 100 : 0 }));
};

const tables = computed(() => [
    ...(props.presetId === null ? [{
        key: 'preset', title: t('usage_by_agent'), head: t('usage_agent'),
        rows: withShare(props.report.by_preset, (r) => `${r.preset_id}:${r.name}`, presetName),
    }] : []),
    {
        key: 'phase', title: t('usage_by_phase'), head: t('usage_phase'),
        rows: withShare(props.report.by_phase, (r) => r.phase, (r) => phaseName(r.phase)),
    },
    {
        key: 'model', title: t('usage_by_model'), head: t('usage_model'),
        rows: withShare(props.report.by_model, (r) => `${r.provider}/${r.model}`, (r) => `${r.provider} / ${r.model}`),
    },
    ...(props.days > 1 ? [{
        key: 'day', title: t('usage_by_day'), head: t('usage_day'),
        rows: withShare(props.report.by_day, (r) => r.day, (r) => r.day),
    }] : []),
]);

// ── Actions ──────────────────────────────────────────────────────────────────
const open = (query) => router.get(route('admin.usage.index'), query, { preserveScroll: true });
const setPeriod = (days) => open({ days, ...(props.presetId ? { preset_id: props.presetId } : {}) });
const setPreset = (id) => open({ days: props.days, ...(id ? { preset_id: id } : {}) });

const openPrice = (price) => {
    editing.value = price;
    showPrice.value = true;
};

const removePrice = (price) => {
    if (confirm(t('usage_price_confirm_delete', { model: `${price.provider} / ${modelName(price.model)}` }))) {
        router.delete(route('admin.usage.prices.destroy', price.id), { preserveScroll: true });
    }
};

const onTheme = (event) => { isDark.value = event.detail.isDark; };

onMounted(() => {
    const saved = localStorage.getItem('chat-theme');
    if (saved === 'dark' || (!saved && window.matchMedia('(prefers-color-scheme: dark)').matches)) {
        isDark.value = true;
        document.documentElement.classList.add('dark');
    }
    window.addEventListener('theme-changed', onTheme);
});
onUnmounted(() => window.removeEventListener('theme-changed', onTheme));
</script>
