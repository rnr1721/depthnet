<template>
    <div class="fixed inset-0 z-50 overflow-y-auto" role="dialog" aria-modal="true" @keydown.esc="$emit('close')">
        <div class="fixed inset-0 bg-black/50" @click="$emit('close')"></div>
        <div class="relative flex items-center justify-center min-h-screen px-4 pointer-events-none">
            <form @submit.prevent="submit" :class="[
                'pointer-events-auto w-full max-w-2xl rounded-2xl shadow-2xl border my-8',
                isDark ? 'bg-gray-800 border-gray-700 text-gray-200' : 'bg-white border-gray-200 text-gray-800'
            ]">
                <h3 :class="['px-6 py-4 border-b text-lg font-semibold', isDark ? 'border-gray-700' : 'border-gray-200']">
                    {{ price ? t('usage_price_edit') : t('usage_price_add') }}
                </h3>

                <div class="px-6 py-4 space-y-4">
                    <!-- Templates -->
                    <div v-if="!price && templates.length" class="flex flex-wrap items-center gap-2">
                        <span :class="['text-sm', mutedClass]">{{ t('usage_template') }}</span>
                        <button v-for="tpl in templates" :key="tpl.label" type="button" @click="fill(tpl)" :class="[
                            'px-3 py-1 rounded-lg text-sm border',
                            isDark ? 'border-gray-600 hover:bg-gray-700' : 'border-gray-300 hover:bg-gray-100'
                        ]">{{ tpl.label }}</button>
                    </div>
                    <p v-if="template?.as_of" :class="[
                        'p-3 rounded-xl text-sm',
                        isDark ? 'bg-amber-900 bg-opacity-40 text-amber-200' : 'bg-amber-50 text-amber-800'
                    ]">
                        {{ t('usage_template_note', { date: template.as_of }) }}
                        <a :href="template.source" target="_blank" rel="noopener" class="underline break-all">{{ template.source }}</a>
                    </p>

                    <div class="grid sm:grid-cols-3 gap-4">
                        <label class="block">
                            <span :class="labelClass">{{ t('usage_provider') }}</span>
                            <input v-model.trim="form.provider" list="usage-providers" required :class="inputClass" />
                            <datalist id="usage-providers">
                                <option v-for="p in providers" :key="p" :value="p" />
                            </datalist>
                        </label>
                        <label class="block">
                            <span :class="labelClass">{{ t('usage_model') }}</span>
                            <input v-model.trim="form.model" list="usage-models" required :class="inputClass" />
                            <datalist id="usage-models">
                                <option v-for="m in models" :key="m" :value="m" />
                            </datalist>
                            <span :class="['text-xs', mutedClass]">{{ t('usage_model_hint') }}</span>
                        </label>
                        <label class="block">
                            <span :class="labelClass">{{ t('usage_from') }}</span>
                            <input v-model="form.effective_from" type="datetime-local" required :class="inputClass" />
                            <span :class="['text-xs', mutedClass]">{{ timezone }}</span>
                        </label>
                    </div>

                    <div>
                        <p :class="['text-sm mb-2', mutedClass]">{{ t('usage_per_million') }}</p>
                        <div class="grid grid-cols-2 sm:grid-cols-4 gap-4">
                            <label v-for="field in money" :key="field.key" class="block">
                                <span :class="labelClass">{{ field.label }}</span>
                                <input v-model="form[field.key]" type="number" min="0" step="any"
                                    :required="field.required" :class="inputClass" />
                            </label>
                        </div>
                        <p :class="['text-xs mt-1', mutedClass]">{{ t('usage_cache_hint') }}</p>
                    </div>

                    <!-- Peak -->
                    <label class="flex items-center gap-2">
                        <input v-model="hasPeak" type="checkbox" class="rounded" />
                        <span class="text-sm font-medium">{{ t('usage_peak_on') }}</span>
                    </label>
                    <div v-if="hasPeak" class="space-y-4">
                        <div class="grid sm:grid-cols-3 gap-4">
                            <label class="block sm:col-span-2">
                                <span :class="labelClass">{{ t('usage_peak_windows') }}</span>
                                <input v-model="peak.windows" required placeholder="01:00-04:00, 06:00-10:00" :class="inputClass" />
                            </label>
                            <label class="block">
                                <span :class="labelClass">{{ t('usage_peak_multiplier') }}</span>
                                <input v-model="peak.multiplier" type="number" min="0.01" step="any" required :class="inputClass" />
                            </label>
                        </div>
                        <fieldset>
                            <legend :class="labelClass">{{ t('usage_peak_days') }}</legend>
                            <div class="flex flex-wrap gap-3">
                                <label v-for="d in 7" :key="d" class="flex items-center gap-1 text-sm">
                                    <input v-model="peak.days" type="checkbox" :value="d" class="rounded" />{{ dayName(d) }}
                                </label>
                            </div>
                        </fieldset>
                        <div class="grid sm:grid-cols-3 gap-4">
                            <label class="block">
                                <span :class="labelClass">{{ t('usage_peak_timezone') }}</span>
                                <input v-model.trim="peak.timezone" required :class="inputClass" />
                            </label>
                            <label class="block sm:col-span-2">
                                <span :class="labelClass">{{ t('usage_peak_except') }}</span>
                                <input v-model="peak.except" placeholder="2027-01-01, 2027-02-08" :class="inputClass" />
                            </label>
                        </div>
                    </div>

                    <ul v-if="errors.length" :class="['text-sm list-disc pl-5', isDark ? 'text-red-400' : 'text-red-600']" role="alert">
                        <li v-for="e in errors" :key="e">{{ e }}</li>
                    </ul>
                </div>

                <div :class="['px-6 py-4 border-t flex justify-end gap-3', isDark ? 'border-gray-700' : 'border-gray-200']">
                    <button type="button" @click="$emit('close')" :class="[
                        'px-4 py-2 rounded-xl font-medium',
                        isDark ? 'bg-gray-700 hover:bg-gray-600' : 'bg-gray-100 hover:bg-gray-200'
                    ]">{{ t('usage_cancel') }}</button>
                    <button type="submit" :disabled="form.processing"
                        class="px-4 py-2 rounded-xl font-medium bg-indigo-600 hover:bg-indigo-700 text-white disabled:opacity-50">
                        {{ t('usage_save') }}
                    </button>
                </div>
            </form>
        </div>
    </div>
