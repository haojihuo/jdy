import type {
  AddCompanyMessageRequest,
  CompanyTaskMessageDTO,
} from '../../api/company-message-task';
import type { TaskMessageDTO } from '../../api/message-task';
import { parseEnterpriseSendtype } from './company-message-meta';

/**
 * 任务配置指纹：用于「是否完全相同」软提示。
 * 正文、标题、接收范围、发送规则等任一不同即视为不同配置。
 * 不含 id / status / 已读已确认等运行态字段。
 */

function sortedCsv(raw: unknown): string {
  if (Array.isArray(raw)) {
    return raw
      .map((item) => String(item).trim())
      .filter(Boolean)
      .sort()
      .join(',');
  }
  return String(raw ?? '')
    .split(',')
    .map((item) => item.trim())
    .filter(Boolean)
    .sort()
    .join(',');
}

function sortedPipeKeys(raw: string): string {
  return raw
    .split('|')
    .map((item) => item.trim())
    .filter(Boolean)
    .sort()
    .join('|');
}

/** m:/d:/f: 结构化 id 排序，避免同集合不同书写顺序误判为不同 */
function normalizeSendmanids(raw: unknown): string {
  const text = String(raw ?? '').trim();
  if (!text) return '';
  if (!text.includes('m:') && !text.includes('d:') && !text.includes('f:')) {
    return sortedCsv(text);
  }
  const chunks = text
    .split(';')
    .map((part) => part.trim())
    .filter(Boolean)
    .map((chunk) => {
      if (chunk.startsWith('m:') || chunk.startsWith('d:') || chunk.startsWith('f:')) {
        const prefix = chunk.slice(0, 2);
        return `${prefix}${sortedCsv(chunk.slice(2))}`;
      }
      return chunk;
    });
  return chunks.sort().join(';');
}

/**
 * organization：列表里 sendmanids 常是执行展开的成员快照，创建请求则是 d:部门 或空。
 * 部门并入 sendmandeptid 后，此处固定为空，避免「d:5」与「裸成员 CSV」误判为不同配置。
 */
function normalizeSendmanidsForFingerprint(raw: unknown, sendmantype: string): string {
  const type = String(sendmantype ?? '')
    .trim()
    .toLowerCase();
  if (type === 'organization') return '';
  return normalizeSendmanids(raw);
}

function collectDeptIdsFromStructuredSendmanids(sendmanids: unknown, into: Set<string>) {
  const text = String(sendmanids ?? '').trim();
  if (!text.includes('d:')) return;
  for (const chunk of text.split(';')) {
    const part = chunk.trim();
    if (!part.startsWith('d:')) {
      // skip non-department chunk
    } else {
      for (const id of part.slice(2).split(',')) {
        const trimmed = id.trim();
        if (trimmed) into.add(trimmed);
      }
    }
  }
}

/** organization 时把 d: 里的部门并入 sendmandeptid，避免「仅 d:5」与「仅 sendmandeptid=5」判成不同 */
function normalizeSendmandeptidForFingerprint(
  sendmandeptid: unknown,
  sendmanids: unknown,
  sendmantype: string,
): string {
  const type = String(sendmantype ?? '')
    .trim()
    .toLowerCase();
  const fromField = sortedCsv(sendmandeptid);
  if (type !== 'organization') return fromField;

  const ids = new Set(
    fromField
      .split(',')
      .map((item) => item.trim())
      .filter(Boolean),
  );
  collectDeptIdsFromStructuredSendmanids(sendmanids, ids);
  return [...ids].sort().join(',');
}

/** sendman：form_designer:k1|k2 的 key 排序；其余 token 排序 */
function normalizeSendman(raw: unknown): string {
  const parts = String(raw ?? '')
    .split(',')
    .map((item) => item.trim())
    .filter(Boolean)
    .map((item) => {
      if (!item.startsWith('form_designer:')) return item;
      return `form_designer:${sortedPipeKeys(item.slice('form_designer:'.length))}`;
    });
  return parts.sort().join(',');
}

function stableStringify(value: unknown): string {
  if (value === null || value === undefined) return '';
  if (typeof value !== 'object') return String(value);
  if (Array.isArray(value)) {
    return `[${value.map((item) => stableStringify(item)).join(',')}]`;
  }
  const obj = value as Record<string, unknown>;
  const keys = Object.keys(obj).sort();
  return `{${keys.map((key) => `${JSON.stringify(key)}:${stableStringify(obj[key])}`).join(',')}}`;
}

function normalizeCondition(raw: unknown): string {
  if (raw === undefined || raw === null || raw === '') return '';
  if (typeof raw === 'string') {
    try {
      return stableStringify(JSON.parse(raw));
    } catch {
      return raw.trim();
    }
  }
  return stableStringify(raw);
}

