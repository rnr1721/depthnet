<template>
    <Teleport to="body">
        <div v-if="show" class="fixed inset-0 z-50 overflow-y-auto">
            <div class="fixed inset-0 bg-black/50 backdrop-blur-sm" @click="close"></div>

            <div class="flex min-h-full items-center justify-center p-4">
                <div :class="[
                    'relative w-full max-w-2xl rounded-2xl shadow-2xl border',
                    isDark ? 'bg-gray-800 border-gray-700' : 'bg-white border-gray-200'
                ]">
                    <!-- Header -->
                    <div :class="['px-6 py-5 border-b flex items-center justify-between', isDark ? 'border-gray-700' : 'border-gray-200']">
                        <div>
                            <h3 :class="['text-xl font-bold', isDark ? 'text-white' : 'text-gray-900']">
                                {{ pinHost ? t('hv_ssh_repin_title', { id: pinHost.id }) : t('hv_ssh_add_title') }}
                            </h3>
                            <p :class="['text-sm mt-1', muted]">{{ stepHint }}</p>
                        </div>
                        <button @click="close" :class="['p-2 rounded-lg', isDark ? 'text-gray-400 hover:bg-gray-700' : 'text-gray-500 hover:bg-gray-100']">✕</button>
                    </div>

                    <div class="px-6 py-5 space-y-5">
                        <div v-if="error" :class="['p-3 rounded-lg text-sm', isDark ? 'bg-red-900 bg-opacity-50 text-red-200' : 'bg-red-50 text-red-800']">
                            {{ error }}
                        </div>

                        <!-- Step 1: where -->
                        <div v-if="step === 'form'" class="space-y-4">
                            <template v-if="!pinHost">
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                    <label class="block">
                                        <span :class="label">{{ t('hv_ssh_name') }}</span>
                                        <input v-model="form.name" :class="input" placeholder="build-vm" />
                                        <span :class="['text-xs', muted]">{{ t('hv_ssh_name_hint') }}</span>
                                    </label>
                                    <label class="block">
                                        <span :class="label">{{ t('hv_ssh_user') }}</span>
                                        <input v-model="form.username" :class="input" placeholder="depthnet-agent" />
                                        <span :class="['text-xs', muted]">{{ t('hv_ssh_user_hint') }}</span>
                                    </label>
                                    <label class="block">
                                        <span :class="label">{{ t('hv_ssh_host') }}</span>
                                        <input v-model="form.host" :class="input" placeholder="10.0.0.5" />
                                    </label>
                                    <label class="block">
                                        <span :class="label">{{ t('hv_ssh_port') }}</span>
                                        <input v-model.number="form.port" type="number" min="1" max="65535" :class="input" />
                                    </label>
                                </div>
                                <label class="block">
                                    <span :class="label">{{ t('hv_ssh_description') }}</span>
                                    <input v-model="form.description" :class="input" :placeholder="t('hv_ssh_description_ph')" />
                                </label>
                            </template>
                            <p v-else :class="['text-sm', muted]">{{ t('hv_ssh_repin_intro', { target: pinHost.target }) }}</p>
                        </div>

                        <!-- Step 2: fingerprints -->
                        <div v-if="step === 'confirm'" class="space-y-4">
                            <div v-if="pinHost">
                                <div :class="label">{{ t('hv_ssh_pinned_now') }}</div>
                                <Fingerprints :fps="pinHost.fingerprints" :isDark="isDark" />
                            </div>
                            <div>
                                <div :class="label">{{ t('hv_ssh_scanned') }} {{ scan.host }}:{{ scan.port }}</div>
                                <Fingerprints :fps="scan.fingerprints" :isDark="isDark" />
                            </div>
                            <div>
                                <div :class="['text-sm mb-1', muted]">{{ t('hv_ssh_compare_on_host') }}</div>
                                <CopyBlock text='for f in /etc/ssh/ssh_host_*_key.pub; do ssh-keygen -lf "$f"; done' :isDark="isDark" />
                            </div>
                            <label class="flex items-start space-x-2 cursor-pointer">
                                <input type="checkbox" v-model="trusted" class="mt-1" />
                                <span :class="['text-sm', isDark ? 'text-gray-200' : 'text-gray-800']">{{ t('hv_ssh_fingerprints_match') }}</span>
                            </label>
                        </div>

                        <!-- Step 3: install the key -->
                        <div v-if="step === 'setup'" class="space-y-4">
                            <p :class="['text-sm', isDark ? 'text-gray-200' : 'text-gray-800']">
                                {{ t('hv_ssh_setup_intro', { host: created.host, user: created.username }) }}
                            </p>
                            <CopyBlock :text="setup.join('\n')" :isDark="isDark" />
                            <p :class="['text-xs', muted]">{{ t('hv_ssh_setup_no_sudo') }}</p>
                            <CheckResult v-if="checkResult" :result="checkResult" :isDark="isDark" />
                        </div>
                    </div>

                    <!-- Footer -->
                    <div :class="['px-6 py-4 border-t flex justify-end space-x-3', isDark ? 'border-gray-700' : 'border-gray-200']">
                        <button @click="close" :class="secondaryBtn">{{ step === 'setup' ? t('hv_ssh_done') : t('hv_cancel') }}</button>
                        <button v-if="step === 'form'" @click="doScan" :disabled="busy || !canScan" :class="primaryBtn">
                            {{ busy ? t('hv_ssh_scanning') : t('hv_ssh_scan') }}
                        </button>
                        <button v-if="step === 'confirm'" @click="pinHost ? doPin() : doRegister()" :disabled="busy || !trusted" :class="primaryBtn">
                            {{ pinHost ? t('hv_ssh_repin') : t('hv_ssh_trust_and_add') }}
                        </button>
                        <button v-if="step === 'setup'" @click="doCheck" :disabled="busy" :class="primaryBtn">
                            {{ busy ? t('hv_ssh_checking') : t('hv_ssh_check') }}
                        </button>
                    </div>
                </div>
            </div>
        </div>
    </Teleport>
