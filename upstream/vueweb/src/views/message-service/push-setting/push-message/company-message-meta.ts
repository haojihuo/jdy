import type { MemberFieldRef } from '@/views/form-designer/utils/member-field-utils';
import type { DepartmentFieldRef } from '@/views/form-designer/utils/department-field-utils';
import type { TaskMessageDTO } from '../../api/message-task';
import {
  formatNowForTaskCreatedAt,
  resolveCurrentOperatorName,
} from '../../shared/task-created-at';
import type { PushMessageForm, RemindConditionMode, RemindType } from './push-message-form-types';
import { parseBusinessScenarioParts } from './push-message-form-types';
import { collectContentFieldMap, normalizeContentFieldMap } from './content-field-variables';
import {
  type BusinessTimeOffsetMode,
  type BusinessTimeOffsetUnit,
  type ReceiveScopeFormMemberField,
  type ReceiveScopeState,
  createDefaultReceiveScopeState,
  normalizeBusinessTimeOffsetUnit,
  normalizeReceiveScopeMutex,
} from './receive-scope';

export interface SerializedFilterCondition {
  fieldKey: string;
  fieldLabel: string;
  fieldType: string;
  operator: string;
  value: string;
  valueEnd?: string;
  memberRefs: MemberFieldRef[];
  departmentRefs: DepartmentFieldRef[];
  specialSettings?: Record<string, unknown>;
}

export interface EnterprisePushMeta {
  version: 1;
  systemId: number | null;
  columnId: number | null;
  businessFieldKeys: string[];
  scheduleMode: 'fixed' | 'business';
  businessTimeFieldKey: string;
  businessTimeFieldLabel: string;
  businessTimeOffsetMode: BusinessTimeOffsetMode;
  businessTimeOffsetValue: number;
  businessTimeOffsetUnit: BusinessTimeOffsetUnit;
  receiveScope: ReceiveScopeState;
  filterConditions: SerializedFilterCondition[];
  /** 提醒类型（可选，旧任务无此字段） */
  remindType?: RemindType;
  /** 提醒条件模式（可选） */
  remindConditionMode?: RemindConditionMode;
  /**
   * B 表单日期提醒：页面「重复类型 / 结束提醒时间」= 是否及按何周期再次提醒。
   * crontab 主字段对 B 仍写占位「不重复」；执行侧请读这两个字段。
   */
  formRepeatCycle?: string;
  formRepeatEndDate?: string;
  /**
   * A 自定义时间：页面选「每两周/每年」时 crontab 会映射成每周/每月，
   * 真实选项写入此字段供列表/复用回显。
   */
  uiRepeatCycle?: string;
  /** 创建时间快照（列表排序/展示；不参与配置指纹） */
  createdAt?: string;
  /** 创建人/操作人快照（详情展示；不参与配置指纹） */
  operator?: string;
  /**
   * 正文变量映射：content 里 {{field_id}} → 字段标题。
   * 发送侧按 field_id 从单据取值，不要按标题反查。
   */
  contentFieldMap?: Record<string, string>;
  /** 业务场景系统名快照（供发送侧替换 {{系统名称}}，不依赖 sendtype 前缀） */
  systemName?: string;
  /** 业务场景表单/栏目名快照（供发送侧替换 {{表单名称}}） */
  formName?: string;
}

const META_PREFIX = '::__meta=';

export function displayBusinessScenarioLabel(sendtype: string): string {
  const raw = (sendtype || '').trim();
  if (!raw) return '';
  const idx = raw.indexOf('::');
  return idx >= 0 ? raw.slice(0, idx) : raw;
}

function encodeMeta(meta: EnterprisePushMeta): string {
  return encodeURIComponent(JSON.stringify(meta));
}

function decodeMeta(encoded: string): EnterprisePushMeta | null {
  try {
    const parsed = JSON.parse(decodeURIComponent(encoded)) as EnterprisePushMeta;
    if (parsed?.version !== 1) return null;
    return normalizeEnterprisePushMeta(parsed);
  } catch {
    return null;
  }
}

function normalizeRemindType(raw: unknown): RemindType | undefined {
  if (raw === 'custom_time' || raw === 'form_datetime' || raw === 'on_submit') return raw;
  return undefined;
}

function normalizeRemindConditionMode(raw: unknown): RemindConditionMode | undefined {
  if (raw === 'any' || raw === 'match') return raw;
  return undefined;
}

function normalizeMetaOptionalString(value: unknown, trim = false): string | undefined {
  if (typeof value !== 'string') return undefined;
  return trim ? value.trim() : value;
}

