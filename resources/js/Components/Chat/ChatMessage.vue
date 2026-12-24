<template>
  <div class="flex">
    <div :class="[
      'min-w-0 sm:min-w-[300px] max-w-[88%] sm:max-w-md lg:max-w-2xl xl:max-w-3xl rounded-2xl px-4 py-3 shadow-sm transition-all hover:shadow-md relative group',
      'break-words [overflow-wrap:anywhere]',
      message.pending ? 'opacity-60' : '',
      messageClass,
      message.role === 'user' ? 'ml-auto' : 'mr-auto'
    ]">

      <!-- Action buttons: delete + speak (shown on hover); none while sending -->
      <div v-if="!message.pending" :class="[
        'absolute top-2 right-2 flex items-center gap-1',
        'opacity-0 group-hover:opacity-100 transition-opacity touch-visible'
      ]">

        <!-- Speak button (only for suitable roles and if TTS is available) -->
        <button v-if="hasTTS && isSpeakable" @click="$emit('speak', message)"
          :title="isCurrentlySpeaking ? t('chat_tts_stop') : t('chat_tts_speak')" :class="[
            'w-6 h-6 rounded-full flex items-center justify-center transition-all',
            isCurrentlySpeaking
              ? (isDark ? 'bg-indigo-600 text-white' : 'bg-indigo-500 text-white')
              : (isDark ? 'text-gray-400 hover:bg-indigo-600 hover:text-white' : 'text-gray-500 hover:bg-indigo-500 hover:text-white')
          ]">
          <!-- Icon: if currently playing, stop -->
          <svg v-if="isCurrentlySpeaking" class="w-3 h-3" fill="currentColor" viewBox="0 0 24 24">
            <rect x="6" y="6" width="12" height="12" rx="1.5" />
          </svg>
          <!-- Icon: speaker -->
          <svg v-else class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
              d="M15.536 8.464a5 5 0 010 7.072M12 6v12m0 0L8 14H5a1 1 0 01-1-1v-2a1 1 0 011-1h3l4-4z" />
          </svg>
        </button>

        <!-- Copy source button (only for command role) -->
        <button v-if="showCopySource" @click.stop="copyCommand(message.content, message.id)" :class="[
          'w-6 h-6 rounded-full flex items-center justify-center transition-all',
          isDark ? 'text-gray-400 hover:bg-green-600 hover:text-white' : 'text-gray-500 hover:bg-green-500 hover:text-white'
        ]" :title="t('chat_copy_source') || 'Copy raw content'">
          <!-- Check mark after copying -->
          <svg v-if="copiedSourceId === message.id" class="w-3.5 h-3.5 text-green-400" fill="none" stroke="currentColor"
            viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
          </svg>
          <!-- Document icon (raw content) -->
          <svg v-else class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
              d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
          </svg>
        </button>

        <!-- System prompt button (admin only) -->
        <button v-if="isAdmin && hasSystemPrompt" @click="openSystemPrompt" :class="[
          'w-6 h-6 rounded-full flex items-center justify-center transition-all',
          isDark ? 'text-gray-400 hover:bg-violet-700 hover:text-white' : 'text-gray-500 hover:bg-violet-500 hover:text-white'
        ]" :title="t('chat_system_prompt')">
          <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
              d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4" />
          </svg>
        </button>

        <!-- Delete button (admin only: route is behind AdminMiddleware) -->
        <button v-if="isAdmin" @click="$emit('delete')" :class="[
          'w-6 h-6 rounded-full flex items-center justify-center',
          'hover:bg-red-500 hover:text-white',
          isDark ? 'text-gray-400 hover:bg-red-600' : 'text-gray-500 hover:bg-red-500'
        ]" :title="t('chat_delete_message')">
          <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"></path>
          </svg>
        </button>
      </div>

      <!-- System prompt modal -->
      <Teleport to="body">
        <Transition enter-active-class="transition-opacity duration-200" enter-from-class="opacity-0"
          enter-to-class="opacity-100" leave-active-class="transition-opacity duration-150"
          leave-from-class="opacity-100" leave-to-class="opacity-0">
          <div v-if="showSystemPromptModal"
            class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black bg-opacity-60"
            @click.self="showSystemPromptModal = false">
            <div :class="[
              'w-full max-w-3xl max-h-[80vh] rounded-2xl shadow-2xl flex flex-col',
              isDark ? 'bg-gray-900 border border-gray-700' : 'bg-white border border-gray-200'
            ]">
              <div :class="[
                'flex items-center justify-between px-5 py-4 border-b flex-shrink-0',
                isDark ? 'border-gray-700' : 'border-gray-200'
              ]">
                <div class="flex items-center gap-2">
                  <span class="text-violet-500">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" />
                    </svg>
                  </span>
                  <span :class="['font-semibold text-sm', isDark ? 'text-white' : 'text-gray-900']">
                    {{ t('chat_system_prompt') }}
                    <span :class="['ml-2 text-xs font-normal', isDark ? 'text-gray-400' : 'text-gray-500']">
                      #{{ message.id }}
                      <span v-if="systemPromptSize" class="ml-1 text-violet-400">{{ systemPromptSize }}</span>
                    </span>
                  </span>
                </div>
                <div class="flex items-center gap-2">
                  <button @click="copySystemPrompt" :class="[
                    'flex items-center gap-1.5 text-xs px-3 py-1.5 rounded-lg transition-all',
                    isDark ? 'bg-gray-700 hover:bg-gray-600 text-gray-300' : 'bg-gray-100 hover:bg-gray-200 text-gray-600'
                  ]">
                    <svg v-if="copiedSystemPrompt" class="w-3.5 h-3.5 text-green-400" fill="none" stroke="currentColor"
                      viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                    </svg>
                    <svg v-else class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                        d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z" />
                    </svg>
                    {{ copiedSystemPrompt ? t('chat_copied') : t('chat_copy') }}
                  </button>
                  <button @click="showSystemPromptModal = false" :class="[
                    'w-7 h-7 rounded-lg flex items-center justify-center transition-all',
                    isDark ? 'hover:bg-gray-700 text-gray-400' : 'hover:bg-gray-100 text-gray-500'
                  ]">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                      <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12" />
                    </svg>
                  </button>
                </div>
              </div>
              <div class="flex-1 overflow-y-auto p-5">
                <div v-if="systemPromptLoading" class="flex items-center justify-center py-12">
                  <div class="w-6 h-6 border-2 border-violet-500 border-t-transparent rounded-full animate-spin"></div>
                </div>
                <div v-else-if="systemPromptError" :class="[
                  'text-sm rounded-xl p-4',
                  isDark ? 'bg-red-900 text-red-300' : 'bg-red-50 text-red-600'
                ]">{{ systemPromptError }}</div>
                <pre v-else :class="[
                  'text-xs leading-relaxed whitespace-pre-wrap font-mono rounded-xl p-4',
                  isDark ? 'bg-gray-800 text-gray-200' : 'bg-gray-50 text-gray-800'
                ]">{{ systemPromptContent }}</pre>
              </div>
            </div>
          </div>
        </Transition>
      </Teleport>

      <!-- Message role label -->
      <div :class="['text-xs mb-2 font-medium', messageLabelColor]">
        {{ messageRoleLabel }}
      </div>

      <!-- Message content -->
      <!-- Pool message (multiple sources) -->
      <div v-if="poolSources" class="flex flex-col gap-2.5">
        <div v-for="(src, idx) in poolSources" :key="idx">
          <div class="text-xs text-indigo-200 opacity-75 mb-1">
            {{ src.source }}
          </div>
          <div class="text-sm leading-relaxed message-content" v-html="poolSourceHtml(src.content)" @click="onContentClick"></div>
          {{ formatSourceTime(src.timestamp) }}
          <span v-if="src.ago" :title="t('chat_pool_ago_hint')" class="cursor-help">
            ({{ src.ago }})
          </span>
          <span v-if="src.pulses_ago !== undefined" class="text-xs opacity-50 ml-1" :title="src.pulses_ago + ' pulses'">
            ⏱
          </span>
        </div>
      </div>

      <!-- Regular message content -->
      <div v-else-if="!contentDuplicatedInSystem" class="message-content leading-relaxed" v-html="formattedContent"
        @click="onContentClick">
      </div>

      <div v-else :class="['text-xs italic opacity-50', isDark ? 'text-gray-500' : 'text-gray-400']">
        {{ t('chat_response_shown_below') || 'Response shown below' }}
      </div>

      <!-- Images the agent sees natively (thumbnails; click opens full size) -->
      <div v-if="nativeImages.length" class="mt-2 flex flex-wrap gap-2">
        <a v-for="img in nativeImages" :key="img.index" :href="img.url" target="_blank" rel="noopener"
          class="relative block" :title="img.name">
          <img :src="img.url" :alt="img.name" loading="lazy" :class="[
            'max-h-48 max-w-full sm:max-w-xs rounded-lg object-cover border',
            message.role === 'user' ? 'border-indigo-400' : (isDark ? 'border-gray-600' : 'border-gray-200')
          ]" @error="onImageError(img.index)" />
          <span :title="t('chat_photo_native')" :class="[
            'absolute bottom-1 left-1 px-1.5 py-0.5 rounded text-[10px] leading-none',
            'bg-black/60 text-white'
          ]">👁</span>
        </a>
        <!-- File gone (history restored without files, etc.) -->
        <span v-for="idx in brokenImages" :key="`broken-${idx}`" :class="[
          'inline-flex items-center gap-1 px-2 py-1 rounded-lg text-xs',
          isDark ? 'bg-gray-700 text-gray-400' : 'bg-gray-100 text-gray-500'
        ]">🖼️ {{ imageRefs[idx]?.name }} — {{ t('chat_photo_unavailable') }}</span>
      </div>

      <!-- Commands -->
      <div v-for="command in extractedCommands" :key="command.id" :class="[
        'border rounded-md mt-2 mb-2',
        isDark ? 'bg-blue-900 border-blue-700' : 'bg-blue-50 border-blue-200'
      ]">
        <div @click="toggleCommand(command.id)" :class="[
          'font-semibold text-sm p-3 pb-2 flex items-center cursor-pointer transition-all duration-200 rounded-t-md',
          isDark ? 'text-blue-300' : 'text-blue-700 hover:text-blue-800'
        ]">
          <span class="mr-2 transition-transform duration-300 ease-out"
            :class="{ 'rotate-90': commandStates[command.id] }">
            <svg class="w-5 h-5 inline" fill="currentColor" viewBox="0 0 24 24">
              <path d="M8 5l8 7-8 7V5z" />
            </svg>
          </span>
          <span class="mr-2">{{ command.icon }}</span>
          <span class="flex-1">{{ command.name }}</span>

          <!-- Copy button -->
          <button @click.stop="copyCommand(command.content)" :class="[
            'w-6 h-6 rounded flex items-center justify-center transition-all ml-2',
            isDark ? 'text-blue-400 hover:bg-blue-700 hover:text-white' : 'text-blue-500 hover:bg-blue-200 hover:text-blue-800'
          ]" title="Copy">
            <!-- Check mark after copying -->
            <svg v-if="copiedCommandId === command.content" class="w-3.5 h-3.5 text-green-400" fill="none"
              stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
            </svg>
            <!-- Copy icon -->
            <svg v-else class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z" />
            </svg>
          </button>
        </div>
        <div :class="[
          'overflow-hidden transition-all duration-500 ease-in-out',
          commandStates[command.id] ? 'opacity-100' : 'max-h-0 opacity-0'
        ]">
          <div class="px-3 pb-3 transform transition-transform duration-300"
            :class="commandStates[command.id] ? 'translate-y-0' : '-translate-y-2'">
            <pre @click="selectAll" :class="[
              'p-2 rounded text-sm overflow-x-auto cursor-text select-all',
              isDark ? 'bg-gray-800 text-gray-100' : 'bg-gray-100 text-gray-800'
            ]"><code>{{ command.content }}</code></pre>
          </div>
        </div>
      </div>

      <!-- Tool Calls (new format) -->
      <div v-for="toolCall in extractedToolCalls" :key="toolCall.id" :class="[
        'border rounded-md mt-2 mb-2',
        isDark ? 'bg-blue-900 border-blue-700' : 'bg-purple-50 border-purple-200'
      ]">
        <div @click="toggleCommand(toolCall.id)" :class="[
          'font-semibold text-sm p-3 pb-2 flex items-center cursor-pointer transition-all duration-200 rounded-t-md',
          isDark ? 'text-blue-300' : 'text-blue-700 hover:text-blue-800'
        ]">
          <span class="mr-2 transition-transform duration-300 ease-out"
            :class="{ 'rotate-90': commandStates[toolCall.id] }">
            <svg class="w-5 h-5 inline" fill="currentColor" viewBox="0 0 24 24">
              <path d="M8 5l8 7-8 7V5z" />
            </svg>
          </span>
          <span class="mr-2">{{ toolCall.icon }}</span>
          <span class="flex-1">{{ toolCall.displayName }}</span>

          <!-- Copy arguments button -->
          <button @click.stop="copyCommand(JSON.stringify(toolCall.rawArguments, null, 2))" :class="[
            'w-6 h-6 rounded flex items-center justify-center transition-all ml-2',
            isDark ? 'text-blue-400 hover:bg-blue-700 hover:text-white' : 'text-blue-500 hover:bg-blue-200 hover:text-blue-800'
          ]" title="Copy arguments">
            <svg v-if="copiedCommandId === JSON.stringify(toolCall.rawArguments, null, 2)"
              class="w-3.5 h-3.5 text-green-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
            </svg>
            <svg v-else class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
              <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2"
                d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z" />
            </svg>
          </button>
        </div>
        <div :class="[
          'overflow-hidden transition-all duration-500 ease-in-out',
          commandStates[toolCall.id] ? 'opacity-100' : 'max-h-0 opacity-0'
        ]">
          <div class="px-3 pb-3 transform transition-transform duration-300"
            :class="commandStates[toolCall.id] ? 'translate-y-0' : '-translate-y-2'">
            <pre @click="selectAll" :class="[
              'p-2 rounded text-sm overflow-x-auto cursor-text select-all',
              isDark ? 'bg-gray-800 text-gray-100' : 'bg-gray-100 text-gray-800'
            ]"><code>{{ toolCall.content }}</code></pre>
          </div>
        </div>
      </div>

      <!-- Show/hide results -->
      <button v-if="hasCommandResults" @click="isResultsExpanded = !isResultsExpanded" :class="[
        'text-sm mt-2 mb-2 px-2 py-1 rounded transition-colors flex items-center',
        isDark ? 'text-blue-400 hover:text-blue-300 hover:bg-gray-700' : 'text-blue-600 hover:text-blue-800 hover:bg-blue-50'
      ]">
        <span class="mr-1 transition-transform duration-200" :class="{ 'rotate-90': isResultsExpanded }">
          <svg class="w-5 h-5 inline" fill="currentColor" viewBox="0 0 24 24">
            <path d="M8 5l8 7-8 7V5z" />
          </svg>
        </span>
        {{ isResultsExpanded ? t('chat_agent_results_show') : t('chat_agent_results_hide') }} {{ t('chat_agent_results')
        }}
      </button>

      <div v-if="hasCommandResults" :class="[
        'overflow-hidden transition-all duration-300 ease-out',
        isResultsExpanded ? 'opacity-100' : 'max-h-0 opacity-0'
      ]">
        <div v-if="commandResults" v-html="resultsHtml"></div>
      </div>

      <!-- Timestamp -->
      <div :class="[
        'text-xs mt-2 text-right opacity-75',
        message.role === 'user'
          ? 'text-indigo-200'
          : (isDark ? 'text-gray-400' : 'text-gray-500')
      ]">
        <span v-if="message.pending" class="inline-flex items-center gap-1">
          <svg class="w-3 h-3 animate-spin" fill="none" viewBox="0 0 24 24">
            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z" />
          </svg>
          {{ t('chat_sending') }}
        </span>
        <template v-else>{{ formatTime(message.created_at) }}</template>
      </div>
      <!-- File attachments -->
      <MessageAttachments v-if="message.metadata?.attachments?.length" :metadata="message.metadata" :isDark="isDark"
        :isAdmin="isAdmin" />

    </div>
  </div>
