import {
  type TreeNode,
  fetchSystemColumnList,
  fetchSystemColumnTree,
} from '@/service/api/system-column';
import { getSystemConfigList } from '@/service/mock/system-config';
import { type PickerMember, fetchMemberPickerData } from '@/features/member-picker';
import type { TaskMessageDTO } from '../../api/message-task';
import { dtoToReceiveScope, parseEnterpriseSendtype } from './company-message-meta';
import { buildFilterConditionsSummary, buildSendLogicSummary } from './push-display-utils';
import { hydrateFilterConditionNames } from './filter-condition-name-hydration';
import type { FilterCondition } from './push-message-form-types';
import type { PushTaskListItem as CompanyPushTaskListItem } from './push-task-list-types';
import {
  BUSINESS_TIME_OFFSET_MODE_OPTIONS,
  BUSINESS_TIME_OFFSET_UNIT_OPTIONS,
  type ReceiveScopeState,
  normalizeBusinessTimeOffsetUnit,
  resolveDynamicReceiveScopeSummary,
  resolveFixedReceiveScopeSummary,
  resolveReceiveScopeSummary,
} from './receive-scope';
import { collectContentFieldMap, hasUnresolvedContentFieldIds } from './content-field-variables';
import { loadScenarioFormDisplayFields } from './scenario-fields-loader';

