<template>
    <div class="space-y-6 mb-8">
        <div v-for="b in enabledBackends" :key="b.key" :class="card">
            <!-- Backend header -->
            <div :class="['px-6 py-4 border-b flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3', border]">
                <div>
                    <div class="flex items-center flex-wrap gap-2">
                        <h2 :class="['text-lg font-bold', isDark ? 'text-white' : 'text-gray-900']">{{ b.name }}</h2>
                        <span :class="badge('cyan')">{{ t('hv_isolation_' + b.isolation) }}</span>
                        <span v-if="b.default" :class="badge('purple')">{{ t('hv_backend_default') }}</span>
                    </div>
                    <p :class="['text-sm mt-1 max-w-3xl', muted]">{{ b.description }}</p>
                </div>
                <div class="flex items-center gap-2 shrink-0">
                    <button @click="toggleNotes(b.key)" :class="smallBtn">
                        {{ openNotes[b.key] ? t('hv_hide_security') : t('hv_show_security') }}
                    </button>
                    <button v-if="b.key === 'ssh'" @click="openAdd" :class="primaryBtn">+ {{ t('hv_ssh_add') }}</button>
                </div>
            </div>

            <!-- Security notes & requirements -->
            <div v-if="openNotes[b.key]" :class="['px-6 py-4 border-b grid grid-cols-1 md:grid-cols-3 gap-4 text-sm', border]">
                <NoteList :title="t('hv_security_pros')" :items="b.security_notes.pros" color="green" :isDark="isDark" />
                <NoteList :title="t('hv_security_cons')" :items="b.security_notes.cons" color="gray" :isDark="isDark" />
                <NoteList :title="t('hv_security_watch')" :items="b.security_notes.watch" color="yellow" :isDark="isDark" />
                <div v-if="b.requirements.required.length || b.requirements.recommended.length" class="md:col-span-3">
                    <span :class="['font-medium', isDark ? 'text-gray-300' : 'text-gray-700']">{{ t('hv_requirements') }}:</span>
                    <span :class="muted"> {{ b.requirements.required.join(', ') }}</span>
                    <span v-if="b.requirements.recommended.length" :class="muted">
                        · {{ t('hv_ssh_recommended') }}: {{ b.requirements.recommended.join(', ') }}
                    </span>
                </div>
            </div>

            <!-- SSH hosts -->
            <div v-if="b.key === 'ssh'" class="px-6 py-4">
                <p v-if="!b.hosts.length" :class="['text-sm', muted]">{{ t('hv_ssh_no_hosts') }}</p>

                <div v-for="h in b.hosts" :key="h.id" :class="['py-3 border-b last:border-b-0', border]">
                    <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-3">
                        <div class="min-w-0">
                            <div class="flex items-center flex-wrap gap-2">
                                <span :class="['font-semibold', isDark ? 'text-white' : 'text-gray-900']">{{ h.id }}</span>
                                <span :class="['text-sm font-mono', muted]">{{ h.target }}</span>
                                <span :class="statusBadge(h)">{{ statusText(h) }}</span>
                            </div>
                            <div v-if="h.description" :class="['text-sm', muted]">{{ h.description }}</div>
                        </div>
                        <div class="flex flex-wrap items-center gap-2">
                            <button @click="check(h)" :disabled="busy[h.name]" :class="smallBtn">
                                {{ busy[h.name] === 'check' ? t('hv_ssh_checking') : t('hv_ssh_check') }}
                            </button>
                            <button @click="showSetup(h)" :class="smallBtn">{{ t('hv_ssh_setup') }}</button>
                            <button @click="pinHost = h" :class="smallBtn">{{ t('hv_ssh_repin') }}</button>
                            <button @click="toggle(h)" :disabled="busy[h.name]" :class="smallBtn">
                                {{ h.enabled ? t('hv_ssh_disable') : t('hv_ssh_enable') }}
                            </button>
                            <button @click="remove(h)" :disabled="busy[h.name]" :class="dangerBtn">{{ t('hv_ssh_remove') }}</button>
                        </div>
                    </div>

                    <div v-if="details[h.name]" class="mt-3">
                        <SshCheckResult v-if="details[h.name].check" :result="details[h.name]" :isDark="isDark" />
                        <div v-else-if="details[h.name].setup" class="space-y-2">
                            <div :class="['text-sm', muted]">{{ t('hv_ssh_setup_intro', { host: h.host, user: h.username }) }}</div>
                            <CopyBlock :text="details[h.name].setup.join('\n')" :isDark="isDark" />
                            <div :class="['text-xs', muted]">{{ t('hv_ssh_pinned_now') }}</div>
                            <SshFingerprints :fps="h.fingerprints" :isDark="isDark" />
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <!-- Backends that are off: one line each, with how to turn them on -->
        <div v-if="disabledBackends.length" :class="['text-sm px-1', muted]">
            <div v-for="b in disabledBackends" :key="b.key">
                {{ t('hv_backend_off', { name: b.name, env: b.enable_env }) }}
            </div>
        </div>

        <SshHostModal :show="showAdd || !!pinHost" :isDark="isDark" :pinHost="pinHost"
            @close="showAdd = false; pinHost = null" @changed="changed" />
    </div>