</template>

<script setup>
import { computed, ref, reactive } from 'vue';
import { useI18n } from 'vue-i18n';
import axios from 'axios';
import DOMPurify from 'dompurify';
import { renderMarkdownRaw, sanitizeHtml, mapOutsideCode, escapeHtml, handleMarkdownClick, copyText } from '@/Utils/markdown';
import MessageAttachments from '@/Components/Chat/MessageAttachments.vue';

const { t, locale } = useI18n();

const props = defineProps({
  message: Object,
  isDark: Boolean,
  appName: String,
  showAgentResults: Boolean,
  showCommandResults: Boolean,
  // TTS
  hasTTS: { type: Boolean, default: false },
  speakingMessageId: { type: [Number, String, null], default: null },
  presetName: { type: String, default: 'Agent' },
  isAdmin: { type: Boolean, default: false },
});

// ─── System prompt modal ──────────────────────────────────────────────────────
const showSystemPromptModal = ref(false);
const systemPromptLoading = ref(false);
const systemPromptContent = ref('');
const systemPromptError = ref('');
const copiedSystemPrompt = ref(false);

const hasSystemPrompt = computed(() =>
  ['assistant', 'thinking', 'command'].includes(props.message.role)
);

const contentDuplicatedInSystem = computed(() =>
  props.message.metadata?.content_duplicated_in_system === true
);

