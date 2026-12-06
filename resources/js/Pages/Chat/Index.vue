<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { usePage } from '@inertiajs/vue3';
import { useToast } from 'vue-toastification';
import ChatLayout from '@/Layouts/ChatLayout.vue';
import ChatSidebar from '@/Components/Chat/ChatSidebar.vue';
import MessageThread from '@/Components/Chat/MessageThread.vue';
import ChatComposer from '@/Components/Chat/ChatComposer.vue';
import { useAccountChatStore } from '@/composables/useAccountChatStore';
import { useChatModels } from '@/composables/useChatModels';
import { useChatStream } from '@/composables/useChatStream';
import { GUEST_DRAFT_ID, useGuestChatStore } from '@/composables/useGuestChatStore';
import { splitThinkTaggedContent } from '@/utils/assistantOutput';
import { buildUpstreamRequest } from '@/utils/buildUpstreamRequest';
import { contentPlainText, isContentEmpty } from '@/utils/contentParts';
import { estimatePromptTokens, estimateTokenCount, estimateToolsTokens } from '@/utils/estimateTokens';
import { buildUserMessageContent } from '@/utils/imageAttach';
import { isToolChainMessage, mcpCallFromToolStatus } from '@/utils/streamEvents';

const props = defineProps({
    chatSettings: {
        type: Object,
        default: null,
    },
    conversations: {
        type: Array,
        default: null,
    },
    activeConversation: {
        type: Object,
        default: null,
    },
});

const chatLayout = ref(null);
const toast = useToast();
const page = usePage();
const isAuthenticated = computed(() => !! page.props.auth?.user);

// Auth sessions must not touch guest localStorage on first paint. After Inertia logout
// this same page instance is reused — lazily create the guest store then.
let guestStore = isAuthenticated.value ? null : useGuestChatStore();
const accountStore = isAuthenticated.value
    ? useAccountChatStore({
        chatSettings: props.chatSettings,
        conversations: props.conversations,
        activeConversation: props.activeConversation,
    })
    : null;

/** Guest (and account overwrite drafts): tokens never written to localStorage. */
const guestMcpTokensById = ref({});

const resolveStore = () => {
    if (isAuthenticated.value) {
        return accountStore;
    }

    if (! guestStore) {
        guestStore = useGuestChatStore();
    }

    return guestStore;
};

const store = computed(() => resolveStore());

const closeMobileSidebar = () => {
    chatLayout.value?.closeSidebar();
};

const selectConversation = (id) => {
    store.value.selectConversation(id);
    closeMobileSidebar();
};

const createConversation = () => {
    store.value.createConversation();
    closeMobileSidebar();
};

const { modelOptions, modelsLoading, modelsError, fetchModels } = useChatModels();
const { isStreaming, streamChat, cancel } = useChatStream();
const streamingMessageId = ref(null);
const thinkingMessageId = ref(null);

const API_KEY_STORAGE = 'llms.apiKey';
const readStoredApiKey = () => {
    try {
        return window.sessionStorage.getItem(API_KEY_STORAGE) ?? '';
    } catch {
        return '';
    }
};
// Draft only. Guests keep it in sessionStorage (cleared with the tab); accounts save it
// encrypted on the server, so the draft is dropped right after saving.
const apiKey = ref(page.props.auth?.user ? '' : readStoredApiKey());

const hasApiKey = computed(() => isAuthenticated.value && Boolean(store.value.state.settings.hasApiKey));

watch(apiKey, (value) => {
    try {
        if (value) {
            window.sessionStorage.setItem(API_KEY_STORAGE, value);
        } else {
            window.sessionStorage.removeItem(API_KEY_STORAGE);
        }
    } catch {
        // storage unavailable
    }
});

const refreshModels = async () => {
    const url = apiBaseUrl.value?.trim();

    if (url) {
        await fetchModels(url, apiKey.value);
    }
};

const commitApiKey = async (rawKey) => {
    const trimmed = String(rawKey ?? '').trim();

    if (isAuthenticated.value) {
        // Blank input keeps the saved key.
        if (trimmed === '') {
            return;
        }

        try {
            await store.value.persistApiKey(trimmed);
            apiKey.value = '';
            toast.success('API key saved.');
        } catch {
            return;
        }
    } else {
        apiKey.value = trimmed;
    }

    await refreshModels();
};