</template>

<script setup>
import { ref, computed, onMounted, h as hRender } from 'vue';
import { useI18n } from 'vue-i18n';
import axios from 'axios';
import SshHostModal from './SshHostModal.vue';
import SshCheckResult from './SshCheckResult.vue';
import SshFingerprints from './SshFingerprints.vue';
import CopyBlock from './CopyBlock.vue';

const props = defineProps({
    isDark: { type: Boolean, default: false },
});
const emit = defineEmits(['changed', 'loaded', 'notify']);
const { t } = useI18n();

const backends = ref([]);
const openNotes = ref({});
const busy = ref({});
const details = ref({});
const showAdd = ref(false);
const pinHost = ref(null);

const enabledBackends = computed(() => backends.value.filter(b => b.enabled));
const disabledBackends = computed(() => backends.value.filter(b => !b.enabled));

const card = computed(() => [
    'backdrop-blur-sm border shadow-xl rounded-2xl overflow-hidden',
    props.isDark ? 'bg-gray-800 bg-opacity-90 border-gray-700' : 'bg-white bg-opacity-90 border-gray-200'
]);
const border = computed(() => props.isDark ? 'border-gray-700' : 'border-gray-200');
const muted = computed(() => props.isDark ? 'text-gray-400' : 'text-gray-600');
const smallBtn = computed(() => [
    'px-3 py-1.5 rounded-lg text-sm font-medium transition-colors disabled:opacity-50',
    props.isDark ? 'bg-gray-700 text-gray-200 hover:bg-gray-600' : 'bg-gray-100 text-gray-800 hover:bg-gray-200'
]);
const dangerBtn = computed(() => [
    'px-3 py-1.5 rounded-lg text-sm font-medium transition-colors disabled:opacity-50',
    props.isDark ? 'bg-red-900 text-red-300 hover:bg-red-800' : 'bg-red-100 text-red-700 hover:bg-red-200'
]);
const primaryBtn = 'px-4 py-1.5 rounded-lg text-sm font-semibold text-white bg-gradient-to-r from-cyan-600 to-purple-600';

const badge = (color) => {
    const map = {
        cyan: props.isDark ? 'bg-cyan-900 text-cyan-200' : 'bg-cyan-100 text-cyan-800',
        purple: props.isDark ? 'bg-purple-900 text-purple-200' : 'bg-purple-100 text-purple-800',
        green: props.isDark ? 'bg-green-900 text-green-200' : 'bg-green-100 text-green-800',
        red: props.isDark ? 'bg-red-900 text-red-200' : 'bg-red-100 text-red-800',
        gray: props.isDark ? 'bg-gray-700 text-gray-300' : 'bg-gray-100 text-gray-700',
    };
    return 'px-2 py-0.5 rounded-full text-xs font-medium ' + map[color];
};

