<template>
  <div :class="['relative flex-1 min-h-0 flex', isDark ? 'bg-gray-900 text-gray-200' : 'bg-gray-50 text-gray-800']">
    <!-- Main column -->
    <div class="flex-1 min-w-0 min-h-0 flex flex-col">
      <!-- Toolbar -->
      <div :class="[
        'flex items-center gap-2 px-3 py-2 border-b flex-shrink-0 text-sm',
        isDark ? 'border-gray-700 bg-gray-800' : 'border-gray-200 bg-white'
      ]">
        <span class="font-medium truncate">⌨️ {{ presetName || '…' }}</span>
        <span v-if="resultMode" :class="['px-1.5 py-0.5 rounded text-[10px] font-mono',
          isDark ? 'bg-gray-700 text-gray-300' : 'bg-gray-100 text-gray-600']">{{ resultMode }}</span>
        <div class="flex-1"></div>
        <button type="button" @click="showHelp = !showHelp" :class="[btnCls, showHelp ? activeBtn : '']"
          :title="t('console_plugins')">☰</button>
        <button type="button" @click="clearScreen" :class="btnCls" :title="t('console_clear')">🧹</button>
      </div>

      <!-- Warning (dismissible, remembered) -->
      <div v-if="!warningDismissed" :class="[
        'px-3 py-1.5 text-xs flex items-start gap-2 flex-shrink-0',
        isDark ? 'bg-yellow-900/40 text-yellow-200' : 'bg-yellow-50 text-yellow-800'
      ]">
        <span>⚠️</span>
        <span class="flex-1">{{ t('console_warning') }}</span>
        <button type="button" @click="dismissWarning" class="opacity-70 hover:opacity-100">✕</button>
      </div>

      <!-- Output -->
      <div ref="outEl" class="chat-scroll flex-1 min-h-0 overflow-y-auto p-3 space-y-4 font-mono text-xs">
        <div v-if="!entries.length" :class="['text-center py-12 font-sans text-sm', isDark ? 'text-gray-500' : 'text-gray-400']">
          {{ t('console_empty') }}
        </div>

        <div v-for="e in entries" :key="e.id" class="space-y-2">
          <!-- Input line -->
          <div class="flex items-start gap-2 group">
            <span class="text-indigo-400 select-none">❯</span>
            <pre class="flex-1 min-w-0 whitespace-pre-wrap break-words [overflow-wrap:anywhere]">{{ e.input }}</pre>
            <span v-if="e.durationMs !== null" :class="['tabular-nums', isDark ? 'text-gray-500' : 'text-gray-400']">
              {{ e.durationMs }} ms
            </span>
            <button type="button" @click="reuse(e)" :title="t('console_reuse')"
              class="opacity-0 group-hover:opacity-100 touch-visible transition-opacity">↺</button>
          </div>

          <div v-if="e.running" class="flex items-center gap-2 pl-5 opacity-70">
            <div class="animate-spin rounded-full h-3 w-3 border-b-2 border-indigo-500"></div>
            {{ t('console_running') }}
          </div>

          <div v-if="e.error" :class="['pl-5 whitespace-pre-wrap', isDark ? 'text-red-300' : 'text-red-600']">
            {{ e.error }}
          </div>

          <!-- One card per executed command -->
          <div v-for="(r, i) in e.results" :key="i" :class="[
            'ml-5 rounded-lg border overflow-hidden',
            r.success
              ? (isDark ? 'border-green-800' : 'border-green-200')
              : (isDark ? 'border-red-800' : 'border-red-200')
          ]">
            <div :class="[
              'px-2 py-1 flex items-center gap-2',
              r.success
                ? (isDark ? 'bg-green-900/40 text-green-300' : 'bg-green-50 text-green-700')
                : (isDark ? 'bg-red-900/40 text-red-300' : 'bg-red-50 text-red-700')
            ]">
              <span>{{ r.success ? '⚡' : '⚠️' }}</span>
              <span class="font-semibold flex-1">{{ r.plugin }}{{ r.method !== 'execute' ? ' ' + r.method : '' }}</span>
              <span class="tabular-nums opacity-70">{{ r.duration_ms }} ms</span>
              <button type="button" @click="copy(r.output)" :title="t('chat_copy')" class="opacity-70 hover:opacity-100">⧉</button>
            </div>

            <pre v-if="r.output" :class="[
              'p-2 whitespace-pre-wrap break-words [overflow-wrap:anywhere] max-h-[60vh] overflow-auto',
              isDark ? 'bg-black/30' : 'bg-white'
            ]">{{ r.output }}</pre>
            <div v-else :class="['p-2 italic', isDark ? 'text-gray-500' : 'text-gray-400']">{{ t('console_no_output') }}</div>

            <div v-if="r.truncated" :class="['px-2 pb-1 text-[11px]', isDark ? 'text-yellow-300' : 'text-yellow-700']">
              {{ t('console_truncated') }}
            </div>

            <!-- Images returned by the tool (native vision) -->
            <div v-if="r.images?.length" class="p-2 flex flex-wrap gap-2">
              <a v-for="(img, k) in r.images" :key="k" :href="img.src" target="_blank" rel="noopener" :title="img.name">
                <img :src="img.src" :alt="img.name" class="max-h-48 max-w-full sm:max-w-xs rounded border border-gray-500/30" />
              </a>
            </div>

            <!-- Execution meta: shown, not applied -->
            <details v-if="hasMeta(r)" :class="['px-2 pb-2', isDark ? 'text-gray-400' : 'text-gray-500']">
              <summary class="cursor-pointer select-none font-sans">{{ t('console_meta_not_applied') }}</summary>
              <pre class="mt-1 whitespace-pre-wrap break-all">{{ JSON.stringify(r.meta, null, 2) }}</pre>
            </details>
          </div>
        </div>
      </div>

      <!-- Autocomplete -->
      <div v-if="suggestions.length" :class="[
        'mx-2 mb-1 rounded-lg border shadow-lg max-h-56 overflow-y-auto font-mono text-xs flex-shrink-0',
        isDark ? 'bg-gray-800 border-gray-700' : 'bg-white border-gray-200'
      ]">
        <button v-for="(s, i) in suggestions" :key="s.label" type="button" @mousedown.prevent="applySuggestion(s)" :class="[
          'w-full text-left px-3 py-1 flex items-center gap-2',
          i === sugIndex
            ? (isDark ? 'bg-indigo-700 text-white' : 'bg-indigo-500 text-white')
            : (isDark ? 'hover:bg-gray-700' : 'hover:bg-gray-100')
        ]">
          <span class="flex-1">[{{ s.label }}]</span>
          <span v-if="!s.enabled" class="text-[10px] opacity-70">{{ t('console_disabled') }}</span>
        </button>
      </div>

      <!-- Input -->
      <div :class="[
        'px-2 pt-2 pb-[max(0.5rem,env(safe-area-inset-bottom))] border-t flex items-end gap-2 flex-shrink-0',
        isDark ? 'bg-gray-800 border-gray-700' : 'bg-white border-gray-200'
      ]">
        <textarea ref="inputEl" v-model="input" rows="1" spellcheck="false" autocapitalize="off" autocomplete="off"
          :placeholder="t('console_placeholder')" @keydown="onKeydown" @input="onInput" @click="updateSuggestions"
          :class="[
            'block flex-1 min-w-0 rounded-lg border-0 ring-1 ring-inset focus:ring-2 focus:ring-indigo-500 resize-none',
            'px-3 py-2 font-mono text-base lg:text-sm leading-relaxed',
            isDark ? 'bg-gray-700 text-white placeholder-gray-400 ring-gray-600' : 'bg-gray-50 text-gray-900 placeholder-gray-500 ring-gray-300'
          ]"></textarea>
        <button type="button" @click="run" :disabled="busy || !input.trim()" :title="t('console_run')" :class="[
          'px-4 py-2 rounded-lg font-medium flex-shrink-0 disabled:opacity-50',
          'bg-indigo-600 hover:bg-indigo-700 text-white'
        ]">▶</button>
      </div>
    </div>

    <!-- Plugins panel (overlay on mobile, side column on desktop) -->
    <div v-if="showHelp" :class="[
      'absolute inset-y-0 right-0 z-20 w-80 max-w-[90%] md:static md:max-w-none flex flex-col border-l shadow-xl md:shadow-none',
      isDark ? 'bg-gray-800 border-gray-700' : 'bg-white border-gray-200'
    ]">
      <div class="p-2 flex items-center gap-2 border-b flex-shrink-0" :class="isDark ? 'border-gray-700' : 'border-gray-200'">
        <input v-model="pluginFilter" type="search" :placeholder="t('console_filter')" :class="[
          'flex-1 min-w-0 rounded-lg border-0 ring-1 ring-inset px-2 py-1 text-base lg:text-sm',
          isDark ? 'bg-gray-700 text-gray-100 ring-gray-600' : 'bg-gray-50 text-gray-900 ring-gray-300'
        ]" />
        <button type="button" @click="loadPlugins(true)" :class="btnCls" :disabled="loadingPlugins" :title="t('log_reload')">⟳</button>
        <button type="button" @click="showHelp = false" :class="btnCls">✕</button>
      </div>

      <div class="flex-1 min-h-0 overflow-y-auto p-2 space-y-1 text-xs">
        <div v-if="pluginsError" :class="isDark ? 'text-red-300' : 'text-red-600'">{{ pluginsError }}</div>

        <div v-for="p in filteredPlugins" :key="p.name" :class="['rounded-lg', p.enabled ? '' : 'opacity-60']">
          <button type="button" @click="toggleOpen(p.name)" :class="[
            'w-full text-left px-2 py-1.5 rounded-lg flex items-center gap-2',
            isDark ? 'hover:bg-gray-700' : 'hover:bg-gray-100'
          ]">
            <span class="font-mono font-semibold">{{ p.name }}</span>
            <span v-if="!p.enabled" :class="['text-[10px] px-1 rounded', isDark ? 'bg-gray-700' : 'bg-gray-200']">
              {{ t('console_disabled') }}
            </span>
            <span class="flex-1"></span>
            <span class="opacity-50">{{ openPlugins.has(p.name) ? '▾' : '▸' }}</span>
          </button>

          <div v-if="openPlugins.has(p.name)" class="px-2 pb-2 space-y-2">
            <div v-if="p.description" :class="isDark ? 'text-gray-400' : 'text-gray-500'">{{ p.description }}</div>
            <div class="flex flex-wrap gap-1">
              <button v-for="m in p.methods" :key="m" type="button" @click="insertTemplate(p, m)" :class="[
                'px-1.5 py-0.5 rounded font-mono',
                isDark ? 'bg-gray-700 hover:bg-indigo-700' : 'bg-gray-100 hover:bg-indigo-100'
              ]">{{ m }}</button>
            </div>
            <details v-if="p.instructions.length">
              <summary class="cursor-pointer select-none" :class="isDark ? 'text-gray-400' : 'text-gray-500'">
                {{ t('console_instructions') }}
              </summary>
              <pre :class="['mt-1 p-2 rounded whitespace-pre-wrap break-words font-mono text-[11px]',
                isDark ? 'bg-black/30' : 'bg-gray-50']">{{ p.instructions.join('\n') }}</pre>
            </details>
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { ref, computed, watch, nextTick, onMounted } from 'vue';
import { useI18n } from 'vue-i18n';
import axios from 'axios';
import { copyText } from '@/Utils/markdown';