function idOnlyRefs(
  items: Array<{ id?: string; name?: string }> | undefined,
): Array<{ id: string }> {
  return [...(items ?? [])]
    .map((item) => ({ id: String(item.id ?? '').trim() }))
    .filter((item) => item.id)
    .sort((a, b) => a.id.localeCompare(b.id));
}

function normalizeFormMemberFieldsForFingerprint(
  items: Array<{ fieldKey?: string; fieldType?: string }> | undefined,
): Array<{ fieldKey: string; fieldType: string }> {
  return [...(items ?? [])]
    .map((item) => ({
      fieldKey: String(item.fieldKey ?? '').trim(),
      fieldType: String(item.fieldType ?? '').trim(),
    }))
    .filter((item) => item.fieldKey)
    .sort((a, b) => a.fieldKey.localeCompare(b.fieldKey));
}

function normalizeFilterConditionsForFingerprint(
  items: NonNullable<ReturnType<typeof parseEnterpriseSendtype>['meta']>['filterConditions'],
) {
  return [...(items ?? [])]
    .map((item) => ({
      fieldKey: String(item.fieldKey ?? '').trim(),
      fieldType: String(item.fieldType ?? '').trim(),
      operator: String(item.operator ?? '').trim(),
      value: String(item.value ?? ''),
      valueEnd: item.valueEnd ?? '',
      memberRefs: [...(item.memberRefs ?? [])]
        .map((ref) => String(ref.id ?? '').trim())
        .filter(Boolean)
        .sort(),
      departmentRefs: [...(item.departmentRefs ?? [])]
        .map((ref) => String(ref.id ?? '').trim())
        .filter(Boolean)
        .sort(),
    }))
    .sort((a, b) =>
      `${a.fieldKey}|${a.operator}|${a.value}`.localeCompare(
        `${b.fieldKey}|${b.operator}|${b.value}`,
      ),
    );
}

function normalizeReceiveScopeForFingerprint(params: {
  scope: NonNullable<ReturnType<typeof parseEnterpriseSendtype>['meta']>['receiveScope'];
  sendmantype: string;
  sendmandeptid?: string;
  sendmanids?: string;
}) {
  const { scope, sendmantype } = params;
  if (!scope) return scope;

  let recipientMembers = idOnlyRefs(scope.recipientMembers);
  let recipientDepartments = idOnlyRefs(scope.recipientDepartments);
  const isOrg = sendmantype === 'organization';

  if (isOrg) {
    const deptCsv = normalizeSendmandeptidForFingerprint(
      params.sendmandeptid,
      params.sendmanids,
      sendmantype,
    );
    recipientMembers = [];
    recipientDepartments = deptCsv
      ? deptCsv.split(',').map((id) => ({ id }))
      : recipientDepartments;
  }

  return {
    ...scope,
    allStaff: isOrg ? false : Boolean(scope.allStaff),
    orgTree: isOrg ? recipientDepartments.length > 0 : Boolean(scope.orgTree),
    specifiedUsers: isOrg ? false : Boolean(scope.specifiedUsers),
    formDesigner: isOrg ? false : Boolean(scope.formDesigner),
    recipientMembers,
    recipientDepartments,
    formMemberFields: isOrg ? [] : normalizeFormMemberFieldsForFingerprint(scope.formMemberFields),
  };
}

/** sendtype meta 内数组按稳定键排序，降低同配置不同序列化误判 */
function normalizeSendtype(
  sendtype: unknown,
  options?: { sendmantype?: string; sendmandeptid?: string; sendmanids?: string },
): string {
  const raw = String(sendtype ?? '').trim();
  if (!raw) return '';
  const { businessScenarioLabel, meta } = parseEnterpriseSendtype(raw);
  if (!meta) return raw;

  const sendmantype = String(options?.sendmantype ?? '')
    .trim()
    .toLowerCase();
  const normalizedMeta = {
    ...meta,
    createdAt: undefined,
    operator: undefined,
    businessTimeFieldLabel: '',
    businessFieldKeys: [...(meta.businessFieldKeys ?? [])].map(String).sort(),
    receiveScope: normalizeReceiveScopeForFingerprint({
      scope: meta.receiveScope,
      sendmantype,
      sendmandeptid: options?.sendmandeptid,
      sendmanids: options?.sendmanids,
    }),
    filterConditions: normalizeFilterConditionsForFingerprint(meta.filterConditions),
  };
  return `${String(businessScenarioLabel || '').trim()}::${stableStringify(normalizedMeta)}`;
}

