/**
 * 打印入口用户可见文案：预期空状态用引导，不用原始接口报错吓用户。
 *
 * 已覆盖场景（再遇到类似请往这里加，不要直接甩 apiErrorMessage）：
 * - 缺 system / column
 * - 有栏目但从未保存表单定义
 * - 有定义但 0 字段
 * - 定义拉取网络/鉴权失败
 * - 近期单据拉取失败（预览降级）
 * - 补字段时无定义可写
 */

import { apiErrorMessage } from './http';

export type FormPrintLoadKind =
  | 'missing_scope'
  | 'no_definition'
  | 'empty_fields'
  | 'auth'
  | 'network'
  | 'unknown';

export type FormPrintNoticeLevel = 'info' | 'warning' | 'error';

export interface FormPrintNotice {
  kind: FormPrintLoadKind;
  level: FormPrintNoticeLevel;
  /** 短标题 */
  title: string;
  /** 可操作说明 */
  description: string;
  /** 是否视为「尚无可用表单定义」（禁补字段等） */
  hasDefinition: boolean;
}

function responseStatus(e: unknown): number | undefined {
  if (!e || typeof e !== 'object') return undefined;
  const status = (e as { response?: { status?: number } }).response?.status;
  return typeof status === 'number' ? status : undefined;
}

function rawMessage(e: unknown): string {
  return apiErrorMessage(e) || '';
}

/** 后端「没有这栏目的表单定义」类错误（含 404 / 业务文案） */
export function isNoFormDefinitionError(e: unknown): boolean {
  const status = responseStatus(e);
  if (status === 404) return true;
  const msg = rawMessage(e);
  if (!msg) return false;
  const m = msg.toLowerCase();
  return (
    /未找到.*表单定义|表单定义.*不存在|不存在.*表单定义|no\s*definition|definition\s*not\s*found|找不到.*定义/.test(
      msg,
    ) ||
    (/未找到|不存在|not found/.test(m) && /definition|定义|表单/.test(m))
  );
}

export function isAuthError(e: unknown): boolean {
  const status = responseStatus(e);
  if (status === 401 || status === 403) return true;
  const msg = rawMessage(e);
  return /登录|未授权|token|鉴权|unauthorized|forbidden/i.test(msg);
}

export function noticeMissingScope(): FormPrintNotice {
  return {
    kind: 'missing_scope',
    level: 'warning',
    title: '无法确定当前栏目',
    description: '请从 Cube 栏目预览进入「打印模板」，不要直接打开空地址。',
    hasDefinition: false,
  };
}

export function noticeNoDefinition(): FormPrintNotice {
  return {
    kind: 'no_definition',
    level: 'warning',
    title: '当前栏目还没有表单',
    description:
      '请先在表单设计器添加字段并保存；保存成功后再回来配置打印。版式仍可先编辑，左侧暂无字段可绑定。',
    hasDefinition: false,
  };
}

export function noticeEmptyFields(): FormPrintNotice {
  return {
    kind: 'empty_fields',
    level: 'info',
    title: '表单里还没有字段',
    description: '可先排版打印模板；绑定数据前请到设计器添加字段并保存。',
    hasDefinition: true,
  };
}

export function noticeFromDefinitionLoadError(e: unknown): FormPrintNotice {
  if (isNoFormDefinitionError(e)) return noticeNoDefinition();
  if (isAuthError(e)) {
    return {
      kind: 'auth',
      level: 'warning',
      title: '登录已失效',
      description: '请重新登录后再打开打印模板。',
      hasDefinition: false,
    };
  }
  const status = responseStatus(e);
  if (!status || status >= 500 || status === 0) {
    return {
      kind: 'network',
      level: 'warning',
      title: '暂时连不上表单服务',
      description: '请检查网络或稍后重试。仍可编辑打印版式，字段侧栏可能为空。',
      // 500 不等于「没有表单」；有缓存时调用方应保留字段，此处不锁死补字段等能力
      hasDefinition: true,
    };
  }
  return {
    kind: 'unknown',
    level: 'warning',
    title: '未能加载表单字段',
    description: '请稍后重试，或先确认该栏目已在设计器保存过表单。',
    hasDefinition: true,
  };
}

/** 用本地缓存顶住时的提示（服务 500/超时） */
export function noticeStaleFormFields(): FormPrintNotice {
  return {
    kind: 'network',
    level: 'warning',
    title: '表单服务异常，已用本地缓存字段',
    description: '侧栏可能不是最新。请稍后点「重试」刷新；版式仍可编辑保存。',
    hasDefinition: true,
  };
}

export function noticePreviewInstanceFailed(): string {
  return '近期单据接口异常，预览将使用简短演示数据。可先在数据管理确认单据后点「重试」。';
}