const { t } = useI18n();

const props = defineProps({
  presetId: { type: Number, default: null },
  isDark: Boolean,
  active: { type: Boolean, default: true },
});

const HISTORY_MAX = 100;
const ENTRIES_MAX = 200;

// ── State ──
const input = ref('');
const inputEl = ref(null);
const outEl = ref(null);
const busy = ref(false);

const presetName = ref('');
const resultMode = ref('');
const plugins = ref([]);
const pluginsFor = ref(null);       // preset id the list belongs to
const loadingPlugins = ref(false);
const pluginsError = ref('');
const pluginFilter = ref('');
const openPlugins = ref(new Set());
const showHelp = ref(localStorage.getItem('console_help_open') === 'true');
const warningDismissed = ref(localStorage.getItem('console_warning_dismissed') === 'true');

// Output per preset (in memory): switching presets keeps each one's screen.
const entriesByPreset = ref({});
const entries = computed(() => entriesByPreset.value[props.presetId] ?? []);
let seq = 0;

// History per preset (localStorage)
let historyIdx = -1;
let historyDraft = '';

const btnCls = computed(() => [
  'h-8 w-8 rounded-lg flex items-center justify-center transition-colors disabled:opacity-50 flex-shrink-0',
  props.isDark ? 'bg-gray-700 hover:bg-gray-600 text-gray-200' : 'bg-gray-100 hover:bg-gray-200 text-gray-700',
]);
const activeBtn = computed(() => (props.isDark ? '!bg-indigo-600 !text-white' : '!bg-indigo-500 !text-white'));