function normalizeMetaFilterConditions(
  raw: EnterprisePushMeta['filterConditions'] | undefined,
): SerializedFilterCondition[] {
  if (!Array.isArray(raw)) return [];
  return raw.map((item) => ({
    fieldKey: item.fieldKey || '',
    fieldLabel: item.fieldLabel || '',
    fieldType: item.fieldType || 'text',
    operator: item.operator || 'eq',
    value: item.value ?? '',
    valueEnd: item.valueEnd,
    memberRefs: [...(item.memberRefs ?? [])],
    departmentRefs: [...(item.departmentRefs ?? [])],
    specialSettings: item.specialSettings ? { ...item.specialSettings } : undefined,
  }));
}

/** 兼容残缺 meta，保证复用/详情回显不因缺字段抛错 */
function normalizeEnterprisePushMeta(meta: EnterprisePushMeta): EnterprisePushMeta {
  const scope = meta.receiveScope ?? createDefaultReceiveScopeState();
  return {
    version: 1,
    systemId: meta.systemId ?? null,
    columnId: meta.columnId ?? null,
    businessFieldKeys: Array.isArray(meta.businessFieldKeys) ? [...meta.businessFieldKeys] : [],
    scheduleMode: meta.scheduleMode === 'business' ? 'business' : 'fixed',
    businessTimeFieldKey: meta.businessTimeFieldKey ?? '',
    businessTimeFieldLabel: meta.businessTimeFieldLabel ?? '',
    businessTimeOffsetMode: meta.businessTimeOffsetMode ?? 'before',
    businessTimeOffsetValue:
      typeof meta.businessTimeOffsetValue === 'number' ? meta.businessTimeOffsetValue : 5,
    businessTimeOffsetUnit: normalizeBusinessTimeOffsetUnit(meta.businessTimeOffsetUnit),
    receiveScope: {
      // 残缺 meta 不能默认 allStaff=true，否则会把动态字段互斥清掉
      ...createDefaultReceiveScopeState(),
      allStaff: false,
      ...scope,
      recipientMembers: [...(scope.recipientMembers ?? [])],
      recipientDepartments: [...(scope.recipientDepartments ?? [])],
      formMemberFields: [...(scope.formMemberFields ?? [])],
    },
    filterConditions: normalizeMetaFilterConditions(meta.filterConditions),
    remindType: normalizeRemindType(meta.remindType),
    remindConditionMode: normalizeRemindConditionMode(meta.remindConditionMode),
    formRepeatCycle: normalizeMetaOptionalString(meta.formRepeatCycle),
    formRepeatEndDate: normalizeMetaOptionalString(meta.formRepeatEndDate),
    uiRepeatCycle: normalizeMetaOptionalString(meta.uiRepeatCycle),
    contentFieldMap: normalizeContentFieldMap(meta.contentFieldMap),
    systemName: normalizeMetaOptionalString(meta.systemName, true),
    formName: normalizeMetaOptionalString(meta.formName, true),
    createdAt: normalizeMetaOptionalString(meta.createdAt),
    operator: normalizeMetaOptionalString(meta.operator, true),
  };
}

export function buildEnterpriseSendtype(form: PushMessageForm): string {
  // 勿用 contentType(text/custom) 冒充业务场景文案，否则复用会当成「未选场景」
  const rawLabel = (form.businessScenarioLabel || '').trim();
  const label =
    rawLabel &&
    rawLabel !== 'text' &&
    rawLabel !== 'custom' &&
    !/栏目#\d+/u.test(rawLabel) &&
    !/系统#\d+/u.test(rawLabel)
      ? rawLabel
      : '';
  const { systemName, formName } = parseBusinessScenarioParts(label);
  const meta: EnterprisePushMeta = {
    version: 1,
    systemId: form.systemId,
    columnId: form.columnId,
    businessFieldKeys: [...form.businessFieldKeys],
    scheduleMode: form.scheduleMode === 'business' ? 'business' : 'fixed',
    businessTimeFieldKey: form.businessTimeFieldKey,
    businessTimeFieldLabel: form.businessTimeFieldLabel,
    businessTimeOffsetMode: form.businessTimeOffsetMode,
    businessTimeOffsetValue: form.businessTimeOffsetValue,
    businessTimeOffsetUnit: form.businessTimeOffsetUnit,
    receiveScope: {
      ...form.receiveScope,
      recipientMembers: [...form.receiveScope.recipientMembers],
      recipientDepartments: [...form.receiveScope.recipientDepartments],
      formMemberFields: [...form.receiveScope.formMemberFields],
    },
    filterConditions: form.filterConditions.map((item) => ({
      fieldKey: item.fieldKey,
      fieldLabel: item.fieldLabel,
      fieldType: item.fieldType,
      operator: item.operator,
      value: item.value,
      valueEnd: item.valueEnd,
      memberRefs: [...(item.memberRefs ?? [])],
      departmentRefs: [...(item.departmentRefs ?? [])],
      specialSettings: item.specialSettings ? { ...item.specialSettings } : undefined,
    })),
    remindType: form.remindType,
    remindConditionMode: form.remindConditionMode,
    createdAt: formatNowForTaskCreatedAt(),
    contentFieldMap: collectContentFieldMap(form.content, form.contentFieldMap),
    ...(systemName ? { systemName } : {}),
    ...(formName ? { formName } : {}),
    ...(form.remindType === 'form_datetime'
      ? {
          formRepeatCycle: form.repeatCycle,
          formRepeatEndDate: form.repeatEndDate,
        }
      : {}),
    ...(form.remindType === 'custom_time' &&
    (form.repeatCycle === '每两周' || form.repeatCycle === '每年')
      ? { uiRepeatCycle: form.repeatCycle }
      : {}),
  };
  const operator = resolveCurrentOperatorName();
  if (operator) meta.operator = operator;
  // 前缀允许空（靠 meta.systemName/formName + systemId/columnId 补齐），切勿再写 text/custom
  return `${label}${META_PREFIX}${encodeMeta(meta)}`;
}