const statusText = (h) => {
    if (!h.enabled) return t('hv_ssh_status_disabled');
    if (!h.last_check_at) return t('hv_ssh_status_unchecked');
    return h.last_check?.ok ? t('hv_ssh_status_ok') : t('hv_ssh_status_failed');
};
const statusBadge = (h) => badge(!h.enabled ? 'gray' : (!h.last_check_at ? 'gray' : (h.last_check?.ok ? 'green' : 'red')));

// Small presentational list used in the security notes grid.
const NoteList = (p) => hRender('div', [
    hRender('div', { class: ['font-medium mb-1', p.isDark ? 'text-gray-200' : 'text-gray-800'] }, p.title),
    hRender('ul', { class: 'space-y-1' }, (p.items || []).map(i => hRender('li', {
        class: ['pl-3 border-l-2', {
            green: p.isDark ? 'border-green-500 text-gray-300' : 'border-green-500 text-gray-700',
            gray: p.isDark ? 'border-gray-500 text-gray-300' : 'border-gray-400 text-gray-700',
            yellow: p.isDark ? 'border-yellow-500 text-gray-300' : 'border-yellow-500 text-gray-700',
        }[p.color]]
    }, i))),
]);
NoteList.props = ['title', 'items', 'color', 'isDark'];

const message = (e) => e?.response?.data?.message || e?.message || 'Error';

const load = async () => {
    try {
        const res = await axios.get(route('admin.sandboxes.backends'));
        backends.value = res.data.data;
        emit('loaded', backends.value);
    } catch (e) {
        emit('notify', message(e), 'error');
    }
};

const changed = async () => {
    await load();
    emit('changed');
};

const toggleNotes = (key) => (openNotes.value = { ...openNotes.value, [key]: !openNotes.value[key] });
const openAdd = () => { pinHost.value = null; showAdd.value = true; };

const check = async (h) => {
    busy.value = { ...busy.value, [h.name]: 'check' };
    try {
        const res = await axios.post(route('admin.sandboxes.ssh.check', h.name));
        details.value = { ...details.value, [h.name]: res.data.data };
        await changed();
    } catch (e) {
        emit('notify', message(e), 'error');
    } finally {
        busy.value = { ...busy.value, [h.name]: null };
    }
};

const showSetup = async (h) => {
    if (details.value[h.name]?.setup && !details.value[h.name]?.check) {
        details.value = { ...details.value, [h.name]: null };
        return;
    }
    try {
        const res = await axios.get(route('admin.sandboxes.ssh.setup', h.name));
        details.value = { ...details.value, [h.name]: { setup: res.data.data.setup } };
    } catch (e) {
        emit('notify', message(e), 'error');
    }
};

const toggle = async (h) => {
    busy.value = { ...busy.value, [h.name]: 'toggle' };
    try {
        await axios.post(route('admin.sandboxes.ssh.toggle', h.name), { enabled: !h.enabled });
        await changed();
    } catch (e) {
        emit('notify', message(e), 'error');
    } finally {
        busy.value = { ...busy.value, [h.name]: null };
    }
};

const remove = async (h) => {
    if (!confirm(t('hv_ssh_confirm_remove', { id: h.id }))) return;
    busy.value = { ...busy.value, [h.name]: 'remove' };
    try {
        await axios.delete(route('admin.sandboxes.ssh.destroy', h.name));
        emit('notify', t('hv_ssh_removed', { id: h.id }));
        await changed();
    } catch (e) {
        emit('notify', message(e), 'error');
    } finally {
        busy.value = { ...busy.value, [h.name]: null };
    }
};

onMounted(load);
defineExpose({ load });
</script>
