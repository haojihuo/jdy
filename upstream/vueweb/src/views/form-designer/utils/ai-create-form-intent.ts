/** 子表追加意图：仅 append_field，不会 create_form，不应触发覆盖确认。 */
const SUBFORM_INTENT_KEYWORDS = ['子表控件', '明细子表', '子表单', '明细表', '子表'] as const;

export const SUBFORM_MAIN_FORM_REPLACE_BLOCKED_HINT = '检测到当前指令是子表操作，已阻止主表覆盖。';

/** 创建整张表单的动作词（较长者优先匹配无影响，contains 判断） */
const CREATE_FORM_VERBS = ['制作一个', '做一个', '创建', '新建', '生成'] as const;

/** 业务表单后缀：动词 + 此后缀 => LLM / 模板整表创建意图 */
const CREATE_FORM_SUFFIXES = [
  '申请表',
  '申请单',
  '登记表',
  '上报表',
  '记录表',
  '申请',
  '登记',
  '上报',
  '记录',
  '工单',
  '表单',
] as const;

function normalizeIntentMessage(message: string): string {
  return message.trim().replace(/\s+/g, '');
}

export function isSubformIntent(message: string): boolean {
  const normalized = normalizeIntentMessage(message);
  if (!normalized) return false;
  return SUBFORM_INTENT_KEYWORDS.some((keyword) => normalized.includes(keyword));
}

/** 命中后表示会创建整张表单（create_form），可能覆盖当前画布。仅用于前端确认，不影响后端 parser。 */
export const CREATE_FORM_PATTERNS = [
  /创建.*申请单/u,
  /创建.*申请表/u,
  /新建.*申请单/u,
  /新建.*申请表/u,
  /生成.*申请单/u,
  /生成.*申请表/u,
  /做一个.*申请单/u,
  /做一个.*申请表/u,
  // 覆盖「创建报销单 / 生成请假单」等省略「申请」的说法
  /创建.+单/u,
  /新建.+单/u,
  /生成.+单/u,
  /做一个.+单/u,
  /创建.+表/u,
  /新建.+表/u,
  /生成.+表/u,
  /做一个.+表/u,
];

function hasCreateFormVerb(normalized: string): boolean {
  return CREATE_FORM_VERBS.some((verb) => normalized.includes(verb));
}

function hasBusinessFormSuffix(normalized: string): boolean {
  return CREATE_FORM_SUFFIXES.some((suffix) => normalized.includes(suffix));
}

function matchesVerbAndBusinessSuffix(message: string): boolean {
  const normalized = normalizeIntentMessage(message);
  if (!normalized) return false;
  return hasCreateFormVerb(normalized) && hasBusinessFormSuffix(normalized);
}

export function isCreateFormIntent(message: string): boolean {
  const trimmed = message.trim();
  if (!trimmed) return false;
  const firstLine = trimmed.split(/\n/)[0].trim();
  if (matchesVerbAndBusinessSuffix(firstLine)) return true;
  if (isSubformIntent(firstLine)) return false;
  return CREATE_FORM_PATTERNS.some((pattern) => pattern.test(firstLine));
}

export function shouldConfirmCreateFormOverwrite(options: {
  message: string;
  canvasFieldCount: number;
  matchesTemplate?: boolean;
}): boolean {
  if (options.canvasFieldCount <= 0) return false;
  const firstLine = options.message.trim().split(/\n/)[0].trim();
  if (isSubformIntent(firstLine)) return false;
  if (options.matchesTemplate) return true;
  return isCreateFormIntent(options.message);
}