type FingerprintSource = {
  title?: string;
  content?: string;
  contentType?: string;
  types?: string;
  level?: string;
  sendtype?: string;
  receiveTargets?: string;
  sendmantype?: string;
  sendmandeptid?: string;
  sendmanids?: string;
  formMemberFieldKeys?: string;
  pushMethods?: string;
  confirmMechanism?: string;
  clickActionUrl?: string;
  imageUrl?: string;
  imagePosition?: string;
  repeatCycle?: string;
  repeatend?: string;
  sendtime?: string;
  sendmonth?: string;
  sendday?: string;
  sendhour?: string;
  sendminute?: string;
  sendweek?: string;
  systemid?: string;
  projectid?: string;
  datefield?: string;
  compare?: string;
  comparenum?: string;
  comparerate?: string;
  conditiontype?: string;
  condition?: unknown;
};

function trimText(value: unknown): string {
  return String(value ?? '').trim();
}

function isOneShotRepeatCycle(repeatCycle: string): boolean {
  const cycle = repeatCycle.trim();
  return !cycle || cycle === '不重复';
}

/** B/C：crontab 时间字段是占位，每次创建都会变，不能参与「配置相同」 */
function isPlaceholderScheduleTypes(types: string): boolean {
  const t = types.trim().toLowerCase();
  return t === 'form' || t === 'data';
}

/** 图片路径只比文件名，避免 ../upload 与绝对 URL 误判为不同配置 */
function normalizeImageUrlForFingerprint(raw: unknown): string {
  const text = trimText(raw).replace(/\\/g, '/');
  if (!text) return '';
  const noQuery = text.split('?')[0] || text;
  const parts = noQuery.split('/');
  return parts[parts.length - 1] || noQuery;
}

// 字段多、映射直白；复杂度规则不适用
// eslint-disable-next-line complexity -- 配置指纹需逐字段归一化
function buildFingerprint(source: FingerprintSource): string {
  const sendmantype = trimText(source.sendmantype).toLowerCase();
  const types = trimText(source.types).toLowerCase();
  const repeatCycle = trimText(source.repeatCycle);
  const placeholderSchedule = isPlaceholderScheduleTypes(types);
  // 重复 A / 占位 B·C：忽略易变的 crontab 时刻字段
  const ignoreClockFields = placeholderSchedule || !isOneShotRepeatCycle(repeatCycle);
  const payload = {
    title: trimText(source.title),
    content: trimText(source.content),
    contentType: trimText(source.contentType),
    types,
    level: trimText(source.level),
    sendtype: normalizeSendtype(source.sendtype, {
      sendmantype,
      sendmandeptid: String(source.sendmandeptid ?? ''),
      sendmanids: String(source.sendmanids ?? ''),
    }),
    receiveTargets: normalizeSendman(source.receiveTargets),
    sendmantype,
    sendmandeptid: normalizeSendmandeptidForFingerprint(
      source.sendmandeptid,
      source.sendmanids,
      sendmantype,
    ),
    sendmanids: normalizeSendmanidsForFingerprint(source.sendmanids, sendmantype),
    formMemberFieldKeys: sortedCsv(source.formMemberFieldKeys),
    pushMethods: sortedCsv(source.pushMethods),
    confirmMechanism: trimText(source.confirmMechanism),
    clickActionUrl: trimText(source.clickActionUrl),
    imageUrl: normalizeImageUrlForFingerprint(source.imageUrl),
    imagePosition: trimText(source.imagePosition),
    repeatCycle: placeholderSchedule ? '' : repeatCycle,
    repeatend: ignoreClockFields ? '' : trimText(source.repeatend),
    sendtime: ignoreClockFields ? '' : trimText(source.sendtime),
    sendmonth: ignoreClockFields ? '' : trimText(source.sendmonth),
    sendday: ignoreClockFields ? '' : trimText(source.sendday),
    sendhour: ignoreClockFields ? '' : trimText(source.sendhour),
    sendminute: ignoreClockFields ? '' : trimText(source.sendminute),
    sendweek: ignoreClockFields ? '' : trimText(source.sendweek),
    systemid: trimText(source.systemid),
    projectid: trimText(source.projectid),
    datefield: trimText(source.datefield),
    compare: trimText(source.compare).toLowerCase(),
    comparenum: trimText(source.comparenum),
    comparerate: trimText(source.comparerate),
    conditiontype: trimText(source.conditiontype),
    condition: normalizeCondition(source.condition),
  };
  return stableStringify(payload);
}

function readDtoExtra(dto: TaskMessageDTO) {
  const ext = dto as TaskMessageDTO & {
    types?: string;
    sendmantype?: string;
    sendmandeptid?: string;
    formMemberFieldKeys?: string;
    systemid?: string;
    projectid?: string;
    datefield?: string;
    compare?: string;
    comparenum?: string;
    comparerate?: string;
    conditiontype?: string;
    condition?: unknown;
  };
  return ext;
}

