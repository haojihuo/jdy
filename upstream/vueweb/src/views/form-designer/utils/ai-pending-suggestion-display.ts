import type {
  AiPendingSuggestion,
  AiPendingSuggestionChange,
  AiPendingSuggestionItem,
} from '../services/llm-customer-service';

const PROPERTY_LABELS: Record<string, string> = {
  type: '类型',
  placeholder: '占位符',
  label: '标签',
  required: '必填',
  span: '布局',
  default_value: '默认值',
  help_text: '提示文字',
};

function normalizeChange(raw: unknown): AiPendingSuggestionChange | null {
  if (!raw || typeof raw !== 'object') return null;
  const record = raw as Record<string, unknown>;
  const property = String(record.property || '').trim();
  if (!property) return null;
  return {
    property,
    from: record.from,
    to: record.to,
  };
}

function normalizeItem(raw: unknown): AiPendingSuggestionItem | null {
  if (!raw || typeof raw !== 'object') return null;
  const record = raw as Record<string, unknown>;
  const fieldLabel = String(record.field_label || record.label || '').trim();
  if (!fieldLabel) return null;

  const changes = Array.isArray(record.changes)
    ? record.changes
        .map(normalizeChange)
        .filter((item): item is AiPendingSuggestionChange => item !== null)
    : [];

  return { field_label: fieldLabel, changes };
}

export function normalizePendingSuggestion(raw: unknown): AiPendingSuggestion | undefined {
  if (!raw || typeof raw !== 'object') return undefined;

  const record = raw as Record<string, unknown>;
  const suggestionId = String(record.suggestion_id || '').trim();
  const type = String(record.type || '').trim();
  const summary = String(record.summary || '').trim();
  const items = Array.isArray(record.items)
    ? record.items
        .map(normalizeItem)
        .filter((item): item is AiPendingSuggestionItem => item !== null)
    : [];

  if (!suggestionId || !items.length) return undefined;

  const suggestion: AiPendingSuggestion = {
    suggestion_id: suggestionId,
    type,
    summary,
    items,
  };

  if (Array.isArray(record.actions)) {
    suggestion.actions = record.actions;
  }

  if (record.token_usage && typeof record.token_usage === 'object') {
    const usage = record.token_usage as Record<string, unknown>;
    suggestion.token_usage = {
      prompt_tokens: typeof usage.prompt_tokens === 'number' ? usage.prompt_tokens : null,
      completion_tokens:
        typeof usage.completion_tokens === 'number' ? usage.completion_tokens : null,
      total_tokens: typeof usage.total_tokens === 'number' ? usage.total_tokens : null,
    };
  }

  if (typeof record.llm_model === 'string') {
    suggestion.llm_model = record.llm_model;
  } else if (record.llm_model === null) {
    suggestion.llm_model = null;
  }

  return suggestion;
}

function formatChangeValue(value: unknown): string {
  if (value === null || value === undefined || value === '') return '—';
  if (typeof value === 'boolean') return value ? '是' : '否';
  return String(value);
}

export function formatSuggestionPropertyLabel(property: string): string {
  return PROPERTY_LABELS[property] || property;
}

export function formatSuggestionChangeLine(change: AiPendingSuggestionChange): string {
  const label = formatSuggestionPropertyLabel(change.property);
  const from = formatChangeValue(change.from);
  const to = formatChangeValue(change.to);
  return `- ${label}：${from} → ${to}`;
}

export function buildPendingSuggestionTokenHint(
  suggestion: AiPendingSuggestion | undefined,
): string | undefined {
  if (!suggestion) return undefined;

  const model = suggestion.llm_model;
  const total = suggestion.token_usage?.total_tokens;
  if (model && typeof total === 'number') return `${model} · ${total} tokens`;
  if (model) return model;
  if (typeof total === 'number') return `${total} tokens`;
  return undefined;
}

export function buildPendingSuggestionReplyText(
  suggestion: AiPendingSuggestion,
  fallbackReply?: string,
): string {
  if (fallbackReply?.trim()) return fallbackReply.trim();
  if (suggestion.summary.trim()) return suggestion.summary.trim();
  return '已生成优化建议，请确认后应用。';
}