async function openSystemPrompt() {
  showSystemPromptModal.value = true;
  systemPromptLoading.value = true;
  systemPromptError.value = '';
  systemPromptContent.value = '';
  try {
    const res = await axios.get(`/chat/message/${props.message.id}/system-prompt`);
    systemPromptContent.value = res.data.system_prompt;
  } catch (e) {
    systemPromptError.value = e.response?.status === 404
      ? t('chat_system_prompt_none')
      : (e.response?.data?.error ?? 'Failed to load system prompt');
  } finally {
    systemPromptLoading.value = false;
  }
}

async function copySystemPrompt() {
  if (!systemPromptContent.value) return;
  try {
    await navigator.clipboard.writeText(systemPromptContent.value);
    copiedSystemPrompt.value = true;
    setTimeout(() => copiedSystemPrompt.value = false, 1500);
  } catch { }
}

const isResultsExpanded = ref(props.showAgentResults);
const commandStates = reactive({});

const copiedSourceId = ref(null);

// Copy command content to clipboard with fallback for older browsers
async function copyCommand(content, sourceId = null) {
  if (!(await copyText(content))) return;
  copiedCommandId.value = content;
  if (sourceId) {
    copiedSourceId.value = sourceId;
    setTimeout(() => copiedSourceId.value = null, 1500);
  }
  setTimeout(() => copiedCommandId.value = null, 1500);
}

