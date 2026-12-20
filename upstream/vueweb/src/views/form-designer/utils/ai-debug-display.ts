import type {
  AiChatDebugInfo,
  AiChatTokenUsage,
  LlmCustomerServiceChatResponse,
  LlmCustomerServiceRequestPayload,
} from '../services/llm-customer-service';

const PARSE_SOURCE_LABELS: Record<string, string> = {
  local_parser: '🟢 本地规则',
  llm_p4_completion: '🟣 AI补全',
  llm_p4_optimization: '🟣 AI优化',
  pending_suggestion_apply: '🟢 应用建议',
  pending_suggestion_cancel: '⚪ 已取消',
  llm: '🔵 LLM',
};

export interface AiDebugPanelLine {
  label: string;
  value: string;
}

export interface AiChatDebugUiMeta {
  debug?: AiChatDebugInfo;
  sourceLabel?: string;
  tokenHint?: string;
}

function normalizeTokenUsage(raw: unknown): AiChatTokenUsage | number | undefined {
  if (typeof raw === 'number') return raw;
  if (!raw || typeof raw !== 'object') return undefined;

  const record = raw as Record<string, unknown>;
  const usage: AiChatTokenUsage = {};
  if (typeof record.prompt_tokens === 'number') usage.prompt_tokens = record.prompt_tokens;
  if (typeof record.completion_tokens === 'number')
    usage.completion_tokens = record.completion_tokens;
  if (typeof record.total_tokens === 'number') usage.total_tokens = record.total_tokens;
  return Object.keys(usage).length ? usage : undefined;
}

export function normalizeAiChatDebugInfo(raw: unknown): AiChatDebugInfo | undefined {
  if (!raw || typeof raw !== 'object') return undefined;

  const record = raw as Record<string, unknown>;
  const debug: AiChatDebugInfo = {};

  if (typeof record.parse_source === 'string') debug.parse_source = record.parse_source;
  if (typeof record.llm_called === 'boolean') debug.llm_called = record.llm_called;
  if (typeof record.llm_model === 'string') debug.llm_model = record.llm_model;
  if (typeof record.optimization_type === 'string')
    debug.optimization_type = record.optimization_type;
  if (typeof record.dry_run === 'boolean') debug.dry_run = record.dry_run;

  const tokenUsage = normalizeTokenUsage(record.token_usage);
  if (tokenUsage !== undefined) debug.token_usage = tokenUsage;

  return Object.keys(debug).length ? debug : undefined;
}

export function resolveParseSourceLabel(parseSource: string | undefined): string | undefined {
  if (!parseSource) return undefined;
  return PARSE_SOURCE_LABELS[parseSource] ?? parseSource;
}

export function getTotalTokenCount(
  tokenUsage: AiChatTokenUsage | number | undefined,
): number | undefined {
  if (typeof tokenUsage === 'number') return tokenUsage;
  if (tokenUsage && typeof tokenUsage.total_tokens === 'number') return tokenUsage.total_tokens;
  return undefined;
}

export function buildDevTokenHint(debug: AiChatDebugInfo | undefined): string | undefined {
  if (!debug) return undefined;

  if (debug.parse_source === 'local_parser') {
    return 'local_parser';
  }
  if (debug.parse_source === 'pending_suggestion_apply') {
    return 'local_parser / pending_suggestion_apply';
  }
  if (debug.parse_source === 'pending_suggestion_cancel') {
    return 'pending_suggestion_cancel';
  }

  const model = debug.llm_model;
  const total = getTotalTokenCount(debug.token_usage);
  if (model && typeof total === 'number') return `${model} · ${total} tokens`;
  if (model) return model;
  if (typeof total === 'number') return `${total} tokens`;
  return undefined;
}

export function buildAiDebugPanelLines(debug: AiChatDebugInfo | undefined): AiDebugPanelLine[] {
  if (!debug) return [];

  const lines: AiDebugPanelLine[] = [];

  if (debug.parse_source !== undefined) {
    lines.push({ label: 'Parse Source', value: debug.parse_source });
  }
  if (typeof debug.llm_called === 'boolean') {
    lines.push({ label: 'LLM Called', value: String(debug.llm_called) });
  }
  if (debug.llm_called && debug.llm_model) {
    lines.push({ label: 'Model', value: debug.llm_model });
  }

  if (typeof debug.token_usage === 'number') {
    lines.push({ label: 'Total Tokens', value: String(debug.token_usage) });
  } else if (debug.token_usage) {
    if (typeof debug.token_usage.prompt_tokens === 'number') {
      lines.push({ label: 'Prompt Tokens', value: String(debug.token_usage.prompt_tokens) });
    }
    if (typeof debug.token_usage.completion_tokens === 'number') {
      lines.push({
        label: 'Completion Tokens',
        value: String(debug.token_usage.completion_tokens),
      });
    }
    if (typeof debug.token_usage.total_tokens === 'number') {
      lines.push({ label: 'Total Tokens', value: String(debug.token_usage.total_tokens) });
    }
  }

  if (debug.optimization_type) {
    lines.push({ label: 'Optimization Type', value: debug.optimization_type });
  }
  if (typeof debug.dry_run === 'boolean') {
    lines.push({ label: 'Dry Run', value: String(debug.dry_run) });
  }

  return lines;
}

export function buildAiChatDebugUiMeta(
  response: LlmCustomerServiceChatResponse,
): AiChatDebugUiMeta {
  if (!import.meta.env.DEV) return {};

  const debug = normalizeAiChatDebugInfo(response.debug);
  if (!debug) return {};

  return {
    debug,
    sourceLabel: resolveParseSourceLabel(debug.parse_source),
    tokenHint: buildDevTokenHint(debug),
  };
}

export function logAiDebugToConsole(
  payload: LlmCustomerServiceRequestPayload,
  response: LlmCustomerServiceChatResponse,
): void {
  if (!import.meta.env.DEV) return;

  /* eslint-disable no-console -- 开发态 AI 联调日志 */
  console.group('[AI Debug]');
  console.log('request payload', payload);
  console.log('response.debug', response.debug);
  console.log('response.actions', response.actions);
  console.log('response.updated_schema', response.updated_schema);
  console.log('response.pending_suggestion', response.pending_suggestion);
  console.groupEnd();
  /* eslint-enable no-console */
}