export function buildTaskConfigFingerprintFromDto(dto: TaskMessageDTO): string {
  const ext = readDtoExtra(dto);
  return buildFingerprint({
    title: dto.title,
    content: dto.content,
    contentType: dto.contenttype,
    types: ext.types,
    level: dto.sendgrade,
    sendtype: dto.sendtype,
    receiveTargets: dto.sendman,
    sendmantype: ext.sendmantype,
    sendmandeptid: ext.sendmandeptid,
    sendmanids: dto.sendmanids,
    formMemberFieldKeys: ext.formMemberFieldKeys,
    pushMethods: dto.sendstyle,
    confirmMechanism: dto.confirm,
    clickActionUrl: dto.sendurl,
    imageUrl: dto.image,
    imagePosition: dto.imageposition,
    repeatCycle: dto.repeat,
    repeatend: dto.repeatend,
    sendtime: dto.sendtime,
    sendmonth: dto.sendmonth,
    sendday: dto.sendday,
    sendhour: dto.sendhour,
    sendminute: dto.sendminute,
    sendweek: dto.sendweek,
    systemid: ext.systemid,
    projectid: ext.projectid,
    datefield: ext.datefield,
    compare: ext.compare,
    comparenum: ext.comparenum,
    comparerate: ext.comparerate,
    conditiontype: ext.conditiontype,
    condition: ext.condition,
  });
}

export function buildTaskConfigFingerprintFromAddRequest(body: AddCompanyMessageRequest): string {
  return buildFingerprint({
    title: body.title,
    content: body.content,
    contentType: body.contentType,
    types: body.types,
    level: body.level,
    sendtype: body.sendtype,
    receiveTargets: body.receiveTargets,
    sendmantype: body.sendmantype,
    sendmandeptid: body.sendmandeptid,
    sendmanids: body.sendmanids,
    formMemberFieldKeys: body.formMemberFieldKeys,
    pushMethods: body.pushMethods,
    confirmMechanism: body.confirmMechanism,
    clickActionUrl: body.clickAetionWrl,
    imageUrl: body.imageUr1,
    imagePosition: body.imagePosition,
    repeatCycle: body.repeatCycle,
    repeatend: body.repeatend,
    sendtime: body.sendtime,
    sendmonth: body.sendmonth,
    sendday: body.sendday,
    sendhour: body.sendhour,
    sendminute: body.sendminute,
    sendweek: body.sendweek,
    systemid: body.systemid,
    projectid: body.projectid,
    datefield: body.datefield,
    compare: body.compare,
    comparenum: body.comparenum,
    comparerate: body.comparerate,
    conditiontype: body.conditiontype,
    condition: body.condition,
  });
}

function isActiveForDuplicateCheck(dto: TaskMessageDTO): boolean {
  const status = String(dto.status || '').trim();
  // 仅排除已停用；启用中 / 已发送 / 发送中仍算「可能重复推送」
  return !(status === '停用' || status === '已停用' || status.includes('停用'));
}

export interface DuplicateConfigMatch {
  id: string;
  title: string;
}

/** 在未停用任务中查找与 fingerprint 完全相同的配置（可排除自身） */
export function findDuplicateActiveConfigs(
  dtos: Array<TaskMessageDTO | CompanyTaskMessageDTO>,
  fingerprint: string,
  options?: { excludeId?: string },
): DuplicateConfigMatch[] {
  if (!fingerprint) return [];
  const excludeId = String(options?.excludeId ?? '').trim();
  return dtos
    .filter((dto) => {
      const id = String(dto.id ?? '').trim();
      if (!id || (excludeId && id === excludeId)) return false;
      if (!isActiveForDuplicateCheck(dto)) return false;
      return buildTaskConfigFingerprintFromDto(dto) === fingerprint;
    })
    .map((dto) => ({
      id: String(dto.id ?? '').trim(),
      title: String(dto.title || '').trim() || `任务#${dto.id}`,
    }));
}

export function formatDuplicateConfigWarning(
  matches: DuplicateConfigMatch[],
  action: 'create' | 'enable' = 'create',
): string {
  const names = matches
    .slice(0, 3)
    .map((item) => `「${item.title}」`)
    .join('、');
  const more = matches.length > 3 ? `等 ${matches.length} 条` : '';
  const consequence = action === 'enable' ? '启用后可能与其重复推送' : '同时启用可能重复推送';
  return `已有启用中的任务${names}${more}与当前配置完全相同，${consequence}。仍要继续吗？`;
}