const copiedCommandId = ref(null);

defineEmits(['delete', 'speak']);

const pluginIcons = {
  // Memory & Knowledge
  'vectormemory': '🧠',
  'memory': '📝',
  'journal': '📔',
  'person': '👤',
  'workspace': '📋',
  'skill': '📚',

  // Actions
  'run': '▶️',
  'shell': '💻',
  'browser': '🌐',
  'telegram': '📱',

  // State & Control
  'heart': '❤️',
  'being': '✨',
  'goal': '🎯',
  'rhythm': '⏰',

  // Communication
  'agent': '🤖',

  // Search & Retrieval
  'rag': '🔍',

  // Tasks
  'task': '✅',

  // Mood
  'mood': '😊',

  // MCP
  'mcp': '🔌',

  // Speak
  'speak': '💬',
};

// ─── TTS helpers ─────────────────────────────────────────────────────────────

/** Message is suitable for speech synthesis (role + no command results) */
const isSpeakable = computed(() => {
  const { role } = props.message;
  const content = props.message.content || '';
  if (role === 'thinking') return true;
  if (['system', 'assistant', 'speaking'].includes(role)) {
    return !content.includes('<system_output_results>');
  }
  return false;
});

/** Now this message is being spoken */
const isCurrentlySpeaking = computed(() =>
  props.speakingMessageId !== null &&
  props.speakingMessageId === props.message.id
);