const clearApiKey = async () => {
    apiKey.value = '';

    if (isAuthenticated.value) {
        try {
            await store.value.clearApiKey();
        } catch {
            return;
        }
    }

    await refreshModels();
};

const apiBaseUrl = computed({
    get: () => store.value.state.settings.apiBaseUrl,
    set: (value) => store.value.setApiBaseUrl(value),
});

const model = computed({
    get: () => store.value.activeConversation.value?.model ?? '',
    set: (value) => store.value.setModel(value),
});

const temperature = computed({
    get: () => store.value.activeConversation.value?.params?.temperature
        ?? store.value.state.settings.defaultParams.temperature,
    set: (value) => store.value.setTemperature(value),
});

const maxTokens = computed({
    get: () => {
        const conversation = store.value.activeConversation.value;

        // null means Unlimited — do not fall back with ?? (null is intentional)
        if (conversation) {
            return conversation.params.max_tokens;
        }

        return store.value.state.settings.defaultParams.max_tokens;
    },
    set: (value) => store.value.setMaxTokens(value),
});

const topP = computed({
    get: () => store.value.activeConversation.value?.params?.top_p
        ?? store.value.state.settings.defaultParams.top_p,
    set: (value) => store.value.setTopP(value),
});

const systemPrompt = computed({
    get: () => store.value.activeConversation.value?.systemPrompt ?? '',
    set: (value) => store.value.setSystemPrompt(value),
});

const commitSystemPrompt = () => {
    store.value.persistSystemPrompt?.();
};

const mcpServers = computed({
    get: () => store.value.state.settings.mcpServers ?? [],
    set: (value) => store.value.setMcpServers(value),
});

const enabledMcpServerIds = computed({
    get: () => store.value.activeConversation.value?.enabledMcpServerIds ?? [],
    set: (value) => store.value.setEnabledMcpServerIds(value),
});

const mcpTokens = computed(() => {
    if (isAuthenticated.value) {
        return accountStore?.pendingMcpTokens ?? {};
    }

    return guestMcpTokensById.value;
});

const onMcpTokenUpdate = ({ id, token }) => {
    if (isAuthenticated.value) {
        accountStore?.setMcpToken(id, token);

        return;
    }

    const next = { ...guestMcpTokensById.value };

    if (! token) {
        delete next[id];
    } else {
        next[id] = token;
    }

    guestMcpTokensById.value = next;
};

const conversations = computed(() => store.value.state.conversations);
const activeConversationId = computed(() => {
    if (isAuthenticated.value) {
        return store.value.activeConversation.value?.id
            ?? store.value.state.settings.activeConversationId;
    }

    const id = store.value.state.activeConversationId;

    return id === GUEST_DRAFT_ID ? null : id;
});
const messages = computed(() => store.value.messages.value);
const canCreateConversation = computed(() => (
    ! store.value.isEmptyConversation(store.value.activeConversation.value)
));

const historyForModel = () => (
    (store.value.activeConversation.value?.messages ?? [])
        .filter((message) => (
            message.role === 'user'
            || message.role === 'assistant'
        ))
        // Prior MCP/tool rounds stay visible in the transcript but are not resent
        // to the model — only user turns and final assistant answers.
        .filter((message) => ! isToolChainMessage(message))
        .map((message) => {
            let content = message.content;

            if (message.role === 'assistant' && typeof content === 'string') {
                content = splitThinkTaggedContent(content).content;
            }

            return {
                role: message.role,
                content,
            };
        })
        .filter((message) => ! isContentEmpty(message.content))
);

const commitApiBaseUrl = async (rawUrl, { persist = true } = {}) => {
    const trimmed = String(rawUrl ?? '').trim();

    store.value.setApiBaseUrl(trimmed);

    if (persist && typeof store.value.persistApiBaseUrl === 'function') {
        await store.value.persistApiBaseUrl();
    }

    const ids = await fetchModels(trimmed, apiKey.value);

    if (ids.length > 0 && ! model.value) {
        await store.value.setModel(ids[0]);
    }
};

