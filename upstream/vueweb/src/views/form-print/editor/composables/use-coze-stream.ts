import { type Ref, ref } from 'vue';
import {
  dashscopeChat,
  extractJsonObject,
  isDashScopeConfigured,
} from '@/views/form-print/service/ai-dashscope';

export type CozeEventType =
  | 'workflow_start'
  | 'workflow_end'
  | 'node_start'
  | 'node_end'
  | 'error'
  | 'ping';

export interface CozeEvent {
  id: number;
  type: CozeEventType;
  timestamp?: number;
  run_id?: string;
  log_id?: string;
  node_name?: string;
  input?: Record<string, unknown>;
  output?: Record<string, unknown>;
  time_cost_ms?: number;
  code?: number;
  message?: string;
}

export type StreamStatus = 'idle' | 'running' | 'completed' | 'error';

export interface CozeStreamReturn {
  execute: (body: Record<string, unknown>) => void;
  abort: () => void;
  status: Ref<StreamStatus>;
  events: Ref<CozeEvent[]>;
  finalOutput: Ref<Record<string, unknown> | null>;
  errorMessage: Ref<string>;
}

function buildLayoutPrompt(body: Record<string, unknown>, mode: 'layout' | 'optimize'): string {
  const pretty = JSON.stringify(body, null, 2).slice(0, 12000);
  if (mode === 'optimize') {
    return [
      '你是打印模板样式优化助手。根据选区 region（二维 cells）返回 JSON：',
      '{ "styles": [[{bold?,fontSize?,align?,fill?,color?,border?}...], ...], "suggestedColWidths"?: number[], "suggestedRowHeights"?: number[] }',
      'styles 必须与 region 行数/列数一致（二维数组）。只输出 JSON。',
      '输入：',
      pretty,
    ].join('\n');
  }
  return [
    '你是打印模板自动排版助手。根据字段与配置生成一份可导入的模板 JSON。',
    '必须输出对象，优先包含 templateData（含 cells/rowHeights/colWidths/merges/printOptions/paper/subformRegions）。',
    '也可输出 ptcf（含 colWidths 等）结构。只输出 JSON。',
    'cells 为二维数组；主表字段用 binding:{type:"field",fieldCode,fieldLabel}；子表明细用 subformRegions。',
    '输入参数：',
    pretty,
  ].join('\n');
}

/**
 * AI 自动排版 / 选区优化：改走 DashScope。
 * 保留原事件流 UI 字段（假事件），最终写入 finalOutput 供导入。
 */
export function useCozeStream(_apiUrl?: string): CozeStreamReturn {
  const status = ref<StreamStatus>('idle');
  const events = ref<CozeEvent[]>([]);
  const finalOutput = ref<Record<string, unknown> | null>(null);
  const errorMessage = ref('');
  let abortController: AbortController | null = null;
  let eventSeq = 0;

  function pushEvent(partial: Omit<CozeEvent, 'id'>): void {
    events.value = [...events.value, { id: ++eventSeq, ...partial }];
  }

  function abort(): void {
    abortController?.abort();
    abortController = null;
    if (status.value === 'running') {
      status.value = 'error';
      errorMessage.value = '已取消';
    }
  }

  async function execute(body: Record<string, unknown>): Promise<void> {
    abort();
    status.value = 'running';
    events.value = [];
    finalOutput.value = null;
    errorMessage.value = '';
    eventSeq = 0;
    abortController = new AbortController();

    if (!isDashScopeConfigured()) {
      status.value = 'error';
      errorMessage.value = 'AI 服务未配置，请联系管理员';
      pushEvent({ type: 'error', message: errorMessage.value });
      return;
    }

    const mode: 'layout' | 'optimize' =
      body.__aiMode === 'optimize' || body.optimize === true || Boolean(body.selectionCells)
        ? 'optimize'
        : 'layout';

    pushEvent({ type: 'workflow_start', node_name: 'dashscope', timestamp: Date.now() });
    pushEvent({ type: 'node_start', node_name: mode === 'optimize' ? '优化选区' : '自动排版' });

    try {
      const text = await dashscopeChat(
        [
          { role: 'system', content: '你只返回合法 JSON，不要 Markdown 解释文字。' },
          { role: 'user', content: buildLayoutPrompt(body, mode) },
        ],
        { signal: abortController.signal, temperature: 0.2 },
      );
      const parsed = extractJsonObject(text);
      if (!parsed) {
        throw new Error('模型未返回可解析的 JSON 模板');
      }
      finalOutput.value = parsed;
      pushEvent({
        type: 'node_end',
        node_name: mode === 'optimize' ? '优化选区' : '自动排版',
        output: { ok: true },
      });
      pushEvent({ type: 'workflow_end', output: parsed });
      status.value = 'completed';
    } catch (err: unknown) {
      if ((err as Error).name === 'AbortError') {
        status.value = 'error';
        errorMessage.value = '已取消';
        return;
      }
      errorMessage.value = (err as Error).message || 'AI 排版失败';
      pushEvent({ type: 'error', message: errorMessage.value });
      status.value = 'error';
    } finally {
      abortController = null;
    }
  }

  return {
    execute: (body) => {
      void execute(body);
    },
    abort,
    status,
    events,
    finalOutput,
    errorMessage,
  };
}