function parseReceiveTargets(sendman: string): string[] {
  return sendman
    .split(',')
    .map((item) => item.trim())
    .filter(Boolean)
    .map((item) => (item.startsWith('form_designer:') ? 'form_designer' : item));
}

/** sendman 里 form_designer:key1|key2 作为动态字段兜底（不依赖 meta / formMemberFieldKeys） */
function parseFormMemberKeysFromSendman(sendman: string): string[] {
  return sendman
    .split(',')
    .map((item) => item.trim())
    .filter((item) => item.startsWith('form_designer:'))
    .flatMap((item) =>
      item
        .slice('form_designer:'.length)
        .split('|')
        .map((key) => key.trim())
        .filter(Boolean),
    );
}

function memberRefsFromIds(ids: string[]): MemberFieldRef[] {
  return ids.map((id) => ({ id, name: id }));
}

function departmentRefsFromIds(ids: string[]): DepartmentFieldRef[] {
  return ids.map((id) => ({ id, name: id }));
}

function parseLegacyBusinessMeta(sendtype: string): Partial<EnterprisePushMeta> {
  const match = sendtype.match(/::business=([^:]+(?:::[^:]+)*)?$/);
  if (!match) return {};
  const parts = match[1].split(';').filter(Boolean);
  const formMembersPart = parts.find((item) => item.startsWith('formMembers:'));
  const scheduleParts = parts.filter((item) => !item.startsWith('formMembers:'));
  const formMemberFieldKeys = formMembersPart
    ? formMembersPart.replace('formMembers:', '').split('|').filter(Boolean)
    : [];

  const receiveScope = createDefaultReceiveScopeState();
  receiveScope.allStaff = false;
  if (formMemberFieldKeys.length) {
    receiveScope.formDesigner = true;
    receiveScope.formMemberFields = formMemberFieldKeys.map((fieldKey) => ({
      fieldKey,
      fieldLabel: fieldKey,
      fieldType: 'member_single',
    }));
  }

  return {
    scheduleMode: 'business',
    businessTimeFieldKey: scheduleParts[0] ?? '',
    businessTimeOffsetMode: (scheduleParts[1] as BusinessTimeOffsetMode) ?? 'before',
    businessTimeOffsetValue: Number(scheduleParts[2]) || 1,
    businessTimeOffsetUnit: normalizeBusinessTimeOffsetUnit(scheduleParts[3] ?? 'day'),
    receiveScope,
  };
}

export function parseEnterpriseSendtype(sendtype: string): {
  businessScenarioLabel: string;
  meta: EnterprisePushMeta | null;
} {
  const raw = (sendtype || '').trim();
  if (!raw) {
    return { businessScenarioLabel: '', meta: null };
  }

  const metaIndex = raw.indexOf(META_PREFIX);
  if (metaIndex >= 0) {
    const businessScenarioLabel = raw.slice(0, metaIndex);
    const meta = decodeMeta(raw.slice(metaIndex + META_PREFIX.length));
    return { businessScenarioLabel, meta };
  }

  const legacyBusinessIndex = raw.indexOf('::business=');
  const businessScenarioLabel = legacyBusinessIndex >= 0 ? raw.slice(0, legacyBusinessIndex) : raw;
  const legacy = legacyBusinessIndex >= 0 ? parseLegacyBusinessMeta(raw) : {};
  return {
    businessScenarioLabel,
    meta: legacy.receiveScope
      ? ({
          version: 1,
          systemId: null,
          columnId: null,
          businessFieldKeys: [],
          scheduleMode: legacy.scheduleMode ?? 'fixed',
          businessTimeFieldKey: legacy.businessTimeFieldKey ?? '',
          businessTimeFieldLabel: '',
          businessTimeOffsetMode: legacy.businessTimeOffsetMode ?? 'before',
          businessTimeOffsetValue: legacy.businessTimeOffsetValue ?? 1,
          businessTimeOffsetUnit: normalizeBusinessTimeOffsetUnit(
            legacy.businessTimeOffsetUnit ?? 'day',
          ),
          receiveScope: legacy.receiveScope!,
          filterConditions: [],
        } satisfies EnterprisePushMeta)
      : null,
  };
}