watch(showHelp, v => { try { localStorage.setItem('console_help_open', String(v)); } catch { } });

function dismissWarning() {
  warningDismissed.value = true;
  try { localStorage.setItem('console_warning_dismissed', 'true'); } catch { }
}

// ── Plugins ──
async function loadPlugins(force = false) {
  if (!props.presetId || (!force && pluginsFor.value === props.presetId)) return;
  loadingPlugins.value = true;
  pluginsError.value = '';
  try {
    const { data } = await axios.get(route('chat.console.plugins'), { params: { preset_id: props.presetId } });
    plugins.value = data.plugins || [];
    presetName.value = data.preset_name || '';
    resultMode.value = data.result_mode || '';
    pluginsFor.value = props.presetId;
  } catch (e) {
    pluginsError.value = e.response?.data?.message || e.message;
  } finally {
    loadingPlugins.value = false;
  }
}

const filteredPlugins = computed(() => {
  const q = pluginFilter.value.trim().toLowerCase();
  if (!q) return plugins.value;
  return plugins.value.filter(p => p.name.includes(q) || p.methods.some(m => m.includes(q)));
});

function toggleOpen(name) {
  const s = new Set(openPlugins.value);
  s.has(name) ? s.delete(name) : s.add(name);
  openPlugins.value = s;
}

