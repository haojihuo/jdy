import type { FormSchema } from '../types/schema';
import { getAiApiBaseURL } from './ai-api-base';

const CHAT_PATH = '/api/v1/agents/form_designer/chat';

export interface AiChatTokenUsage {
  prompt_tokens?: number;
  completion_tokens?: number;
  total_tokens?: number;
}

export interface AiChatDebugInfo {
  parse_source?: string;
  llm_called?: boolean;
  llm_model?: string;
  token_usage?: AiChatTokenUsage | number;
  optimization_type?: string;
  dry_run?: boolean;
}

export interface AiPendingSuggestionChange {
  property: string;
  from: unknown;
  to: unknown;
}

export interface AiPendingSuggestionItem {
  field_label: string;
  changes: AiPendingSuggestionChange[];
}

export interface AiPendingSuggestion {
  suggestion_id: string;
  type: string;
  summary: string;
  items: AiPendingSuggestionItem[];
  actions?: unknown[];
  token_usage?: {
    prompt_tokens?: number | null;
    completion_tokens?: number | null;
    total_tokens?: number | null;
  };
  llm_model?: string | null;
}

/** 开发环境自动开启 debug，生产环境保持关闭 */
export function getChatRequestOptions(): { dry_run: boolean; include_debug: boolean } {
  return {
    dry_run: false,
    include_debug: import.meta.env.DEV,
  };
}

/** V1 响应消费语义：immediate / suggest / dry_run / preview */
export type AiFormOutputApplyMode = 'immediate' | 'suggest' | 'dry_run' | 'preview';

export type AiResponseProtocol = 'legacy' | 'dual' | 'v1';

export interface AiFormFieldV1 {
  ref: string;
  label: string;
  type: string;
  required?: boolean;
  readonly?: boolean;
  visible?: boolean;
  description?: string;
  layoutSpan?: string | null;
  subformWidth?: string | null;
  tabRef?: string | null;
  specialSettings?: Record<string, unknown>;
  parentRef?: string | null;
  order?: number;
}

export interface AiFormOutputV1 {
  title?: string;
  description?: string;
  layoutMode?: string;
  form?: {
    title?: string;
    layoutMode?: string;
  };
  fields?: AiFormFieldV1[];
}

export interface LlmCustomerServiceRequestPayload {
  agent_id: 'form_designer';
  session_id: string;
  message: string;
  form_schema: FormSchema | Record<string, unknown>;
  selected_field: { id: string; label: string; type: string } | null;
  history: {
    turns: Array<{ role: 'user' | 'assistant'; content: string }>;
  };
  options: {
    dry_run: boolean;
    include_debug: boolean;
  };
}

export interface LlmCustomerServiceChatResponse {
  code: number;
  reply: string;
  agent_id?: string;
  session_id?: string;
  /** AI Output Protocol V1 */
  protocol_version?: string;
  /** 响应协议：legacy | dual | v1；缺省时由 protocol_version 推断 */
  response_protocol?: AiResponseProtocol;
  apply_mode?: AiFormOutputApplyMode;
  form_output?: AiFormOutputV1;
  actions?: unknown[];
  updated_schema?: Record<string, unknown>;
  warnings?: string[];
  debug?: AiChatDebugInfo;
  pending_suggestion?: AiPendingSuggestion | null;
  message?: string;
}

function resolveBaseUrl(): string {
  return getAiApiBaseURL();
}

export async function chatWithLlmCustomerService(
  payload: LlmCustomerServiceRequestPayload,
): Promise<LlmCustomerServiceChatResponse> {
  const response = await fetch(`${resolveBaseUrl()}${CHAT_PATH}`, {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
    },
    body: JSON.stringify(payload),
  });

  if (!response.ok) {
    throw new Error(`请求失败: ${response.status}`);
  }

  const result = (await response.json()) as LlmCustomerServiceChatResponse;
  return result;
}
