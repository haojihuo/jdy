import { type Ref, ref } from 'vue';
import {
  type DashScopeChatMessage,
  dashscopeChatStream,
  isDashScopeConfigured,
} from '@/views/form-print/service/ai-dashscope';

export interface ChatMessage {
  role: 'user' | 'assistant';
  content: string;
  /** Extracted requirement JSON when AI outputs structured data */
  requirementJson?: Record<string, unknown> | null;
}

export type ChatStatus = 'idle' | 'sending' | 'streaming' | 'error';

export interface CozeChatReturn {
  messages: Ref<ChatMessage[]>;
  status: Ref<ChatStatus>;
  errorMessage: Ref<string>;
  conversationId: Ref<string>;
  send: (text: string) => void;
  abort: () => void;
  reset: () => void;
  initConversation: (customVars: Record<string, string>) => Promise<void>;
}

/**
 * Extract requirement JSON from AI response if present.
 * Looks for ```json blocks with __type === "print_template_requirement".
 */
function extractRequirementJson(text: string): Record<string, unknown> | null {
  const pattern = /```json\s*\n([\s\S]*?)\n\s*```/g;
  let match: RegExpExecArray | null;
  while ((match = pattern.exec(text)) !== null) {
    try {
      const obj = JSON.parse(match[1]);
      if (obj && obj.__type === 'print_template_requirement' && obj.__action === 'generate') {
        return obj;
      }
    } catch {
      // not valid JSON, skip
    }
  }
  return null;
}

function buildSystemPrompt(customVars: Record<string, string>): string {
  return [
    '你是打印模板排版助手。帮助用户用自然语言设计单据打印版面。',
    '当用户确认要生成模板时，在回复末尾输出一个 ```json 代码块，且 JSON 必须包含：',
    '"__type":"print_template_requirement","__action":"generate"，以及 sections 数组描述版面分区。',
    '可用表单上下文（只读）：',
    `form_title=${customVars.form_title || ''}`,
    `main_fields=${customVars.main_fields || '[]'}`,
    `subform_fields=${customVars.subform_fields || '[]'}`,
    '日常打印请用户保存模板后直接使用，不要暗示每次打印都要再问 AI。',
  ].join('\n');
}

/** 对话排版：走阿里云 DashScope（保留原 composable 名以减少调用方改动） */
export function useCozemChat(): CozeChatReturn {
  const messages = ref<ChatMessage[]>([]);
  const status = ref<ChatStatus>('idle');
  const errorMessage = ref('');
  const conversationId = ref('');
  let customVariables: Record<string, string> = {};
  let abortController: AbortController | null = null;
  const history: DashScopeChatMessage[] = [];

  async function initConversation(customVars: Record<string, string>): Promise<void> {
    customVariables = customVars;
    if (!isDashScopeConfigured()) {
      errorMessage.value = 'AI 服务未配置，请联系管理员';
      throw new Error(errorMessage.value);
    }
    conversationId.value = `local-${Date.now()}`;
    history.length = 0;
    history.push({ role: 'system', content: buildSystemPrompt(customVars) });
    errorMessage.value = '';
  }

  function abort(): void {
    abortController?.abort();
    abortController = null;
    if (status.value === 'sending' || status.value === 'streaming') {
      status.value = 'idle';
    }
  }

  function reset(): void {
    abort();
    messages.value = [];
    conversationId.value = '';
    status.value = 'idle';
    errorMessage.value = '';
    customVariables = {};
    history.length = 0;
  }

  async function send(text: string): Promise<void> {
    if (!text.trim()) return;
    if (!isDashScopeConfigured()) {
      errorMessage.value = 'AI 服务未配置，请联系管理员';
      status.value = 'error';
      return;
    }
    abort();

    if (!history.some((m) => m.role === 'system')) {
      history.push({ role: 'system', content: buildSystemPrompt(customVariables) });
    }

    messages.value = [...messages.value, { role: 'user', content: text.trim() }];
    history.push({ role: 'user', content: text.trim() });

    status.value = 'sending';
    errorMessage.value = '';
    abortController = new AbortController();

    const assistantMsg: ChatMessage = { role: 'assistant', content: '' };
    messages.value = [...messages.value, assistantMsg];
    const assistantIdx = messages.value.length - 1;

    try {
      status.value = 'streaming';
      const full = await dashscopeChatStream(
        history,
        (_delta, all) => {
          messages.value[assistantIdx] = { ...messages.value[assistantIdx]!, content: all };
        },
        { signal: abortController.signal },
      );
      const req = extractRequirementJson(full);
      messages.value[assistantIdx] = {
        role: 'assistant',
        content: full,
        requirementJson: req,
      };
      history.push({ role: 'assistant', content: full });
      status.value = 'idle';
    } catch (err: unknown) {
      if ((err as Error).name === 'AbortError') {
        status.value = 'idle';
        return;
      }
      errorMessage.value = (err as Error).message || '发送失败';
      status.value = 'error';
      messages.value = messages.value.slice(0, -1);
      history.pop();
    } finally {
      abortController = null;
    }
  }

  return {
    messages,
    status,
    errorMessage,
    conversationId,
    send,
    abort,
    reset,
    initConversation,
  };
}