export function formatStructuredSendmanids(form: PushMessageForm): string {
  const scope = form.receiveScope;
  const chunks: string[] = [];
  if (scope.specifiedUsers && scope.recipientMembers.length) {
    const ids = scope.recipientMembers.map((item) => String(item.id ?? '').trim()).filter(Boolean);
    if (ids.length) chunks.push(`m:${ids.join(',')}`);
  }
  if (scope.orgTree && scope.recipientDepartments.length) {
    const ids = scope.recipientDepartments
      .map((item) => String(item.id ?? '').trim())
      .filter(Boolean);
    if (ids.length) chunks.push(`d:${ids.join(',')}`);
  }
  // 动态成员字段写入 sendmanids，避免仅依赖易截断的 sendtype meta / 未回传的 formMemberFieldKeys
  if (scope.formDesigner && scope.formMemberFields.length) {
    const keys = scope.formMemberFields
      .map((item) => String(item.fieldKey ?? '').trim())
      .filter(Boolean);
    if (keys.length) chunks.push(`f:${keys.join(',')}`);
  }
  if (chunks.length) return chunks.join(';');
  return '';
}

type ParsedSendmanids = Pick<ReceiveScopeState, 'recipientMembers' | 'recipientDepartments'> & {
  formMemberFieldKeys: string[];
};

function parseStructuredSendmanids(sendmanids: string, targets: string[]): ParsedSendmanids {
  const empty: ParsedSendmanids = {
    recipientMembers: [],
    recipientDepartments: [],
    formMemberFieldKeys: [],
  };
  const raw = (sendmanids || '').trim();
  if (!raw) return empty;

  if (raw.includes('m:') || raw.includes('d:') || raw.includes('f:')) {
    const members: MemberFieldRef[] = [];
    const departments: DepartmentFieldRef[] = [];
    const formMemberFieldKeys: string[] = [];
    for (const chunk of raw.split(';')) {
      if (chunk.startsWith('m:')) {
        members.push(...memberRefsFromIds(chunk.slice(2).split(',').filter(Boolean)));
      } else if (chunk.startsWith('d:')) {
        departments.push(...departmentRefsFromIds(chunk.slice(2).split(',').filter(Boolean)));
      } else if (chunk.startsWith('f:')) {
        formMemberFieldKeys.push(
          ...chunk
            .slice(2)
            .split(',')
            .map((item) => item.trim())
            .filter(Boolean),
        );
      }
    }
    return { recipientMembers: members, recipientDepartments: departments, formMemberFieldKeys };
  }

  const ids = raw.split(',').filter(Boolean);
  // 旧格式同时含组织+指定人且无 m:/d: 前缀时，无法区分 ID 类型，勿猜测
  if (targets.includes('specified_users') && targets.includes('org_tree')) {
    return {
      recipientMembers: [],
      recipientDepartments: [],
      formMemberFieldKeys: [],
    };
  }
  // 注意：裸 org_tree + 无前缀 ids 在 resolveDtoRecipientRefs 的 organization 分支处理；
  // 这里仅兜底「无 sendmantype、也无 sendmandeptid」的历史脏数据，不当成部门以免误显成员快照
  if (targets.includes('org_tree')) {
    return {
      recipientMembers: [],
      recipientDepartments: [],
      formMemberFieldKeys: [],
    };
  }
  if (targets.includes('specified_users')) {
    return {
      recipientMembers: memberRefsFromIds(ids),
      recipientDepartments: [],
      formMemberFieldKeys: [],
    };
  }
  return empty;
}

function preferNamedRef<T extends { id?: string; name?: string }>(a: T, b: T): T {
  const aName = String(a.name ?? '').trim();
  const bName = String(b.name ?? '').trim();
  const aId = String(a.id ?? '').trim();
  const aNeeds = !aName || aName === aId || /^\d+$/.test(aName);
  if (aNeeds && bName && bName !== String(b.id ?? '').trim()) return b;
  return a;
}

function mergeIdNameRefs<T extends { id?: string; name?: string }>(
  primary: T[],
  secondary: T[],
): T[] {
  const map = new Map<string, T>();
  for (const item of [...secondary, ...primary]) {
    const id = String(item.id ?? '').trim();
    if (id) {
      const prev = map.get(id);
      map.set(id, prev ? preferNamedRef(prev, item) : item);
    }
  }
  return [...map.values()];
}