onMounted(() => {
    const url = store.value.state.settings.apiBaseUrl?.trim();

    // Fetch models only — never persist here (persist + redirect remounts Index → infinite loop).
    if (url) {
        commitApiBaseUrl(url, { persist: false });
    }
});

const INTERRUPTED_MESSAGE = 'Response interrupted — stopped before it finished.';

const sendMessage = async (payload) => {
    const text = typeof payload === 'string' ? payload : (payload?.text ?? '');
    const imageDataUrl = typeof payload === 'string' ? null : (payload?.imageDataUrl ?? null);
    const onAccepted = typeof payload === 'object' ? payload?.onAccepted : null;

    if (! isAuthenticated.value && imageDataUrl) {
        toast.info('Sign in to send images.');

        return;
    }

    const content = buildUserMessageContent({ text, imageDataUrl });

    if (content == null) {
        return;
    }

    if (! apiBaseUrl.value?.trim()) {
        toast.error('Set an API URL first.');

        return;
    }

    if (! model.value?.trim()) {
        toast.error('Select or type a model id first.');

        return;
    }

    if (isStreaming.value) {
        return;
    }

    onAccepted?.();

    if (isAuthenticated.value && typeof store.value.flushPendingPersists === 'function') {
        await store.value.flushPendingPersists();
    }

    await store.value.appendMessage({
        role: 'user',
        content,
    });

    const outboundMessages = historyForModel();
    const requestModel = model.value.trim();
    const requestParams = {
        temperature: Number(temperature.value),
        top_p: Number(topP.value),
        max_tokens: maxTokens.value,
    };
    const requestPayload = buildUpstreamRequest({
        model: requestModel,
        systemPrompt: systemPrompt.value,
        messages: outboundMessages,
        temperature: requestParams.temperature,
        topP: requestParams.top_p,
        maxTokens: requestParams.max_tokens,
    });
    const sentAt = Date.now();

    const assistant = await store.value.appendMessage({
        role: 'assistant',
        content: '',
        model: requestModel,
        sentAt,
        requestPayload,
        params: requestParams,
    });

    const enrichStats = (stats) => {
        const current = (store.value.messages.value ?? []).find((m) => m.id === assistant.id);
        const tools = current?.requestPayload?.tools ?? requestPayload?.tools ?? [];
        const questionTokens = estimateTokenCount(contentPlainText(content));
        const toolsTokensEstimated = estimateToolsTokens(tools);
        const promptTokensEstimated = estimatePromptTokens({
            systemPrompt: systemPrompt.value,
            messages: outboundMessages,
            tools,
        });
        const promptTokens = stats?.inputTokens ?? null;
        const historyTokens = promptTokens != null
            ? Math.max(0, promptTokens - questionTokens - toolsTokensEstimated)
            : Math.max(0, promptTokensEstimated - questionTokens - toolsTokensEstimated);

        return {
            ...(stats ?? {}),
            questionTokens,
            toolsTokensEstimated: toolsTokensEstimated > 0 ? toolsTokensEstimated : null,
            promptTokensEstimated,
            historyTokens,
            usageSource: stats?.usageSource ?? (stats?.inputTokens != null ? 'upstream' : 'client'),
        };
    };

    streamingMessageId.value = assistant.id;
    thinkingMessageId.value = null;

    let reasoningOffset = 0;

    const appendThinkingText = (chunk) => {
        if (! chunk) {
            return;
        }

        const current = (store.value.messages.value ?? []).find((m) => m.id === assistant.id);
        const trace = [...(current?.thinkingTrace ?? [])];
        const last = trace.at(-1);

        if (last?.type === 'text') {
            trace[trace.length - 1] = { type: 'text', text: `${last.text}${chunk}` };
        } else {
            trace.push({ type: 'text', text: chunk });
        }

        store.value.updateMessage(assistant.id, { thinkingTrace: trace }, { persist: false });
    };

    const hasActiveCallingTools = () => {
        const current = (store.value.messages.value ?? []).find((m) => m.id === assistant.id);

        return (current?.thinkingTrace ?? []).some((part) => (
            part.type === 'mcp' && part.status === 'calling'
        ));
    };

    const appendThinkingMcp = (frame) => {
        const current = (store.value.messages.value ?? []).find((m) => m.id === assistant.id);
        const trace = [...(current?.thinkingTrace ?? [])];
        const existingIdx = trace.findIndex((part) => part.type === 'mcp' && part.id === frame.id);

        let nextFrame;

        if (existingIdx >= 0) {
            const previous = trace[existingIdx];
            nextFrame = {
                type: 'mcp',
                ...previous,
                ...frame,
                arguments: Object.keys(frame.arguments ?? {}).length > 0
                    ? frame.arguments
                    : (previous.arguments ?? {}),
                result: frame.result != null ? frame.result : (previous.result ?? null),
            };
            trace[existingIdx] = nextFrame;
        } else {
            nextFrame = { type: 'mcp', ...frame };
            trace.push(nextFrame);
        }

        const mcpCalls = [
            ...(current?.mcpCalls ?? []).filter((call) => call.id !== frame.id),
            {
                id: nextFrame.id,
                serverId: nextFrame.serverId,
                serverName: nextFrame.serverName,
                tool: nextFrame.tool,
                arguments: nextFrame.arguments ?? {},
                result: nextFrame.result ?? null,
                detail: nextFrame.detail ?? '',
                status: nextFrame.status ?? 'calling',
            },
        ];

        store.value.updateMessage(assistant.id, { thinkingTrace: trace, mcpCalls }, { persist: false });
    };

    const enabledIds = [...(enabledMcpServerIds.value ?? [])];
    const streamMcp = {
        enabledMcpServerIds: enabledIds,
    };

    if (! isAuthenticated.value && enabledIds.length > 0) {
        const servers = (mcpServers.value ?? [])
            .filter((server) => enabledIds.includes(server.id) && server.url?.trim())
            .map((server) => ({
                id: server.id,
                name: server.name,
                url: server.url.trim(),
            }));

        streamMcp.mcpServers = servers;
        streamMcp.mcpCredentials = servers
            .map((server) => {
                const token = guestMcpTokensById.value[server.id];

                if (typeof token !== 'string' || token.trim() === '') {
                    return null;
                }

                return { id: server.id, token: token.trim() };
            })
            .filter(Boolean);
    }

    try {
        await streamChat({
            apiBaseUrl: apiBaseUrl.value.trim(),
            apiKey: apiKey.value,
            model: requestModel,
            systemPrompt: systemPrompt.value,
            messages: outboundMessages,
            temperature: requestParams.temperature,
            maxTokens: requestParams.max_tokens,
            topP: requestParams.top_p,
            ...streamMcp,
            onToken: (_delta, full) => {
                store.value.updateMessage(assistant.id, { content: full }, { persist: false });
            },
            onReasoning: (_delta, full) => {
                const chunk = typeof full === 'string' ? full.slice(reasoningOffset) : '';
                reasoningOffset = typeof full === 'string' ? full.length : reasoningOffset;
                appendThinkingText(chunk);
                store.value.updateMessage(assistant.id, { reasoning: full }, { persist: false });
            },
            onThinking: (active) => {
                if (active) {
                    thinkingMessageId.value = assistant.id;
                } else if (! hasActiveCallingTools()) {
                    thinkingMessageId.value = null;
                }
            },
            onToolStatus: (event) => {
                if (! event || typeof event !== 'object') {
                    return;
                }

                appendThinkingMcp(mcpCallFromToolStatus(event));

                if (hasActiveCallingTools()) {
                    thinkingMessageId.value = assistant.id;
                } else if (event.status === 'done' || event.status === 'error') {
                    // Keep panel content; stop header dots once tools finish (reasoning may restart).
                    thinkingMessageId.value = null;
                }
            },
            onMcpTools: (tools) => {
                if (! Array.isArray(tools) || tools.length === 0) {
                    return;
                }

                const current = (store.value.messages.value ?? []).find((m) => m.id === assistant.id);
                const basePayload = current?.requestPayload ?? requestPayload;
                store.value.updateMessage(assistant.id, {
                    requestPayload: {
                        ...basePayload,
                        tools,
                    },
                }, { persist: false });
            },
            onHistoryMessage: async (message) => {
                if (! message || typeof message !== 'object') {
                    return;
                }

                if (message.role === 'assistant' && Array.isArray(message.tool_calls)) {
                    await store.value.appendMessage({
                        role: 'assistant',
                        content: typeof message.content === 'string' ? message.content : '',
                        toolCalls: message.tool_calls,
                        model: requestModel,
                    });

                    return;
                }

                if (message.role === 'tool') {
                    await store.value.appendMessage({
                        role: 'tool',
                        content: typeof message.content === 'string' ? message.content : '',
                        toolCallId: message.tool_call_id,
                    });
                }
            },
            onMcpWarning: (event) => {
                const message = typeof event?.message === 'string' && event.message !== ''
                    ? event.message
                    : 'MCP tools unavailable — continuing without tools.';
                toast.warning(message);
            },
            onFinish: async ({ content: finalContent, reasoning, stats, aborted = false }) => {
                thinkingMessageId.value = null;
                const current = (store.value.messages.value ?? []).find((m) => m.id === assistant.id);

                try {
                    await store.value.updateMessage(assistant.id, {
                        content: finalContent,
                        reasoning: reasoning || null,
                        mcpCalls: current?.mcpCalls ?? [],
                        thinkingTrace: current?.thinkingTrace ?? [],
                        requestPayload: current?.requestPayload ?? requestPayload,
                        stats: enrichStats({
                            ...(stats ?? {}),
                            ...(current?.mcpCalls?.length ? { mcpCalls: current.mcpCalls } : {}),
                            ...(current?.thinkingTrace?.length ? { thinkingTrace: current.thinkingTrace } : {}),
                        }),
                        receivedAt: Date.now(),
                        error: aborted ? INTERRUPTED_MESSAGE : null,
                    });
                } catch (error) {
                    toast.error(error?.message || 'Failed to save the reply.');
                }
            },
            onError: async ({ message, content: partialContent, reasoning }) => {
                thinkingMessageId.value = null;

                try {
                    await store.value.updateMessage(assistant.id, {
                        content: partialContent,
                        reasoning: reasoning || null,
                        stats: enrichStats(null),
                        receivedAt: Date.now(),
                        error: message,
                    });
                } catch {
                    // persist failure already reported by the store
                }

                toast.error(message);
            },
        });
    } finally {
        streamingMessageId.value = null;
        thinkingMessageId.value = null;
    }
};
</script>