// ─── Native-vision images ─────────────────────────────────────────────────────

/** References stored on the message (metadata.images) — no paths, no base64. */
const imageRefs = computed(() => {
  const refs = props.message.metadata?.images;
  return Array.isArray(refs) ? refs.filter(r => r && r.file) : [];
});

const brokenImageSet = ref(new Set());

const nativeImages = computed(() => {
  if (!props.message.id || props.message.pending) return [];
  return imageRefs.value
    .map((ref, index) => ({
      index,
      name: ref.name || 'image',
      url: route('chat.image', { messageId: props.message.id, index }),
    }))
    .filter(img => !brokenImageSet.value.has(img.index));
});

const brokenImages = computed(() => [...brokenImageSet.value]);

function onImageError(index) {
  brokenImageSet.value = new Set([...brokenImageSet.value, index]);
}

/** Names whose ```photo [name]``` marker is replaced by a thumbnail. */
const nativeImageNames = computed(() => new Set(imageRefs.value.map(r => r.name)));

// ─── Computed ─────────────────────────────────────────────────────────────────

const hasCommandResults = computed(() =>
  (props.message.content || '').includes('<system_output_results>')
);

const commandResults = computed(() => {
  const marker = '<system_output_results>';
  if (!(props.message.content || '').includes(marker)) return '';
  const lastIndex = props.message.content.lastIndexOf(marker);
  return lastIndex !== -1
    ? props.message.content.substring(lastIndex + marker.length).trim()
    : '';
});

const systemPromptSize = computed(() => {
  if (!systemPromptContent.value) return '';
  const kb = (new Blob([systemPromptContent.value]).size / 1024).toFixed(1);
  return `~${kb} KB`;
});

/**
 * Parses pool message — JSON with sources array.
 * Returns array of sources or null if plain text.
 */
const poolSources = computed(() => {
  if (props.message.role !== 'user') return null;
  const raw = props.message.content?.trim();
  if (!raw || !raw.startsWith('{')) return null;
  try {
    const parsed = JSON.parse(raw);
    if (Array.isArray(parsed.sources) && parsed.sources.length > 0) {
      return parsed.sources;
    }
  } catch {
    // not JSON — render as usual
  }
  return null;
});

function formatSourceTime(timestamp) {
  if (!timestamp) return '';
  try {
    return new Date(timestamp).toLocaleTimeString(locale.value, {
      hour: '2-digit', minute: '2-digit'
    });
  } catch {
    return '';
  }
}

const resultsHtml = computed(() => {
  if (!commandResults.value) return '';
  return DOMPurify.sanitize(`
    <div class="${props.isDark ? 'p-2 bg-slate-800 border-slate-600' : 'bg-gray-50 border-gray-300'} border-t-2 mt-4 pt-4">
      <div class="font-semibold ${props.isDark ? 'text-green-400' : 'text-green-700'} text-sm mb-2 flex items-center">
        <span class="mr-2">🤖</span> Command Results:
      </div>
      <pre class="${props.isDark ? 'bg-gray-900 text-gray-100' : 'bg-white text-gray-800'} p-3 rounded text-sm overflow-x-auto whitespace-pre-wrap"><code>${escapeHtml(commandResults.value)}</code></pre>
    </div>
  `);
});

const messageClass = computed(() => {
  const baseClasses = 'backdrop-blur-sm';
  switch (props.message.role) {
    case 'user': return `${baseClasses} bg-gradient-to-r from-indigo-600 to-indigo-700 text-white border border-indigo-500`;
    case 'assistant': return `${baseClasses} ${props.isDark ? 'bg-gray-800 text-gray-100 border border-gray-700' : 'bg-white text-gray-900 border border-gray-200'}`;
    case 'thinking': return `${baseClasses} ${props.isDark ? 'bg-gray-700 text-gray-300 border border-gray-600' : 'bg-gray-100 text-gray-700 border border-gray-300'}`;
    case 'speaking': return `${baseClasses} ${props.isDark ? 'bg-yellow-900 text-yellow-200 border border-yellow-800' : 'bg-yellow-50 text-yellow-900 border border-yellow-200'} italic`;
    case 'command': return `${baseClasses} ${props.isDark ? 'bg-green-900 text-green-200 border border-green-800' : 'bg-green-50 text-gray-800 border border-green-200'}`;
    default: return `${baseClasses} ${props.isDark ? 'bg-gray-800 text-gray-100 border border-gray-700' : 'bg-white text-gray-900 border border-gray-200'}`;
  }
});