function mergeFormMemberFields(
  primary: ReceiveScopeState['formMemberFields'],
  secondary: ReceiveScopeState['formMemberFields'],
): ReceiveScopeState['formMemberFields'] {
  const map = new Map<string, ReceiveScopeState['formMemberFields'][number]>();
  for (const item of [...secondary, ...primary]) {
    const key = String(item.fieldKey ?? '').trim();
    if (!key) {
      // skip empty key
    } else {
      const prev = map.get(key);
      if (!prev) {
        map.set(key, item);
      } else {
        const prevLabel = String(prev.fieldLabel ?? '').trim();
        const nextLabel = String(item.fieldLabel ?? '').trim();
        const prevNeeds = !prevLabel || prevLabel === key;
        map.set(key, prevNeeds && nextLabel && nextLabel !== key ? item : prev);
      }
    }
  }
  return [...map.values()];
}

/** meta 提供展示名，DTO 顶栏字段补结构（尤其是动态字段） */
function mergeReceiveScopeFromMetaAndDto(
  fromMeta: ReceiveScopeState,
  fromDto: ReceiveScopeState,
): ReceiveScopeState {
  if (fromMeta.allStaff && !receiveScopeHasConcreteTargets(fromMeta)) {
    return fromDto;
  }

  const merged = {
    ...createDefaultReceiveScopeState(),
    allStaff: false,
    recipientMembers: mergeIdNameRefs(fromMeta.recipientMembers, fromDto.recipientMembers),
    recipientDepartments: mergeIdNameRefs(
      fromMeta.recipientDepartments,
      fromDto.recipientDepartments,
    ),
    formMemberFields: mergeFormMemberFields(fromMeta.formMemberFields, fromDto.formMemberFields),
  } satisfies ReceiveScopeState;

  merged.specifiedUsers = merged.recipientMembers.length > 0;
  merged.orgTree = merged.recipientDepartments.length > 0;
  merged.formDesigner = merged.formMemberFields.length > 0;

  if (!receiveScopeHasConcreteTargets(merged) && fromMeta.allStaff) {
    merged.allStaff = true;
  }

  return merged;
}

export function dtoToReceiveScope(
  dto: TaskMessageDTO,
  meta: EnterprisePushMeta | null,
): ReceiveScopeState {
  const fromDto = buildReceiveScopeFromDtoFields(dto);
  const dtoHasConcrete = receiveScopeHasConcreteTargets(fromDto);
  const sendmantype = readDtoSendManType(dto);
  const sendmandeptid = readDtoSendManDeptId(dto);

  let result: ReceiveScopeState;

  if (meta?.receiveScope) {
    const scope = meta.receiveScope;
    // 先不要 mutex：meta 若误带 allStaff，会把动态字段清掉
    const fromMetaRaw: ReceiveScopeState = {
      ...createDefaultReceiveScopeState(),
      ...scope,
      recipientMembers: [...(scope.recipientMembers ?? [])],
      recipientDepartments: [...(scope.recipientDepartments ?? [])],
      formMemberFields: [...(scope.formMemberFields ?? [])],
    };
    if (fromMetaRaw.allStaff && receiveScopeHasConcreteTargets(fromMetaRaw)) {
      fromMetaRaw.allStaff = false;
    }
    const fromMeta = normalizeReceiveScopeMutex(fromMetaRaw);

    if (fromMeta.allStaff && !receiveScopeHasConcreteTargets(fromMeta) && dtoHasConcrete) {
      result = normalizeReceiveScopeMutex(fromDto);
    } else {
      result = normalizeReceiveScopeMutex(mergeReceiveScopeFromMetaAndDto(fromMeta, fromDto));
    }
  } else {
    result = normalizeReceiveScopeMutex(fromDto);
  }

  // organization：强制以 sendmandeptid 为配置部门，避免 meta/旧逻辑把成员快照当成部门
  if (sendmantype === 'organization' && sendmandeptid) {
    const depts = deptRefsFromSendManDeptId(sendmandeptid).map((item) => {
      const named = result.recipientDepartments.find(
        (dept) => String(dept.id ?? '').trim() === item.id,
      );
      const name = String(named?.name ?? '').trim();
      if (name && name !== item.id && !/^\d+$/.test(name)) {
        return { ...item, name };
      }
      return item;
    });
    result = normalizeReceiveScopeMutex({
      ...result,
      allStaff: false,
      orgTree: depts.length > 0,
      recipientDepartments: depts,
      // 配置回显不展示执行侧展开的成员快照
      specifiedUsers: false,
      recipientMembers: [],
    });
  }

  return result;
}

function receiveScopeHasConcreteTargets(scope: ReceiveScopeState): boolean {
  return (
    (scope.orgTree && scope.recipientDepartments.length > 0) ||
    (scope.specifiedUsers && scope.recipientMembers.length > 0) ||
    (scope.formDesigner && scope.formMemberFields.length > 0)
  );
}