</template>

<script setup>
import { ref, computed, watch } from 'vue';
import { useI18n } from 'vue-i18n';
import axios from 'axios';
import Fingerprints from './SshFingerprints.vue';
import CopyBlock from './CopyBlock.vue';
import CheckResult from './SshCheckResult.vue';

const props = defineProps({
    show: { type: Boolean, default: false },
    isDark: { type: Boolean, default: false },
    // When set: re-pin this host instead of adding one.
    pinHost: { type: Object, default: null },
});
const emit = defineEmits(['close', 'changed']);
const { t } = useI18n();

const step = ref('form');
const busy = ref(false);
const error = ref(null);
const trusted = ref(false);
const scan = ref(null);
const created = ref(null);
const setup = ref([]);
const checkResult = ref(null);
const form = ref({ name: '', username: '', host: '', port: 22, description: '' });

const muted = computed(() => props.isDark ? 'text-gray-400' : 'text-gray-600');
const label = computed(() => ['block text-sm font-medium mb-1', props.isDark ? 'text-gray-300' : 'text-gray-700']);
const input = computed(() => [
    'w-full px-3 py-2 rounded-lg border text-sm focus:outline-none focus:ring-2 focus:ring-cyan-500',
    props.isDark ? 'bg-gray-900 border-gray-600 text-white' : 'bg-white border-gray-300 text-gray-900'
]);
const primaryBtn = 'px-5 py-2 rounded-xl font-semibold text-white bg-gradient-to-r from-cyan-600 to-purple-600 disabled:opacity-50 disabled:cursor-not-allowed';
const secondaryBtn = computed(() => ['px-5 py-2 rounded-xl font-semibold', props.isDark ? 'bg-gray-700 text-gray-200' : 'bg-gray-100 text-gray-800']);

const canScan = computed(() => props.pinHost || (form.value.name && form.value.username && form.value.host));
const stepHint = computed(() => ({
    form: props.pinHost ? t('hv_ssh_step_rescan') : t('hv_ssh_step_form'),
    confirm: t('hv_ssh_step_confirm'),
    setup: t('hv_ssh_step_setup'),
}[step.value]));

watch(() => props.show, (open) => {
    if (open) {
        step.value = 'form';
        error.value = null;
        trusted.value = false;
        scan.value = null;
        created.value = null;
        setup.value = [];
        checkResult.value = null;
        form.value = { name: '', username: '', host: '', port: 22, description: '' };
    }
});

const message = (e) => e?.response?.data?.message || e?.message || 'Error';

const doScan = async () => {
    busy.value = true;
    error.value = null;
    try {
        const target = props.pinHost
            ? { host: props.pinHost.host, port: props.pinHost.port }
            : { host: form.value.host.trim(), port: form.value.port || 22 };
        const res = await axios.post(route('admin.sandboxes.ssh.scan'), target);
        scan.value = res.data.data;
        step.value = 'confirm';
    } catch (e) {
        error.value = message(e);
    } finally {
        busy.value = false;
    }
};

const doRegister = async () => {
    busy.value = true;
    error.value = null;
    try {
        const res = await axios.post(route('admin.sandboxes.ssh.store'), {
            ...form.value,
            host: scan.value.host,
            port: scan.value.port,
            scan_token: scan.value.token,
        });
        created.value = res.data.data.host;
        setup.value = res.data.data.setup;
        step.value = 'setup';
        emit('changed');
    } catch (e) {
        error.value = message(e);
        // The token is used up on the server either way: scan again.
        step.value = 'form';
    } finally {
        busy.value = false;
    }
};

const doPin = async () => {
    busy.value = true;
    error.value = null;
    try {
        await axios.post(route('admin.sandboxes.ssh.pin', props.pinHost.name), { scan_token: scan.value.token });
        emit('changed');
        emit('close');
    } catch (e) {
        error.value = message(e);
        step.value = 'form';
    } finally {
        busy.value = false;
    }
};

const doCheck = async () => {
    busy.value = true;
    error.value = null;
    try {
        const res = await axios.post(route('admin.sandboxes.ssh.check', created.value.name));
        checkResult.value = res.data.data;
        emit('changed');
    } catch (e) {
        error.value = message(e);
    } finally {
        busy.value = false;
    }
};

const close = () => emit('close');
</script>