const messageLabelColor = computed(() => {
  switch (props.message.role) {
    case 'user': return 'text-indigo-200';
    case 'assistant': return props.isDark ? 'text-indigo-400' : 'text-indigo-600';
    case 'thinking': return props.isDark ? 'text-gray-400' : 'text-gray-600';
    case 'speaking': return props.isDark ? 'text-yellow-400' : 'text-yellow-700';
    case 'command': return props.isDark ? 'text-green-400' : 'text-green-700';
    default: return props.isDark ? 'text-gray-400' : 'text-gray-600';
  }
});

const messageRoleLabel = computed(() => {
  const name = props.presetName || props.appName || 'Agent';
  switch (props.message.role) {
    case 'user': return '💬 ' + t('chat_input');
    case 'result': return '🇩 ' + props.appName;
    case 'thinking': return '💭 ' + name + ' ' + t('chat_thinking');
    case 'speaking': return '💬 ' + name + ' ' + t('chat_speaking');
    case 'command': return '⚡ ' + name + ' ' + t('chat_act');
    default: return '⚙️ ' + t('chat_system');
  }
});

const showCopySource = computed(() => {
  return props.message.role === 'command' || props.message.role === 'result' || props.message.role === 'system';
});

const extractedCommands = computed(() => {
  const commands = [];
  let commandCounter = 0;
  const content = props.message.content || '';

  const commandResultsMarker = '<system_output_results>';
  let userContent = content;
  if (content.includes(commandResultsMarker)) {
    const lastIndex = content.lastIndexOf(commandResultsMarker);
    if (lastIndex !== -1) userContent = content.substring(0, lastIndex).trim();
  }

  const commandRegex = /\[([a-z][a-z0-9_]*)(?: ([a-z][a-z0-9_]*))?\](.*?)\[\/\1(?:\s+[a-z][a-z0-9_]*)?\]/gs;
  let match;
  while ((match = commandRegex.exec(userContent)) !== null) {
    const [, plugin, method, commandContent] = match;

    if (plugin === 'agent' && !method) {
      continue;
    }

    const methodDisplay = method ? ` ${method}` : '';
    const pluginName = `${plugin}${methodDisplay}`;
    const commandId = `cmd_${props.message.id}_${commandCounter++}`;
    if (!(commandId in commandStates)) commandStates[commandId] = props.showCommandResults;
    commands.push({ id: commandId, name: pluginName, content: commandContent.trim(), icon: getPluginIcon(plugin, method) });
  }
  return commands;
});

const extractedToolCalls = computed(() => {
  const content = props.message.content;
  if (!content) return [];

  // Find the tool_calls JSON — try to parse the whole content first
  let toolCallsData = null;

  try {
    const parsed = JSON.parse(content);
    if (parsed.tool_calls) {
      toolCallsData = parsed.tool_calls.map(tc => ({
        id: tc.id,
        name: tc.function.name,
        arguments: JSON.parse(tc.function.arguments || '{}')
      }));
    }
  } catch {
    // Not pure JSON — try to find JSON substring
    const start = content.indexOf('{"tool_calls"');
    if (start !== -1) {
      // Find matching closing brace
      let depth = 0;
      let end = -1;
      for (let i = start; i < content.length; i++) {
        if (content[i] === '{') depth++;
        else if (content[i] === '}') {
          depth--;
          if (depth === 0) { end = i + 1; break; }
        }
      }
      if (end !== -1) {
        try {
          const parsed = JSON.parse(content.substring(start, end));
          if (parsed.tool_calls) {
            toolCallsData = parsed.tool_calls.map(tc => ({
              id: tc.id,
              name: tc.function.name,
              arguments: JSON.parse(tc.function.arguments || '{}')
            }));
          }
        } catch { }
      }
    }
  }

  if (!toolCallsData) return [];

  // Filtering agent speak - everything else remains unchanged
  const filteredCalls = toolCallsData.filter(tc => {
    const name = tc.name?.toLowerCase();
    if (name === 'speak') {
      const content = tc.arguments?.content || '';
      return /^[a-z][a-z0-9_]*:/.test(content.trim()); // handoff = show
    }
    return true; // all other calls are shown by default
  });

  if (filteredCalls.length === 0) return [];

  return filteredCalls.map((tc, idx) => {
    const method = tc.arguments?.method || '';
    const argsContent = (() => {
      const { method: _, ...rest } = tc.arguments || {};
      if (Object.keys(rest).length === 1 && rest.content) return rest.content;
      return JSON.stringify(rest, null, 2);
    })();

    const toolCallId = `tc_${props.message.id}_${idx}`;
    if (!(toolCallId in commandStates)) commandStates[toolCallId] = props.showCommandResults;

    return {
      id: toolCallId,
      plugin: tc.name,
      method,
      displayName: method ? `${tc.name} ${method}` : tc.name,
      content: argsContent,
      rawArguments: tc.arguments,
      icon: getPluginIcon(tc.name, method)
    };
  });
});

