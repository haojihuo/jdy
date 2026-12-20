import axios from 'axios';

export type ScenarioFieldsErrorKind = 'form_not_saved' | 'service_unavailable' | 'unknown';

export interface ScenarioFieldsErrorInfo {
  kind: ScenarioFieldsErrorKind;
  message: string;
}

function extractStatusCode(error: unknown): number | null {
  if (axios.isAxiosError(error)) {
    return error.response?.status ?? null;
  }
  return null;
}

function extractErrorText(error: unknown): string {
  if (axios.isAxiosError(error)) {
    const data = error.response?.data as
      | { message?: string; detail?: string; error?: string }
      | undefined;
    const parts = [data?.message, data?.detail, data?.error]
      .map((item) => (typeof item === 'string' ? item.trim() : ''))
      .filter(Boolean);
    if (parts.length) return parts.join(' ');
    if (typeof error.message === 'string') return error.message;
    return '';
  }
  if (error instanceof Error) return error.message;
  return String(error ?? '');
}

function isFormNotSavedError(status: number | null, text: string): boolean {
  return (
    status === 404 ||
    /form.*definition.*not found/i.test(text) ||
    /definition.*not found/i.test(text) ||
    text.includes('表单定义不存在') ||
    text.includes('尚未保存表单') ||
    text.includes('尚未发布表单')
  );
}

function isGatewayUnavailable(status: number | null, text: string): boolean {
  return (
    status === 502 ||
    status === 503 ||
    status === 504 ||
    text.includes('network') ||
    text.includes('econnrefused') ||
    text.includes('timeout')
  );
}

function isMongoUnavailable(status: number | null, text: string): boolean {
  if (status !== 500) return false;
  return (
    text.includes('27017') ||
    text.includes('mongodb') ||
    text.includes('no suitable servers') ||
    text.includes('connection refused') ||
    text.includes('serverselection')
  );
}

/** 将 forms 字段接口错误转为产品可读文案 */
export function resolveScenarioFieldsError(error: unknown): ScenarioFieldsErrorInfo {
  const status = extractStatusCode(error);
  const text = extractErrorText(error).toLowerCase();

  if (isFormNotSavedError(status, text)) {
    return {
      kind: 'form_not_saved',
      message:
        '该栏目尚未保存表单设计，或表单定义不存在。请先在表单设计器中保存并发布，再选择业务场景。',
    };
  }

  if (isGatewayUnavailable(status, text)) {
    return {
      kind: 'service_unavailable',
      message: '表单服务暂时不可用，请稍后重试。',
    };
  }

  // forms-service 读 schema 依赖 MongoDB；未启动时常见 500 + connection refused
  if (isMongoUnavailable(status, text)) {
    return {
      kind: 'service_unavailable',
      message: '表单字段暂时无法加载，请稍后重试。若栏目尚未保存表单，请先到设计器保存。',
    };
  }

  if (status === 500) {
    return {
      kind: 'service_unavailable',
      message: '表单字段服务异常，请稍后重试。若栏目尚未保存表单，请先到设计器保存。',
    };
  }

  if (status === 401 || status === 403) {
    return {
      kind: 'unknown',
      message: '暂无权限读取该表单字段，请确认已登录并具有对应系统权限。',
    };
  }

  return {
    kind: 'unknown',
    message: '字段加载失败，请稍后重试或联系管理员。',
  };
}

export function resolveReuseScenarioErrorMessage(error: unknown): string {
  const info = resolveScenarioFieldsError(error);
  if (info.kind === 'form_not_saved') {
    return '原业务场景已不可用，请重新选择；筛选与动态接收人可能无法回显。';
  }
  return '业务场景字段加载失败，部分配置可能无法回显，请重新选择。';
}