<template>
    <ChatLayout
        ref="chatLayout"
        title="Chat"
    >
        <template #sidebar>
            <ChatSidebar
                v-model:api-base-url="apiBaseUrl"
                v-model:api-key="apiKey"
                :has-api-key="hasApiKey"
                v-model:model="model"
                v-model:temperature="temperature"
                v-model:max-tokens="maxTokens"
                v-model:top-p="topP"
                v-model:system-prompt="systemPrompt"
                v-model:mcp-servers="mcpServers"
                v-model:enabled-mcp-server-ids="enabledMcpServerIds"
                :mcp-tokens="mcpTokens"
                :model-options="modelOptions"
                :models-loading="modelsLoading"
                :models-error="modelsError"
                :conversations="conversations"
                @commit-system-prompt="commitSystemPrompt"
                :active-conversation-id="activeConversationId"
                :can-create-conversation="canCreateConversation"
                :is-guest="! isAuthenticated"
                @commit-api-base-url="commitApiBaseUrl"
                @commit-api-key="commitApiKey"
                @clear-api-key="clearApiKey"
                @update:mcp-token="onMcpTokenUpdate"
                @select-conversation="selectConversation"
                @create-conversation="createConversation"
                @rename-conversation="store.renameConversation"
                @delete-conversation="store.deleteConversation"
            />
        </template>

        <MessageThread
            :messages="messages"
            :thinking-message-id="thinkingMessageId"
            :conversation-id="activeConversationId"
        />
        <ChatComposer
            :disabled="isStreaming"
            :streaming="isStreaming"
            :allow-attachments="isAuthenticated"
            @send="sendMessage"
            @stop="cancel"
        />
    </ChatLayout>
</template>