// Command tags: [plugin method]...[/plugin]
const COMMAND_RE = /\[([a-z][a-z0-9_]*)(?: ([a-z][a-z0-9_]*))?\](.*?)\[\/\1(?:\s+[a-z][a-z0-9_]*)?\]/gs;
// Unclosed tag. Excludes markdown links "[x](url)", reference defs "[x]: url",
// "[text][ref]", task lists "[x]" (min 2 chars). Applied only OUTSIDE code.
const UNCLOSED_RE = /(?<!\])\[([a-z][a-z0-9_]{1,})(?: ([a-z][a-z0-9_]*))?\](?![(:\[])(?![^[]*\[\/\1(?:\s+[a-z][a-z0-9_]*)?\])/g;

function warnChip(text, title) {
  const cls = props.isDark ? 'bg-red-900 text-red-300 border-red-700' : 'bg-red-100 text-red-700 border-red-300';
  return `<span class="${cls} border px-2 py-1 rounded text-sm font-mono" title="${escapeHtml(title)}"><span class="mr-1">⚠️</span>${escapeHtml(text)}</span>`;
}

function stripToolCallsJson(content) {
  const tcStart = content.indexOf('{"tool_calls"');
  if (tcStart === -1) return content;
  let depth = 0, end = -1;
  for (let i = tcStart; i < content.length; i++) {
    if (content[i] === '{') depth++;
    else if (content[i] === '}') {
      depth--;
      if (depth === 0) { end = i + 1; break; }
    }
  }
  return end === -1 ? content : content.substring(0, tcStart) + content.substring(end);
}

/**
 * Pipeline:
 *  1. cut tool_calls JSON and everything after <system_output_results>
 *  2. ```photo / ```file blocks -> slots (chips)
 *  3. strip complete command tags
 *  4. OUTSIDE code only: fake markers / unclosed tags -> slots (warnings)
 *  5. marked (raw HTML is escaped by renderer, no pre-escaping!)
 *  6. slots -> HTML, sanitize
 *
 * Slots use "%%DNSLOT0%%": markdown does not touch it (the old ___X___ form was
 * turned by marked into <em><strong>X</strong></em>, so chips never appeared).
 */
const formattedContent = computed(() => {
  let content = stripToolCallsJson(props.message.content || '');

  const marker = '<system_output_results>';
  const lastIndex = content.lastIndexOf(marker);
  if (lastIndex !== -1) content = content.substring(0, lastIndex).trim();

  const slots = [];
  const slot = (html) => { slots.push(html); return `%%DNSLOT${slots.length - 1}%%`; };

  if (props.message.role !== 'system') {
    content = extractChips(content, slot);
    content = content.replace(COMMAND_RE, '');
    content = mapOutsideCode(content, (part) => part
      .replace(/<system_output_results>/g, () => slot(warnChip(marker, 'Fake agent output marker from model')))
      .replace(UNCLOSED_RE, (m, plugin, method) =>
        slot(warnChip(`[${plugin}${method ? ' ' + method : ''}]`, 'Unclosed command tag')))
    );
  }

  return finalizeHtml(content, slots);
});

function finalizeHtml(markdownText, slots) {
  let html = renderMarkdownRaw(markdownText);
  html = html.replace(/%%DNSLOT(\d+)%%/g, (m, i) => slots[Number(i)] ?? '');
  return sanitizeHtml(html);
}

function onContentClick(event) {
  handleMarkdownClick(event, t('chat_copy'), '✓');
}


// ─── Methods ──────────────────────────────────────────────────────────────────

function toggleCommand(commandId) {
  commandStates[commandId] = !commandStates[commandId];
}

function formatTime(timestamp) {
  if (!timestamp) return '';
  return new Date(timestamp).toLocaleTimeString(locale.value, { hour: '2-digit', minute: '2-digit' });
}

function selectAll(event) {
  const el = event.target.closest('pre');
  if (!el) return;
  const range = document.createRange();
  range.selectNodeContents(el);
  const sel = window.getSelection();
  sel.removeAllRanges();
  sel.addRange(range);
}

function getPluginIcon(pluginName, method = null) {
  // Extract the base plugin name (without method)
  const baseName = pluginName.toLowerCase().split(' ')[0];

  // Special handling for agent methods
  if (baseName === 'agent') {
    const methodLower = method?.toLowerCase();
    if (methodLower === 'speak') return '💬';
    if (methodLower === 'handoff') return '🔄';
    if (methodLower === 'pause') return '⏸️';
    if (methodLower === 'resume') return '▶️';
    return '🤖';
  }

  // Return the icon from the mapping or a default one
  return pluginIcons[baseName] || '🛠️';
}

/** ```photo / ```file blocks -> chip slots. */
function extractChips(text, slot) {
  const chip = (kind, body) => {
    const safe = escapeHtml(body);
    const photo = kind === 'photo';
    const sum = photo
      ? (props.isDark ? 'bg-teal-900 text-teal-200' : 'bg-teal-50 text-teal-700')
      : (props.isDark ? 'bg-sky-900 text-sky-200' : 'bg-sky-50 text-sky-700');
    const border = photo
      ? (props.isDark ? 'border-teal-800' : 'border-teal-200')
      : (props.isDark ? 'border-sky-800' : 'border-sky-200');
    const textCls = props.isDark ? 'text-gray-300' : 'text-gray-600';
    const label = photo ? t('chat_photo_shown') : t('chat_file_shown');
    const inner = photo
      ? `<div class="${textCls} text-sm mt-1 pl-2 border-l-2 ${border}">${safe}</div>`
      : `<pre class="${textCls} text-xs mt-1 pl-2 border-l-2 ${border} whitespace-pre-wrap">${safe}</pre>`;
    return `<details class="${kind}-chip my-1"><summary class="${sum} inline-flex items-center gap-1 px-2 py-1 rounded-lg text-xs font-medium cursor-pointer select-none"><span>${photo ? '📷' : '📄'}</span><span>${escapeHtml(label)}</span></summary>${inner}</details>`;
  };
  return String(text)
    .replace(/```photo\n([\s\S]*?)```/g, (m, inner) => {
      // A bare "[name]" marker of a natively seen image: the thumbnail below
      // shows it, a chip with just the name would only duplicate it.
      const bare = inner.trim().match(/^\[(.+)\]$/);
      if (bare && nativeImageNames.value.has(bare[1])) return '';
      return '\n\n' + slot(chip('photo', inner.trim())) + '\n\n';
    })
    .replace(/```file\n([\s\S]*?)```/g, (m, inner) => '\n\n' + slot(chip('file', inner.trim())) + '\n\n');
}

/** Per-source rendered HTML for pool messages. */
function poolSourceHtml(content) {
  if (!content) return '';
  const slots = [];
  const slot = (html) => { slots.push(html); return `%%DNSLOT${slots.length - 1}%%`; };
  return finalizeHtml(extractChips(content, slot), slots);
}

</script>

<style>
.message-content pre {
  background-color: #f3f4f6;
  border-radius: 0.5rem;
  padding: 1rem;
  overflow-x: auto;
  margin: 0.5rem 0;
}

.dark .message-content pre {
  background-color: #1f2937;
}

.message-content code {
  font-family: monospace;
  font-size: 0.875rem;
  background-color: rgba(0, 0, 0, 0.1);
  padding: 0.25rem 0.5rem;
  border-radius: 0.25rem;
}

.dark .message-content code {
  background-color: rgba(255, 255, 255, 0.1);
}

.message-content pre code {
  background-color: transparent;
  padding: 0;
}

.message-content h1,
.message-content h2,
.message-content h3 {
  font-weight: bold;
  margin-top: 1rem;
  margin-bottom: 0.5rem;
}

.message-content h1 {
  font-size: 1.25rem;
}

.message-content h2 {
  font-size: 1.125rem;
}

.message-content h3 {
  font-size: 1rem;
}

.message-content ul,
.message-content ol {
  margin-left: 1rem;
  margin-bottom: 0.5rem;
}

.message-content li {
  margin-bottom: 0.25rem;
}

.message-content blockquote {
  border-left: 4px solid #d1d5db;
  padding-left: 1rem;
  font-style: italic;
  margin: 0.5rem 0;
}

.dark .message-content blockquote {
  border-left-color: #4b5563;
}

/* Code blocks (rendered by Utils/markdown.js) */
.message-content .md-code {
  margin: 0.5rem 0;
  border-radius: 0.5rem;
  overflow: hidden;
  border: 1px solid rgba(0, 0, 0, 0.08);
  background-color: #f3f4f6;
  max-width: 100%;
}

.dark .message-content .md-code {
  border-color: rgba(255, 255, 255, 0.08);
  background-color: #111827;
}

.message-content .md-code-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 0.25rem 0.5rem 0.25rem 0.75rem;
  font-size: 0.7rem;
  font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
  opacity: 0.75;
  border-bottom: 1px solid rgba(0, 0, 0, 0.06);
}

.dark .message-content .md-code-head {
  border-bottom-color: rgba(255, 255, 255, 0.06);
}

.message-content .md-code-copy {
  padding: 0.1rem 0.5rem;
  border-radius: 0.25rem;
  cursor: pointer;
}

.message-content .md-code-copy:hover {
  background-color: rgba(127, 127, 127, 0.2);
}

.message-content .md-code pre {
  margin: 0;
  border-radius: 0;
  background: transparent;
  padding: 0.75rem;
  overflow-x: auto;
  white-space: pre;
  overflow-wrap: normal;
  word-break: normal;
  -webkit-overflow-scrolling: touch;
}

.message-content .md-code pre code {
  font-size: 0.8125rem;
  line-height: 1.5;
}

.message-content table {
  display: block;
  max-width: 100%;
  overflow-x: auto;
  border-collapse: collapse;
  margin: 0.5rem 0;
  font-size: 0.875rem;
}

.message-content th,
.message-content td {
  border: 1px solid rgba(127, 127, 127, 0.3);
  padding: 0.25rem 0.5rem;
}

.message-content a {
  text-decoration: underline;
  text-underline-offset: 2px;
}

.message-content p {
  margin: 0.25rem 0;
}

.message-content ul {
  list-style: disc;
}

.message-content ol {
  list-style: decimal;
}

.message-content hr {
  margin: 0.75rem 0;
  opacity: 0.3;
}

@media (hover: none) {
  .touch-visible {
    opacity: 1 !important;
  }
}
</style>