function readDtoSendManType(dto: TaskMessageDTO): string {
  return String(
    (dto as TaskMessageDTO & { sendmantype?: string; sendManType?: string }).sendmantype ||
      (dto as TaskMessageDTO & { sendManType?: string }).sendManType ||
      '',
  )
    .trim()
    .toLowerCase();
}

function readDtoSendManDeptId(dto: TaskMessageDTO): string {
  return String(
    (dto as TaskMessageDTO & { sendmandeptid?: string; sendManDeptId?: string }).sendmandeptid ||
      (dto as TaskMessageDTO & { sendManDeptId?: string }).sendManDeptId ||
      '',
  ).trim();
}

function readDtoFormMemberFieldKeys(dto: TaskMessageDTO): string[] {
  const raw = String(
    (dto as TaskMessageDTO & { formMemberFieldKeys?: string; formmemberfieldkeys?: string })
      .formMemberFieldKeys ||
      (dto as TaskMessageDTO & { formmemberfieldkeys?: string }).formmemberfieldkeys ||
      '',
  ).trim();
  if (!raw) return [];
  return raw
    .split(',')
    .map((item) => item.trim())
    .filter(Boolean);
}

function uniqueKeys(keys: string[]): string[] {
  return [...new Set(keys.filter(Boolean))];
}

/** 从 crontab 顶栏字段还原接收范围（不依赖 sendtype meta） */
function buildReceiveScopeFromDtoFields(dto: TaskMessageDTO): ReceiveScopeState {
  const state = createDefaultReceiveScopeState();
  state.allStaff = false;

  const sendmantype = readDtoSendManType(dto);
  const sendman = String(dto.sendman || '').trim();
  const targets = parseReceiveTargets(sendman);
  const sendmanids = String(dto.sendmanids || '').trim();
  const sendmandeptid = readDtoSendManDeptId(dto);
  const parsed = resolveDtoRecipientRefs({
    sendmanids,
    sendmandeptid,
    targets,
    sendmantype,
  });
  const formKeys = uniqueKeys([
    ...readDtoFormMemberFieldKeys(dto),
    ...parsed.formMemberFieldKeys,
    ...parseFormMemberKeysFromSendman(sendman),
  ]);
  const { recipientMembers, recipientDepartments } = parsed;

  if (
    shouldUseAllStaffScope({
      sendmantype,
      targets,
      sendman,
      sendmanids,
      sendmandeptid,
      formKeys,
      recipientMembers,
      recipientDepartments,
    })
  ) {
    state.allStaff = true;
    return state;
  }

  applyDtoOrgScope(state, {
    recipientDepartments,
    targets,
    sendmantype,
  });
  applyDtoMemberScope(state, {
    recipientMembers,
    targets,
    sendmantype,
  });
  applyDtoFormMemberScope(state, {
    formKeys,
    targets,
    sendmantype,
  });

  if (!state.orgTree && !state.specifiedUsers && !state.formDesigner) {
    state.allStaff = true;
  }

  return state;
}

function deptRefsFromSendManDeptId(sendmandeptid: string): DepartmentFieldRef[] {
  return sendmandeptid
    .split(',')
    .map((id) => id.trim())
    .filter(Boolean)
    .map((id) => ({ id, name: id }));
}

function hasStructuredSendmanids(sendmanids: string): boolean {
  return sendmanids.includes('m:') || sendmanids.includes('d:') || sendmanids.includes('f:');
}

function resolveDtoRecipientRefs(input: {
  sendmanids: string;
  sendmandeptid: string;
  targets: string[];
  sendmantype: string;
}): ParsedSendmanids {
  const { sendmanids, sendmandeptid, targets, sendmantype } = input;
  const structured = hasStructuredSendmanids(sendmanids);

  /**
   * crontab 企业端约定（apidoc）：
   * - organization：配置部门在 sendmandeptid；执行时会把部门下成员写入 sendmanids
   * - 因此裸 sendmanids 在 organization 下是「发送快照成员 ID」，绝不能当成部门回显
   */
  if (
    !structured &&
    (sendmantype === 'organization' ||
      (targets.includes('org_tree') &&
        !targets.includes('specified_users') &&
        Boolean(sendmandeptid)))
  ) {
    return {
      recipientMembers: [],
      recipientDepartments: deptRefsFromSendManDeptId(sendmandeptid),
      formMemberFieldKeys: [],
    };
  }

  // specifial：裸 sendmanids 才是指定人员
  if (
    !structured &&
    (sendmantype === 'specifial' ||
      sendmantype === 'special' ||
      (targets.includes('specified_users') && !targets.includes('org_tree')))
  ) {
    return {
      recipientMembers: memberRefsFromIds(
        sendmanids
          .split(',')
          .map((id) => id.trim())
          .filter(Boolean),
      ),
      recipientDepartments: deptRefsFromSendManDeptId(sendmandeptid),
      formMemberFieldKeys: [],
    };
  }

  const parsed = parseStructuredSendmanids(
    sendmanids,
    targets.length ? targets : ['specified_users', 'org_tree'],
  );
  let recipientDepartments = parsed.recipientDepartments;
  if (!recipientDepartments.length && sendmandeptid) {
    recipientDepartments = deptRefsFromSendManDeptId(sendmandeptid);
  }
  return {
    recipientMembers: parsed.recipientMembers,
    recipientDepartments,
    formMemberFieldKeys: parsed.formMemberFieldKeys,
  };
}