</template>

<script setup>
import { computed, reactive, ref } from 'vue';
import { useForm } from '@inertiajs/vue3';
import { useI18n } from 'vue-i18n';

const props = defineProps({
    price: { type: Object, default: null },
    known: { type: Array, default: () => [] },
    templates: { type: Array, default: () => [] },
    timezone: { type: String, required: true },
    isDark: { type: Boolean, default: false },
});
const emit = defineEmits(['close']);

const { t, te, locale } = useI18n();

// Start of today in the app's timezone, so today's calls get priced too
const today = () => new Intl.DateTimeFormat('sv-SE', { timeZone: props.timezone }).format(new Date()) + 'T00:00';

const form = useForm({
    provider: props.price?.provider ?? '',
    model: props.price?.model ?? '',
    effective_from: props.price?.effective_from ?? today(),
    input: props.price?.input ?? '',
    output: props.price?.output ?? '',
    cache_read: props.price?.cache_read ?? '',
    cache_write: props.price?.cache_write ?? '',
});

const hasPeak = ref(false);
const peak = reactive({ windows: '', multiplier: 2, days: [1, 2, 3, 4, 5], timezone: 'UTC', except: '' });
const template = ref(null);

const setPeak = (data) => {
    hasPeak.value = !!data;
    if (!data) return;
    peak.windows = data.windows.map((w) => w.join('-')).join(', ');
    peak.multiplier = data.multiplier;
    peak.days = [...data.days];
    peak.timezone = data.timezone;
    peak.except = (data.except ?? []).join(', ');
};
setPeak(props.price?.peak);

const fill = (tpl) => {
    template.value = tpl;
    for (const key of ['provider', 'model', 'input', 'output', 'cache_read', 'cache_write']) {
        form[key] = tpl[key] ?? '';
    }
    setPeak(tpl.peak);
};

const providers = computed(() => [...new Set([...props.known, ...props.templates].map((k) => k.provider))].sort());
const models = computed(() => ['*', ...props.known.filter((k) => k.provider === form.provider).map((k) => k.model)]);

const money = computed(() => [
    { key: 'input', label: t('usage_input'), required: true },
    { key: 'cache_read', label: t('usage_cache_read') },
    { key: 'cache_write', label: t('usage_cache_write') },
    { key: 'output', label: t('usage_output'), required: true },
]);

const dayName = (iso) => new Intl.DateTimeFormat(locale.value, { weekday: 'short', timeZone: 'UTC' })
    .format(new Date(Date.UTC(2024, 0, iso))); // 1 Jan 2024 was a Monday

const list = (text) => text.split(/[,;\n]+/).map((s) => s.trim()).filter(Boolean);
const errors = computed(() => [...new Set(Object.values(form.errors))].map((e) => (te(e) ? t(e) : e)));

const submit = () => {
    const options = { preserveScroll: true, onSuccess: () => emit('close') };
    const empty = (v) => (v === '' ? null : v);

    form.transform((data) => ({
        ...data,
        cache_read: empty(data.cache_read),
        cache_write: empty(data.cache_write),
        peak: hasPeak.value ? {
            timezone: peak.timezone,
            days: [...peak.days].sort(),
            windows: list(peak.windows).map((w) => w.split(/\s*[-–—]\s*/)),
            except: list(peak.except),
            multiplier: peak.multiplier,
        } : null,
    }));

    if (props.price) {
        form.put(route('admin.usage.prices.update', props.price.id), options);
    } else {
        form.post(route('admin.usage.prices.store'), options);
    }
};

const mutedClass = computed(() => (props.isDark ? 'text-gray-400' : 'text-gray-600'));
const labelClass = 'block text-sm font-medium mb-1';
const inputClass = computed(() => [
    'w-full rounded-xl border-0 ring-1 ring-inset focus:ring-2 focus:ring-indigo-500 px-3 py-2',
    props.isDark ? 'bg-gray-700 text-white ring-gray-600' : 'bg-gray-50 text-gray-900 ring-gray-300',
]);
</script>