/** 丢掉 contentType 占位，以及「系统#25 / 栏目#9」这类 ID 兜底文案，迫使按栏目树再解析 */
function sanitizeBusinessScenarioLabel(label: string | undefined | null): string {
  const text = String(label || '').trim();
  if (!text || text === 'text' || text === 'custom') return '';
  if (/(?:^|[\s/])(?:系统|栏目)#\d+(?:$|[\s/])/u.test(text) || /^(?:系统|栏目)#\d+$/u.test(text)) {
    return '';
  }
  if (/栏目#\d+/u.test(text) || /系统#\d+/u.test(text)) return '';
  return text;
}

function isWeakScenarioName(name: string): boolean {
  const text = String(name || '').trim();
  if (!text) return true;
  if (text === 'text' || text === 'custom') return true;
  if (/^(?:系统|栏目)#\d+$/u.test(text)) return true;
  if (/^\d+$/u.test(text)) return true;
  return false;
}

function readDtoSystemId(dto: TaskMessageDTO): number | null {
  const raw =
    (dto as TaskMessageDTO & { systemid?: string; systemId?: string; system_id?: string })
      .systemid ??
    (dto as TaskMessageDTO & { systemId?: string }).systemId ??
    (dto as TaskMessageDTO & { system_id?: string }).system_id;
  if (raw === undefined || raw === null || String(raw).trim() === '') return null;
  const n = Number(raw);
  return Number.isFinite(n) ? n : null;
}

function readDtoProjectId(dto: TaskMessageDTO): number | null {
  const raw =
    (dto as TaskMessageDTO & { projectid?: string; projectId?: string; project_id?: string })
      .projectid ??
    (dto as TaskMessageDTO & { projectId?: string }).projectId ??
    (dto as TaskMessageDTO & { project_id?: string }).project_id;
  if (raw === undefined || raw === null || String(raw).trim() === '') return null;
  const n = Number(raw);
  return Number.isFinite(n) ? n : null;
}

function findColumnNode(nodes: TreeNode[], columnId: number): TreeNode | null {
  for (const node of nodes) {
    if (node.column_id === columnId || Number(node.id) === columnId) return node;
    if (node.children?.length) {
      const matched = findColumnNode(node.children, columnId);
      if (matched) return matched;
    }
  }
  return null;
}

/** 名称仍是 ID 形态时需要补齐 */
function needsNameHydration(id: string, name: string): boolean {
  const current = name.trim();
  if (!current) return true;
  if (current === id) return true;
  return /^\d+$/.test(current);
}

function setDeptNameAlias(map: Map<string, string>, id: string, name: string) {
  if (!id || !name) return;
  map.set(id, name);
  const asNum = Number(id);
  if (Number.isFinite(asNum)) map.set(String(asNum), name);
}

function flattenDeptNames(
  nodes: Array<{ id: string; name: string; children?: typeof nodes }>,
  map: Map<string, string>,
) {
  for (const node of nodes) {
    const name = String(node.name || '').trim();
    const id = String(node.id ?? '').trim();
    setDeptNameAlias(map, id, name);
    if (node.children?.length) flattenDeptNames(node.children, map);
  }
}

function lookupDeptName(deptNames: Map<string, string>, id: string): string | undefined {
  const direct = deptNames.get(id);
  if (direct) return direct;
  const asNum = Number(id);
  if (Number.isFinite(asNum)) return deptNames.get(String(asNum));
  return undefined;
}

function lookupMemberName(members: PickerMember[], id: string): string | undefined {
  // 已落库的是 platform user_id 时优先按账号认人，避免 iam 与 user_id 撞号显示成另一个人
  const byPlatform = members.find((member) => String(member.platformUserId || '') === id);
  if (byPlatform?.name) return byPlatform.name;
  const byId = members.find((member) => member.id === id || String(member.id) === id);
  if (byId?.name) return byId.name;
  const asNum = Number(id);
  if (Number.isFinite(asNum)) {
    const byPlatNum = members.find(
      (member) => String(member.platformUserId || '') === String(asNum),
    );
    if (byPlatNum?.name) return byPlatNum.name;
    const byNum = members.find((member) => String(member.id) === String(asNum));
    if (byNum?.name) return byNum.name;
  }
  return undefined;
}

/** 复用/详情：把接收范围里的人员/部门 ID 补成展示名 */
export async function hydrateReceiveScopeDisplayNames(
  scope: ReceiveScopeState,
): Promise<ReceiveScopeState> {
  const { members, deptNames } = await loadOrgNameMaps();
  return hydrateReceiveScopeNames(scope, members, deptNames);
}

/** 复用任务时把接口回退的筛选 ID 补成人名，不改变保存和匹配使用的 IAM ID。 */
export async function hydrateFilterConditionsDisplayNames(
  conditions: FilterCondition[],
): Promise<FilterCondition[]> {
  const { members, deptNames } = await loadOrgNameMaps();
  return hydrateFilterConditionNames(conditions, members, deptNames);
}

function hydrateReceiveScopeNames(
  scope: ReceiveScopeState,
  members: PickerMember[],
  deptNames: Map<string, string>,
): ReceiveScopeState {
  const byIam = new Map(members.map((member) => [String(member.id), member]));
  const byUser = new Map<string, PickerMember>();
  for (const member of members) {
    if (member.platformUserId && member.platformUserId > 0) {
      byUser.set(String(member.platformUserId), member);
    }
  }

  return {
    ...scope,
    recipientMembers: scope.recipientMembers.map((item) => {
      const id = String(item.id ?? '').trim();
      const current = String(item.name ?? '').trim();
      // 落库后 id 是 user_id；撞号时优先账号，避免显示成 iam 同号的另一个人
      const fromPicker = byUser.get(id) || byIam.get(id);
      if (fromPicker) {
        const department = String(fromPicker.department ?? '').trim();
        const jobNo = String(fromPicker.jobNo ?? '').trim();
        return {
          ...item,
          name: fromPicker.name || current || id,
          ...(department ? { department } : {}),
          ...(jobNo ? { jobNo } : {}),
        };
      }
      if (!needsNameHydration(id, current)) return item;
      const fallback = lookupMemberName(members, id);
      return fallback ? { ...item, name: fallback } : item;
    }),
    recipientDepartments: scope.recipientDepartments.map((item) => {
      const id = String(item.id ?? '').trim();
      const current = String(item.name ?? '').trim();
      if (!needsNameHydration(id, current)) return item;
      const resolved = lookupDeptName(deptNames, id);
      return resolved ? { ...item, name: resolved } : item;
    }),
  };
}

const scenarioLabelCache = new Map<string, string>();
let systemsCache: Awaited<ReturnType<typeof getSystemConfigList>> | null = null;
const columnTreeCache = new Map<number, TreeNode[]>();
const columnTreeInflight = new Map<number, Promise<TreeNode[]>>();

let orgCachePromise: Promise<{
  members: PickerMember[];
  deptNames: Map<string, string>;
}> | null = null;

/** 企业切换或名册拉取失败后清空，避免线上空结果被永久缓存成「一直显示 ID」 */
export function invalidateOrgNameMapsCache() {
  orgCachePromise = null;
}

/** 进列表页预热名册，缩短首次 hydrate 等待 */
export function prefetchOrgNameMaps() {
  return loadOrgNameMaps().catch(() => undefined);
}

/** 接收范围文案是否仍是未解析的人员/部门 ID（避免先闪数字再变人名） */
export function looksLikeUnresolvedReceiveScopeSummary(summary: string): boolean {
  const text = String(summary || '').trim();
  if (!text || text === '未配置' || text.includes('解析中')) return false;
  if (/指定人员[：:]\s*\d/.test(text)) return true;
  if (/组织[：:]\s*\d/.test(text)) return true;
  if (/(?:^|[；;、,\s])\d{2,}(?:\s*[、,，]\s*\d{2,})+/.test(text)) return true;
  return false;
}

export function maskUnresolvedReceiveScopeOnItem<
  T extends {
    receiveScopeSummary?: string;
    fixedReceiveScopeSummary?: string;
    dynamicReceiveScopeSummary?: string;
    sendLogicSummary?: string;
  },
>(item: T): T {
  const mask = '接收人解析中…';
  const next = { ...item };
  if (looksLikeUnresolvedReceiveScopeSummary(String(next.receiveScopeSummary || ''))) {
    next.receiveScopeSummary = mask;
  }
  if (looksLikeUnresolvedReceiveScopeSummary(String(next.fixedReceiveScopeSummary || ''))) {
    next.fixedReceiveScopeSummary = mask;
  }
  if (looksLikeUnresolvedReceiveScopeSummary(String(next.sendLogicSummary || ''))) {
    next.sendLogicSummary = mask;
  }
  return next;
}

async function loadColumnTree(systemId: number): Promise<TreeNode[]> {
  const cached = columnTreeCache.get(systemId);
  if (cached) return cached;
  const inflight = columnTreeInflight.get(systemId);
  if (inflight) return inflight;

  const task = fetchSystemColumnTree(systemId)
    .then((tree) => {
      columnTreeCache.set(systemId, tree || []);
      return tree || [];
    })
    .catch((error) => {
      columnTreeCache.delete(systemId);
      throw error;
    })
    .finally(() => {
      columnTreeInflight.delete(systemId);
    });
  columnTreeInflight.set(systemId, task);
  return task;
}

async function buildOrgNameMaps() {
  const data = await fetchMemberPickerData();
  const deptNames = new Map<string, string>();
  flattenDeptNames(data.orgTree || [], deptNames);
  return {
    members: data.members || [],
    deptNames,
  };
}

async function loadOrgNameMaps() {
  if (orgCachePromise) {
    const cached = await orgCachePromise;
    // fetchMemberPickerData 失败时会吞错返回空数组；空名册不永久缓存，下次再试
    if (cached.members.length > 0 || cached.deptNames.size > 0) return cached;
    orgCachePromise = null;
  }

  orgCachePromise = buildOrgNameMaps().catch(() => {
    orgCachePromise = null;
    return {
      members: [] as PickerMember[],
      deptNames: new Map<string, string>(),
    };
  });

  const result = await orgCachePromise;
  if (!result.members.length && !result.deptNames.size) {
    orgCachePromise = null;
  }
  return result;
}

async function resolveScenarioLabel(systemId: number, columnId: number): Promise<string> {
  const cacheKey = `${systemId}:${columnId}`;
  const cached = scenarioLabelCache.get(cacheKey);
  if (cached && sanitizeBusinessScenarioLabel(cached)) return cached;

  try {
    if (!systemsCache) {
      systemsCache = await getSystemConfigList();
    }
    const tree = await loadColumnTree(systemId);
    const systemName =
      systemsCache.find((item) => item.id === systemId)?.name?.trim() || `系统#${systemId}`;
    let columnName = findColumnNode(tree, columnId)?.name?.trim() || '';

    // 树里找不到时（聚合子节点/权限裁剪等）改走扁平栏目列表按 id 取名
    if (isWeakScenarioName(columnName)) {
      try {
        const columns = await fetchSystemColumnList(systemId);
        const hit = columns.find((item) => Number(item.id) === columnId);
        columnName = String(hit?.name || '').trim();
      } catch {
        /* 列表失败仍用兜底 */
      }
    }
    if (isWeakScenarioName(columnName)) {
      columnName = `栏目#${columnId}`;
    }

    const label = `${systemName} / ${columnName}`;
    // 只缓存成功解析出真名的结果，避免把「栏目#9」永久缓存
    if (!isWeakScenarioName(systemName) && !isWeakScenarioName(columnName)) {
      scenarioLabelCache.set(cacheKey, label);
    }
    return label;
  } catch {
    return '';
  }
}

/** 复用/详情：有 systemId+columnId 但缺文案时，按系统栏目树补齐「系统 / 表单」 */
export async function resolveBusinessScenarioLabel(
  systemId: number | null | undefined,
  columnId: number | null | undefined,
): Promise<string> {
  if (!systemId || !columnId) return '';
  return resolveScenarioLabel(systemId, columnId);
}

async function resolveItemBusinessScenarioLabel(params: {
  dto: TaskMessageDTO;
  item: CompanyPushTaskListItem;
  meta: ReturnType<typeof parseEnterpriseSendtype>['meta'];
  rawLabel: string;
}): Promise<string> {
  const systemId = params.meta?.systemId ?? readDtoSystemId(params.dto);
  const columnId = params.meta?.columnId ?? readDtoProjectId(params.dto);
  const metaSystemName = String(params.meta?.systemName || '').trim();
  const metaFormName = String(params.meta?.formName || '').trim();
  if (!isWeakScenarioName(metaSystemName) && !isWeakScenarioName(metaFormName)) {
    return `${metaSystemName} / ${metaFormName}`;
  }
  const fromDto =
    sanitizeBusinessScenarioLabel(params.item.businessScenarioLabel) ||
    sanitizeBusinessScenarioLabel(params.rawLabel);
  if (fromDto) return fromDto;
  if (systemId && columnId) return resolveScenarioLabel(systemId, columnId);
  return '';
}

async function resolveItemScenarioAndFieldLabels(params: {
  dto: TaskMessageDTO;
  item: CompanyPushTaskListItem;
  meta: ReturnType<typeof parseEnterpriseSendtype>['meta'];
  rawLabel: string;
  scope: ReceiveScopeState;
}): Promise<{
  businessScenarioLabel: string;
  businessTimeSummary: string;
  scope: ReceiveScopeState;
  contentFieldMap?: Record<string, string>;
}> {
  const systemId = params.meta?.systemId ?? readDtoSystemId(params.dto);
  const columnId = params.meta?.columnId ?? readDtoProjectId(params.dto);
  let contentFieldMap = params.item.contentFieldMap
    ? { ...params.item.contentFieldMap }
    : undefined;

  const businessScenarioLabel = await resolveItemBusinessScenarioLabel(params);

  let nextScope = params.scope;
  let businessTimeSummary = params.item.businessTimeSummary || '';
  if (!systemId || !columnId) {
    return { businessScenarioLabel, businessTimeSummary, scope: nextScope, contentFieldMap };
  }

  // 列表多数行不需要字段名册；接收人字段、日期提醒、正文 {{field_id}} 回显才拉
  const needsFieldLabels =
    Boolean(nextScope.formDesigner && nextScope.formMemberFields.length) ||
    params.item.remindType === 'form_datetime' ||
    hasUnresolvedContentFieldIds(params.item.messageContent, contentFieldMap);
  if (!needsFieldLabels) {
    return { businessScenarioLabel, businessTimeSummary, scope: nextScope, contentFieldMap };
  }

  try {
    const fields = await loadScenarioFormDisplayFields(systemId, columnId);
    const fieldLabelById = new Map(
      fields.map((field) => [field.field_id, field.label || field.field_id]),
    );
    nextScope = applyFormMemberFieldLabels(nextScope, fieldLabelById);
    businessTimeSummary =
      resolveBusinessTimeSummaryLabel({
        dto: params.dto,
        item: params.item,
        meta: params.meta,
        fieldLabelById,
      }) || businessTimeSummary;
    contentFieldMap = collectContentFieldMap(params.item.messageContent, {
      ...contentFieldMap,
      ...Object.fromEntries(fieldLabelById),
    });
  } catch {
    /* 字段名册失败时保留原摘要 */
  }

  return { businessScenarioLabel, businessTimeSummary, scope: nextScope, contentFieldMap };
}

function applyFormMemberFieldLabels(
  scope: ReceiveScopeState,
  fieldLabelById: Map<string, string>,
): ReceiveScopeState {
  if (!(scope.formDesigner && scope.formMemberFields.length)) return scope;
  return {
    ...scope,
    formMemberFields: scope.formMemberFields.map((field) => ({
      ...field,
      fieldLabel: fieldLabelById.get(field.fieldKey) || field.fieldLabel || field.fieldKey,
    })),
  };
}

function resolveOffsetModeFromDto(
  meta: ReturnType<typeof parseEnterpriseSendtype>['meta'],
  dto: TaskMessageDTO,
) {
  if (meta?.businessTimeOffsetMode) return meta.businessTimeOffsetMode;
  const compare = String(
    (dto as TaskMessageDTO & { compare?: string }).compare || '',
  ).toLowerCase();
  if (compare === 'local' || compare === 'current') return 'current' as const;
  if (compare === 'after') return 'after' as const;
  return 'before' as const;
}

function resolveBusinessTimeSummaryLabel(params: {
  dto: TaskMessageDTO;
  item: CompanyPushTaskListItem;
  meta: ReturnType<typeof parseEnterpriseSendtype>['meta'];
  fieldLabelById: Map<string, string>;
}): string {
  if (params.item.remindType !== 'form_datetime') return '';
  const datefield = String(
    (params.dto as TaskMessageDTO & { datefield?: string }).datefield ||
      params.meta?.businessTimeFieldKey ||
      '',
  ).trim();
  if (!datefield) return '';

  const dateLabel =
    params.meta?.businessTimeFieldLabel || params.fieldLabelById.get(datefield) || datefield;
  const mode = resolveOffsetModeFromDto(params.meta, params.dto);
  const value =
    typeof params.meta?.businessTimeOffsetValue === 'number'
      ? params.meta.businessTimeOffsetValue
      : Number((params.dto as TaskMessageDTO & { comparenum?: string }).comparenum) || 5;
  const unit = normalizeBusinessTimeOffsetUnit(
    params.meta?.businessTimeOffsetUnit ??
      (params.dto as TaskMessageDTO & { comparerate?: string }).comparerate ??
      'minute',
  );
  if (mode === 'current') return `${dateLabel} · 当前`;
  const modeLabel =
    BUSINESS_TIME_OFFSET_MODE_OPTIONS.find((opt) => opt.value === mode)?.label ?? '之前';
  const unitLabel =
    BUSINESS_TIME_OFFSET_UNIT_OPTIONS.find((opt) => opt.value === unit)?.label ?? '天';
  return `${dateLabel} ${modeLabel} ${value} ${unitLabel}`;
}

/**
 * 列表/详情展示补齐：人名/部门名、业务场景文案。
 * 与选人组件共用名册，避免只存 ID 时列表/详情露出数字。
 */
export async function hydrateCompanyPushTaskListItems(
  dtos: TaskMessageDTO[],
  items: CompanyPushTaskListItem[],
): Promise<CompanyPushTaskListItem[]> {
  if (!items.length) return items;

  const { members, deptNames } = await loadOrgNameMaps();

  // 先收集需要补齐场景文案的 systemId，批量预热栏目树，避免 N 行并发打爆 columns/tree
  const systemIdsNeedingTree = new Set<number>();
  for (let index = 0; index < items.length; index += 1) {
    const item = items[index];
    const dto = dtos[index];
    if (item && dto) {
      const { meta, businessScenarioLabel: rawLabel } = parseEnterpriseSendtype(dto.sendtype || '');
      const label =
        sanitizeBusinessScenarioLabel(item.businessScenarioLabel) ||
        sanitizeBusinessScenarioLabel(rawLabel);
      if (!label) {
        const systemId = meta?.systemId ?? readDtoSystemId(dto);
        if (systemId) systemIdsNeedingTree.add(systemId);
      }
    }
  }
  if (systemIdsNeedingTree.size) {
    if (!systemsCache) {
      try {
        systemsCache = await getSystemConfigList();
      } catch {
        systemsCache = [];
      }
    }
    await Promise.all(
      [...systemIdsNeedingTree].map((systemId) => loadColumnTree(systemId).catch(() => [])),
    );
  }

  return Promise.all(
    items.map(async (item, index) => {
      const dto = dtos[index];
      if (!dto) return item;

      const { meta, businessScenarioLabel: rawLabel } = parseEnterpriseSendtype(dto.sendtype || '');
      const scope = hydrateReceiveScopeNames(dtoToReceiveScope(dto, meta), members, deptNames);
      const filterConditions = hydrateFilterConditionNames(
        item.filterConditions ?? [],
        members,
        deptNames,
      );
      const resolved = await resolveItemScenarioAndFieldLabels({
        dto,
        item,
        meta,
        rawLabel,
        scope,
      });

      return {
        ...item,
        businessScenarioLabel: resolved.businessScenarioLabel,
        businessTimeSummary: resolved.businessTimeSummary,
        contentFieldMap: resolved.contentFieldMap,
        receiveScopeSummary: resolveReceiveScopeSummary(resolved.scope),
        fixedReceiveScopeSummary: resolveFixedReceiveScopeSummary(resolved.scope),
        dynamicReceiveScopeSummary: resolveDynamicReceiveScopeSummary(resolved.scope),
        filterConditions,
        filterConditionsSummary: buildFilterConditionsSummary(filterConditions),
        sendLogicSummary: buildSendLogicSummary(resolved.scope, filterConditions),
      };
    }),
  );
}

export async function hydrateCompanyPushTaskListItem(
  dto: TaskMessageDTO,
  item: CompanyPushTaskListItem,
): Promise<CompanyPushTaskListItem> {
  const [hydrated] = await hydrateCompanyPushTaskListItems([dto], [item]);
  return hydrated ?? item;
}