function shouldUseAllStaffScope(params: {
  sendmantype: string;
  targets: string[];
  sendman: string;
  sendmanids: string;
  sendmandeptid: string;
  formKeys: string[];
  recipientMembers: ParsedSendmanids['recipientMembers'];
  recipientDepartments: ParsedSendmanids['recipientDepartments'];
}) {
  const wantsAll =
    params.sendmantype === 'all' ||
    params.targets.includes('all_staff') ||
    (!params.sendman &&
      !params.sendmanids &&
      !params.sendmandeptid &&
      !params.formKeys.length &&
      params.sendmantype === '');
  return (
    wantsAll &&
    !params.recipientMembers.length &&
    !params.recipientDepartments.length &&
    !params.formKeys.length
  );
}

function applyDtoOrgScope(
  state: ReceiveScopeState,
  params: {
    recipientDepartments: ParsedSendmanids['recipientDepartments'];
    targets: string[];
    sendmantype: string;
  },
) {
  if (
    params.recipientDepartments.length ||
    params.targets.includes('org_tree') ||
    params.sendmantype === 'organization'
  ) {
    state.orgTree = params.recipientDepartments.length > 0;
    state.recipientDepartments = params.recipientDepartments;
  }
}

function applyDtoMemberScope(
  state: ReceiveScopeState,
  params: {
    recipientMembers: ParsedSendmanids['recipientMembers'];
    targets: string[];
    sendmantype: string;
  },
) {
  if (
    params.recipientMembers.length ||
    params.targets.includes('specified_users') ||
    params.sendmantype === 'specifial' ||
    params.sendmantype === 'special'
  ) {
    state.specifiedUsers = params.recipientMembers.length > 0;
    state.recipientMembers = params.recipientMembers;
  }
}

function applyDtoFormMemberScope(
  state: ReceiveScopeState,
  params: {
    formKeys: string[];
    targets: string[];
    sendmantype: string;
  },
) {
  if (
    !(
      params.formKeys.length ||
      params.targets.includes('form_designer') ||
      params.sendmantype === 'form'
    )
  ) {
    return;
  }
  if (!params.formKeys.length) return;
  state.formDesigner = true;
  state.formMemberFields = params.formKeys.map((fieldKey) => ({
    fieldKey,
    fieldLabel: fieldKey,
    fieldType: 'member_single',
  }));
}

export function metaToFilterConditions(meta: EnterprisePushMeta | null) {
  if (!meta?.filterConditions?.length) return [];
  return meta.filterConditions.map((item, index) => ({
    id: `reuse-filter-${index}`,
    fieldKey: item.fieldKey,
    fieldLabel: item.fieldLabel,
    fieldType: item.fieldType,
    operator: item.operator,
    value: item.value,
    valueEnd: item.valueEnd,
    memberRefs: [...(item.memberRefs ?? [])],
    departmentRefs: [...(item.departmentRefs ?? [])],
    specialSettings: item.specialSettings ? { ...item.specialSettings } : undefined,
  }));
}

function parseJsonObject(raw: unknown): Record<string, unknown> | null {
  if (raw && typeof raw === 'object' && !Array.isArray(raw)) {
    return raw as Record<string, unknown>;
  }
  if (typeof raw !== 'string') return null;
  const text = raw.trim();
  if (!text) return null;
  try {
    const parsed = JSON.parse(text) as unknown;
    if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
      return parsed as Record<string, unknown>;
    }
  } catch {
    return null;
  }
  return null;
}

function mapRawIdRefs(raw: unknown): Array<{ id: string; name: string }> {
  if (!Array.isArray(raw)) return [];
  return raw.map((ref) => {
    if (ref && typeof ref === 'object' && !Array.isArray(ref)) {
      const obj = ref as { id?: string | number; name?: string };
      return { id: String(obj.id ?? ''), name: String(obj.name ?? obj.id ?? '') };
    }
    return { id: String(ref ?? ''), name: String(ref ?? '') };
  });
}

function pickRawIdList(row: Record<string, unknown>, primary: string, fallback: string): unknown[] {
  if (Array.isArray(row[primary])) return row[primary] as unknown[];
  if (Array.isArray(row[fallback])) return row[fallback] as unknown[];
  return [];
}