export function messageCannotAppendFields(hasDefinition: boolean): string {
  if (!hasDefinition) {
    return '当前栏目还没有表单定义，请先在设计器保存表单后再补字段';
  }
  return '暂时无法写入表单字段，请稍后重试';
}

/** 子表明细占位：真实单据强调「本单无行」，演示数据用中性说法 */
export function emptySubformPlaceholder(usingBuiltInDemo: boolean): string {
  return usingBuiltInDemo ? '暂无明细' : '本单据无明细行';
}

/** 打印模板走 Mock/localStorage 时的常驻提示 */
export function messageLocalTemplateStorage(
  kind: 'forced' | 'noauth' | 'explicit' = 'forced',
  length: 'short' | 'full' = 'full',
): string {
  if (kind === 'explicit') {
    return length === 'short'
      ? '仅存本机（演示模式）'
      : '当前为演示模式，模板仅存本机，不会写入打印服务。';
  }
  if (kind === 'noauth') {
    return length === 'short'
      ? '仅存本机（未登录）'
      : '未登录，无法连接打印模板服务，模板仅存本机。登录后将自动走网关。';
  }
  return length === 'short'
    ? '仅存本机（打印服务未通）'
    : '打印模板服务暂不可用，模板暂存本机。修复后请点「重试连接远端」。预览里的「演示数据」仍可对版，与是否接通后端无关。';
}

/** 是否为请求超时（Axios ECONNABORTED / timeout 文案） */
export function isRequestTimeoutError(e: unknown): boolean {
  if (!e || typeof e !== 'object') return false;
  const err = e as { code?: string; message?: string };
  if (err.code === 'ECONNABORTED') return true;
  const msg = String(err.message || rawMessage(e) || '');
  return /timeout|超时|ECONNABORTED/i.test(msg);
}

/** 模板列表/打开页失败时的用户文案（超时不当成「模板坏了」） */
export function messagePrintTemplateListFailed(
  e: unknown,
  opts?: { productionNoLocal?: boolean },
): { level: 'warning' | 'error'; message: string } {
  if (isRequestTimeoutError(e)) {
    return {
      level: 'warning',
      message: opts?.productionNoLocal
        ? '打印模板列表加载超时，请稍后点「重试连接远端」。当前画布仍可继续编辑。'
        : '打印模板列表加载超时，已尽量保留本机内容。可稍后「重试连接远端」。',
    };
  }
  const status = responseStatus(e);
  if (status === 503 || status === 502) {
    return {
      level: 'warning',
      message: opts?.productionNoLocal
        ? '打印服务暂时不可用，请稍后重试。'
        : '打印服务暂时不可用，已尽量用本机草稿。修复后请点「重试连接远端」。',
    };
  }
  const detail = apiErrorMessage(e);
  if (opts?.productionNoLocal) {
    return {
      level: 'warning',
      message: `打印模板列表暂时打不开（${detail}）。请稍后重试；当前画布仍可编辑。`,
    };
  }
  return {
    level: 'warning',
    message: `模板列表加载失败：${detail}`,
  };
}

/** 一键补字段成功后的说明（旧实例不会自动有值） */
export function messageAfterAppendFields(addedCount: number): string {
  if (addedCount <= 0) {
    return '没有新字段被写入（可能已存在）。请到表单设计器核对。';
  }
  return `已向表单添加 ${addedCount} 个字段。请新填一单或打开设计器核对；已有旧单据不会自动带上这些字段的值。`;
}

/**
 * 字段码无单据时：扫码打开的提示页文案（不写进编辑器格子）。
 * 不伪造 QRStudio `/q/` 短链；真数据仍须 Cube 选行后批量打印签发。
 */
export const FIELD_QR_NEED_CUBE_DATA_HINT = '请到 Cube 选择数据后再打印';

/** 编辑器/演示预览字段码编码的提示页路径（public 静态页） */
export const FIELD_QR_EDITOR_TIP_PATH = '/print-field-qr-tip.html';

/** 字段码占位码应编码的绝对地址（扫码进移动端提示页） */
export function fieldQrEditorTipPageUrl(origin?: string): string {
  const base =
    (origin && origin.trim()) || (typeof window !== 'undefined' ? window.location.origin : '');
  return `${base.replace(/\/$/, '')}${FIELD_QR_EDITOR_TIP_PATH}`;
}

/** 预览顶栏 / 工具提示 */
export function fieldQrNeedCubeDataBanner(): string {
  return '字段码需对应具体单据：请到 Cube 勾选数据后「批量打印」，扫码即可查看该条；当前预览仅作排版。';
}

/** 批量打印未勾选时 */
export function messageBatchPrintNeedSelection(): string {
  return '请先在 Cube 勾选要打印的数据；字段码二维码会绑定所选单据。';
}