/** "[plugin method]|[/plugin]" with the caret between the tags. */
function tagFor(plugin, method) {
  const open = method === 'execute' ? `[${plugin}]` : `[${plugin} ${method}]`;
  return { open, close: `[/${plugin}]` };
}

function insertTemplate(p, method) {
  const { open, close } = tagFor(p.name, method);
  const prefix = input.value && !input.value.endsWith('\n') ? input.value + '\n' : input.value;
  input.value = prefix + open + close;
  const caret = prefix.length + open.length;
  nextTick(() => {
    autoResize();
    const el = inputEl.value;
    if (!el) return;
    el.focus();
    el.setSelectionRange(caret, caret);
  });
  if (window.innerWidth < 768) showHelp.value = false;
}

// ── Autocomplete: "[jou" → [journal], [journal recent], … ──
const suggestions = ref([]);
const sugIndex = ref(0);
let sugMatch = null; // { start, end } of the "[query" being completed

const allCommands = computed(() => {
  const list = [];
  for (const p of plugins.value) {
    for (const m of p.methods) {
      list.push({ plugin: p.name, method: m, enabled: p.enabled, label: m === 'execute' ? p.name : `${p.name} ${m}` });
    }
  }
  return list;
});

function updateSuggestions() {
  const el = inputEl.value;
  if (!el || !plugins.value.length) { suggestions.value = []; return; }
  const caret = el.selectionStart ?? input.value.length;
  const before = input.value.slice(0, caret);
  const m = before.match(/\[([a-z][a-z0-9_]*(?: [a-z0-9_\-]*)?)?$/);
  if (!m) { suggestions.value = []; return; }
  const query = m[1] || '';
  sugMatch = { start: caret - m[0].length, end: caret };
  suggestions.value = allCommands.value.filter(c => c.label.startsWith(query)).slice(0, 12);
  sugIndex.value = 0;
}

function applySuggestion(s) {
  if (!sugMatch) return;
  const { open, close } = tagFor(s.plugin, s.method);
  const selfClosing = plugins.value.find(p => p.name === s.plugin)?.self_closing?.includes(s.method);
  const before = input.value.slice(0, sugMatch.start);
  const after = input.value.slice(sugMatch.end);
  input.value = before + open + close + after;
  const caret = before.length + open.length + (selfClosing ? close.length : 0);
  suggestions.value = [];
  nextTick(() => {
    autoResize();
    inputEl.value?.focus();
    inputEl.value?.setSelectionRange(caret, caret);
  });
}

// ── History ──
function historyKey() { return `console_history_${props.presetId}`; }
function readHistory() {
  try { return JSON.parse(localStorage.getItem(historyKey()) || '[]'); } catch { return []; }
}
function pushHistory(text) {
  const h = readHistory().filter(x => x !== text);
  h.push(text);
  try { localStorage.setItem(historyKey(), JSON.stringify(h.slice(-HISTORY_MAX))); } catch { }
  historyIdx = -1;
}
function browseHistory(dir) {
  const h = readHistory();
  if (!h.length) return false;
  if (historyIdx === -1) {
    if (dir > 0) return false;
    historyDraft = input.value;
    historyIdx = h.length;
  }
  historyIdx = Math.max(0, Math.min(h.length, historyIdx + dir));
  input.value = historyIdx === h.length ? historyDraft : h[historyIdx];
  if (historyIdx === h.length) historyIdx = -1;
  nextTick(() => {
    autoResize();
    const el = inputEl.value;
    if (el) el.setSelectionRange(input.value.length, input.value.length);
  });
  return true;
}

// ── Keyboard ──
function onKeydown(e) {
  // Autocomplete navigation
  if (suggestions.value.length) {
    if (e.key === 'ArrowDown') { e.preventDefault(); sugIndex.value = (sugIndex.value + 1) % suggestions.value.length; return; }
    if (e.key === 'ArrowUp') { e.preventDefault(); sugIndex.value = (sugIndex.value - 1 + suggestions.value.length) % suggestions.value.length; return; }
    if (e.key === 'Tab' || (e.key === 'Enter' && !e.ctrlKey && !e.metaKey)) {
      e.preventDefault();
      applySuggestion(suggestions.value[sugIndex.value]);
      return;
    }
    if (e.key === 'Escape') { suggestions.value = []; return; }
  }

  // Run: Ctrl/Cmd+Enter (plain Enter = newline: commands are often multi-line)
  if (e.key === 'Enter' && (e.ctrlKey || e.metaKey)) {
    e.preventDefault();
    run();
    return;
  }

  // History: only when it can't mean "move the caret between lines"
  const el = inputEl.value;
  if (e.key === 'ArrowUp' && el && !input.value.slice(0, el.selectionStart).includes('\n')) {
    if (browseHistory(-1)) e.preventDefault();
  } else if (e.key === 'ArrowDown' && el && !input.value.slice(el.selectionEnd).includes('\n')) {
    if (browseHistory(1)) e.preventDefault();
  }
}

function onInput() {
  autoResize();
  updateSuggestions();
}

function autoResize() {
  nextTick(() => {
    const el = inputEl.value;
    if (!el) return;
    el.style.height = 'auto';
    el.style.height = Math.min(el.scrollHeight, 220) + 'px';
  });
}

// ── Run ──
function addEntry(entry) {
  const id = props.presetId;
  const list = [...(entriesByPreset.value[id] ?? []), entry];
  entriesByPreset.value = { ...entriesByPreset.value, [id]: list.slice(-ENTRIES_MAX) };
  // Return the reactive proxy: mutating it later updates the screen.
  const stored = entriesByPreset.value[id];
  return stored[stored.length - 1];
}

function scrollToEnd() {
  nextTick(() => { const el = outEl.value; if (el) el.scrollTop = el.scrollHeight; });
}

async function run() {
  const text = input.value.trim();
  if (!text || busy.value || !props.presetId) return;

  busy.value = true;
  suggestions.value = [];
  pushHistory(text);

  const entry = addEntry({ id: ++seq, input: text, running: true, results: [], error: '', durationMs: null });
  input.value = '';
  autoResize();
  scrollToEnd();

  try {
    const { data } = await axios.post(route('chat.console.run'), { preset_id: props.presetId, input: text });
    entry.results = data.results || [];
    entry.error = data.error || '';
    entry.durationMs = data.duration_ms ?? null;
  } catch (e) {
    const d = e.response?.data;
    entry.error = d?.errors ? Object.values(d.errors).flat().join('\n') : (d?.message || e.message);
  } finally {
    entry.running = false;
    busy.value = false;
    scrollToEnd();
    nextTick(() => inputEl.value?.focus({ preventScroll: true }));
  }
}

function reuse(e) {
  input.value = e.input;
  nextTick(() => { autoResize(); inputEl.value?.focus(); });
}

function clearScreen() {
  entriesByPreset.value = { ...entriesByPreset.value, [props.presetId]: [] };
}

function hasMeta(r) {
  return r.meta && typeof r.meta === 'object' && Object.keys(r.meta).length > 0;
}

async function copy(text) {
  await copyText(text || '');
}

// ── Lifecycle ──
watch(() => [props.active, props.presetId], ([active]) => {
  if (active) {
    loadPlugins();
    nextTick(() => inputEl.value?.focus({ preventScroll: true }));
  }
});

onMounted(() => {
  if (props.active) loadPlugins();
});
</script>