function readRawFieldString(row: Record<string, unknown>, keys: string[], fallback = ''): string {
  for (const key of keys) {
    if (row[key] === undefined || row[key] === null) {
      // keep scanning
    } else {
      const text = String(row[key]).trim();
      if (text) return text;
    }
  }
  return fallback;
}

function mapOneRawConditionRow(
  item: unknown,
  index: number,
): ReturnType<typeof metaToFilterConditions>[number] | null {
  if (!item || typeof item !== 'object' || Array.isArray(item)) return null;
  const row = item as Record<string, unknown>;
  const fieldKey = readRawFieldString(row, ['fieldKey', 'field_key', 'field']);
  if (!fieldKey) return null;
  const hasValueEnd = row.valueEnd !== undefined || row.value_end !== undefined;
  const special =
    row.specialSettings && typeof row.specialSettings === 'object'
      ? { ...(row.specialSettings as Record<string, unknown>) }
      : undefined;
  return {
    id: `dto-filter-${index}`,
    fieldKey,
    fieldLabel: readRawFieldString(row, ['fieldLabel', 'field_label'], fieldKey),
    fieldType: readRawFieldString(row, ['fieldType', 'field_type'], 'text') || 'text',
    operator: readRawFieldString(row, ['operator'], 'eq') || 'eq',
    value: String(row.value ?? ''),
    valueEnd: hasValueEnd ? String(row.valueEnd ?? row.value_end ?? '') : undefined,
    memberRefs: mapRawIdRefs(pickRawIdList(row, 'memberIds', 'memberRefs')),
    departmentRefs: mapRawIdRefs(pickRawIdList(row, 'departmentIds', 'departmentRefs')),
    specialSettings: special,
  };
}

function mapRawConditionRows(raw: unknown): ReturnType<typeof metaToFilterConditions> {
  if (!Array.isArray(raw)) return [];
  const rows: ReturnType<typeof metaToFilterConditions> = [];
  raw.forEach((item, index) => {
    const mapped = mapOneRawConditionRow(item, index);
    if (mapped) rows.push(mapped);
  });
  return rows;
}

/**
 * 详情/复用/列表：sendtype meta 优先；现网常不回传 sendtype 时回退 condition / filter_rules。
 */
function pickFilterRulesRaw(dto: { filter_rules?: unknown; filterRules?: unknown }): unknown {
  const snake = dto.filter_rules;
  if (typeof snake === 'string' && snake.trim()) return snake;
  if (snake && typeof snake === 'object') return snake;
  const camel = dto.filterRules;
  if (typeof camel === 'string' && camel.trim()) return camel;
  if (camel && typeof camel === 'object') return camel;
  return null;
}

export function extractFilterConditionsFromTaskDto(dto: {
  sendtype?: string;
  condition?: unknown;
  conditiontype?: string;
  filter_rules?: unknown;
  filterRules?: unknown;
}): ReturnType<typeof metaToFilterConditions> {
  const { meta } = parseEnterpriseSendtype(dto.sendtype || '');
  const fromMeta = metaToFilterConditions(meta);
  if (fromMeta.length) return fromMeta;

  const fromCondition = parseJsonObject(dto.condition);
  if (fromCondition) {
    const rows = mapRawConditionRows(fromCondition.conditions ?? fromCondition);
    if (rows.length) return rows;
  }

  // 勿用 filter_rules ?? filterRules：空字符串会挡住已解析好的 filterRules 对象
  const fromRules = parseJsonObject(pickFilterRulesRaw(dto));
  if (fromRules) {
    const rows = mapRawConditionRows(fromRules.conditions ?? fromRules.filterConditions);
    if (rows.length) return rows;
  }

  return [];
}

export function resolveRemindConditionModeFromTaskDto(
  dto: {
    sendtype?: string;
    conditiontype?: string;
  },
  conditions: ReturnType<typeof metaToFilterConditions>,
): 'any' | 'match' {
  if (conditions.length > 0) return 'match';
  const { meta } = parseEnterpriseSendtype(dto.sendtype || '');
  if (meta?.remindConditionMode === 'match' || meta?.remindConditionMode === 'any') {
    return meta.remindConditionMode;
  }
  const conditionType = String(dto.conditiontype || '')
    .trim()
    .toLowerCase();
  if (conditionType === 'condition' || conditionType === '满足条件的数据') return 'match';
  return 'any';
}

export function hydrateFormMemberFieldLabels(
  fields: ReceiveScopeFormMemberField[],
  scenarioFields: Array<{ field_id: string; label: string; type: string }>,
): ReceiveScopeFormMemberField[] {
  return fields.map((field) => {
    const match = scenarioFields.find((item) => item.field_id === field.fieldKey);
    if (!match) return field;
    return {
      fieldKey: match.field_id,
      fieldLabel: match.label,
      fieldType: match.type,
    };
  });
}
