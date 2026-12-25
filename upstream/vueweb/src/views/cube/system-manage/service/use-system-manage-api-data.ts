import { type Ref, ref, watch } from 'vue';
import {
  type QueryFormInstancesItem,
  deleteFormInstance,
  getFormDefinitionSchema,
  getFormInstanceDetail,
  getSubformLinePage,
  queryFormInstances,
  saveFormInstance,
  tryNormalizeFormsScopePair,
  updateFormInstance,
} from '@/service/api/form-designer';
import type { TreeNode } from '@/service/api/system-column';
import {
  type FormPublishEffectiveAccessDto,
  fetchFormPublishEffectiveAccess,
} from '@/service/api/form-publish';
import { extractSystemAppErrorMessage, isSystemAppAuthError } from '@/service/api/system-app';
import { fetchVisibleSystemColumnTree } from '@/service/api/system-column';
import type { FormSchema } from '@/views/form-designer/types/schema';
import { defaultFormSchema } from '@/views/form-designer/types/schema';
import { lockCounterFields } from '@/views/docgen/counter-fields';
import { ROW_MONGO_INSTANCE_ID, mapInstanceItemToRow } from '../runtime/instance';
import type { DynamicTableColumn, DynamicTableRow, FdEntry, RuntimeMode } from '../types';
import type { InstanceQueryParams } from './instance-query-params';
import { hasPublishEffectiveAccess, isRuntimeLeafKind } from './resolve-effective-access';
import { resolveRuntimeMode } from './resolve-runtime-mode';

function schemaToFdEntry(input: {
  formId: string;
  systemId: number;
  schema: FormSchema;
  title?: string | null;
}): FdEntry {
  return {
    formId: input.formId,
    parentId: String(input.systemId),
    title: input.title || input.schema.formSchema?.title || '未命名表单',
    schema: {
      formSchema: input.schema.formSchema,
      fieldSchema: input.schema.fieldSchema as FdEntry['schema']['fieldSchema'],
    },
  };
}

function buildSubformKeyMap(fd: FdEntry | null): Map<string, string> {
  const map = new Map<string, string>();
  if (!fd?.schema?.fieldSchema) return map;
  for (const item of fd.schema.fieldSchema) {
    if (item.type === 'subform') {
      const code = String(item.code || item.id || '');
      if (code) map.set(String(item.id), code);
    }
  }
  return map;
}

function findTreeNodeById(nodes: TreeNode[], id: string): TreeNode | null {
  for (const n of nodes) {
    if (n.id === id) return n;
    if (n.children?.length) {
      const found = findTreeNodeById(n.children, id);
      if (found) return found;
    }
  }
  return null;
}

function resolveFormColumnId(node: TreeNode): number | null {
  const columnId = node.column_id ?? Number(node.id);
  if (!Number.isFinite(columnId) || columnId <= 0) return null;
  return columnId;
}

async function fetchEffectiveAccessSafe(
  systemId: number,
  columnId: number,
): Promise<FormPublishEffectiveAccessDto | null> {
  return fetchFormPublishEffectiveAccess(systemId, columnId).catch((error) => {
    if (isSystemAppAuthError(error)) throw error;
    return null;
  });
}

export function useSystemManageApiData(options: {
  systemId: Ref<number | null>;
  selectedNodeId: Ref<string>;
}) {
  const treeData = ref<TreeNode[]>([]);
  const treeLoading = ref(false);
  const currentFd = ref<FdEntry | null>(null);
  const currentDefinitionId = ref<number | null>(null);
  const currentSystemId = ref<number | null>(null);
  const currentColumnId = ref<number | null>(null);
  const formContextLoading = ref(false);
  const listLoading = ref(false);
  const serverListTotal = ref(0);
  /** 各状态条数，视图页签用；键是状态值，缺的状态按 0 条算 */
  const serverStatusCounts = ref<Record<string, number>>({});
  const apiMode = ref(false);
  const runtimeMode = ref<RuntimeMode>('data-manage');
  const effectiveAccess = ref<FormPublishEffectiveAccessDto | null>(null);
  /** 当前栏目发布权限校验是否已完成（含 aggregate/dashboard） */
  const publishAccessResolved = ref(false);
  const publishAccessDenied = ref(false);

  function clearLeafContext(scope?: { systemId?: number | null; columnId?: number | null }) {
    currentFd.value = null;
    currentDefinitionId.value = null;
    currentSystemId.value = scope?.systemId ?? null;
    currentColumnId.value = scope?.columnId ?? null;
    apiMode.value = false;
    runtimeMode.value = 'data-manage';
    effectiveAccess.value = null;
    publishAccessResolved.value = false;
    publishAccessDenied.value = false;
  }

  function clearFormContext(scope?: { systemId?: number | null; columnId?: number | null }) {
    clearLeafContext(scope);
  }

  function applyEffectiveAccess(access: FormPublishEffectiveAccessDto | null) {
    effectiveAccess.value = access;
    runtimeMode.value = resolveRuntimeMode(access?.data_scope);
    publishAccessDenied.value = !hasPublishEffectiveAccess(access);
    publishAccessResolved.value = true;
  }

  function handleFormContextError(error: unknown): void {
    clearFormContext();
    if (isSystemAppAuthError(error)) throw error;
    const err = error as { response?: { status?: number } };
    if (err?.response?.status === 404) return;
    throw new Error(extractSystemAppErrorMessage(error));
  }

  async function loadColumnTree(appId: number) {
    treeLoading.value = true;
    try {
      treeData.value = await fetchVisibleSystemColumnTree(appId);
    } catch (error) {
      treeData.value = [];
      if (isSystemAppAuthError(error)) throw error;
      throw new Error(extractSystemAppErrorMessage(error));
    } finally {
      treeLoading.value = false;
    }
  }

  async function loadPageAccessContext(systemId: number, node: TreeNode) {
    const columnId = resolveFormColumnId(node);
    if (!columnId) {
      clearLeafContext();
      return;
    }

    formContextLoading.value = true;
    publishAccessResolved.value = false;
    publishAccessDenied.value = false;
    try {
      currentSystemId.value = systemId;
      currentColumnId.value = columnId;
      currentFd.value = null;
      currentDefinitionId.value = null;
      apiMode.value = false;

      const access = await fetchEffectiveAccessSafe(systemId, columnId);
      applyEffectiveAccess(access);
    } catch (error) {
      if (isSystemAppAuthError(error)) throw error;
      clearLeafContext({ systemId, columnId });
      publishAccessDenied.value = true;
      publishAccessResolved.value = true;
    } finally {
      formContextLoading.value = false;
    }
  }

  async function loadFormContext(systemId: number, node: TreeNode) {
    const columnId = resolveFormColumnId(node);
    if (!columnId) {
      clearLeafContext();
      return;
    }

    formContextLoading.value = true;
    publishAccessResolved.value = false;
    publishAccessDenied.value = false;
    try {
      const scope = tryNormalizeFormsScopePair(systemId, columnId);
      if (!scope) {
        clearLeafContext({ systemId });
        return;
      }

      const [res, access] = await Promise.all([
        getFormDefinitionSchema(scope),
        fetchEffectiveAccessSafe(systemId, columnId),
      ]);
      const definitionId = res.definition?.id;
      if (!definitionId || definitionId <= 0) {
        currentSystemId.value = systemId;
        currentColumnId.value = columnId;
        currentFd.value = null;
        currentDefinitionId.value = null;
        apiMode.value = false;
        effectiveAccess.value = null;
        publishAccessDenied.value = false;
        publishAccessResolved.value = true;
        return;
      }

      currentDefinitionId.value = definitionId;
      currentSystemId.value = res.definition?.system_id ?? systemId;
      currentColumnId.value = res.definition?.column_id ?? columnId;

      const saved = (res.schema || defaultFormSchema) as FormSchema;
      const counterFields = (res as { counter_fields?: unknown }).counter_fields;
      const schema: FormSchema = { ...saved, fieldSchema: lockCounterFields(saved.fieldSchema ?? [], counterFields) };
      const columnName = node.name?.trim();
      currentFd.value = schemaToFdEntry({
        formId: node.id,
        systemId,
        schema,
        title: columnName || res.definition?.title,
      });
      apiMode.value = true;
      applyEffectiveAccess(access);
    } catch (error) {
      handleFormContextError(error);
    } finally {
      formContextLoading.value = false;
    }
  }

  async function loadRuntimeLeafContext(systemId: number, node: TreeNode) {
    if (node.kind === 'form') {
      await loadFormContext(systemId, node);
      return;
    }
    if (node.kind === 'aggregate' || node.kind === 'dashboard' || node.kind === 'custom_page') {
      await loadPageAccessContext(systemId, node);
    }
  }

  function formsScopeParams() {
    const system_id = currentSystemId.value;
    const column_id = currentColumnId.value;
    if (!system_id || system_id <= 0 || !column_id || column_id <= 0) {
      throw new Error('缺少 system_id 或 column_id，请从 Cube 侧栏进入系统并选中表单栏目');
    }
    return { system_id, column_id };
  }

  /**
   * 取当页列表数据。
   *
   * 走 queryFormInstances 而不是 getFormInstancePage：筛选、关键词、视图页签与排序都要在
   * 服务端完成，否则它们只对当页成立、且与「共 N 条」对不上。query 参数由
   * buildInstanceQueryParams 从列表的筛选状态翻译而来。
   */
  async function fetchInstanceRows(params: {
    page: number;
    perPage: number;
    columns: DynamicTableColumn[];
    query?: InstanceQueryParams;
  }): Promise<DynamicTableRow[]> {
    const definitionId = currentDefinitionId.value;
    if (!definitionId) return [];

    listLoading.value = true;
    try {
      const res = await queryFormInstances({
        ...formsScopeParams(),
        definition_id: definitionId,
        page: params.page,
        per_page: params.perPage,
        // 子表列展示的是行数，不需要行内容，所以只要计数不声明 subform_specs
        with_subform_counts: true,
        with_status_counts: true,
        ...(params.query ?? {}),
      });
      serverListTotal.value = res.pagination?.total ?? res.items.length;
      serverStatusCounts.value = res.status_counts ?? {};
      const subformMap = buildSubformKeyMap(currentFd.value);
      return res.items.map((item: QueryFormInstancesItem) =>
        mapInstanceItemToRow(item, params.columns, subformMap),
      );
    } finally {
      listLoading.value = false;
    }
  }

  async function loadInstanceDetail(mongoInstanceId: string) {
    const definitionId = currentDefinitionId.value;
    if (!definitionId) throw new Error('缺少表单定义');
    return getFormInstanceDetail({
      ...formsScopeParams(),
      definition_id: definitionId,
      mongo_instance_id: mongoInstanceId,
    });
  }

  async function createInstance(payload: {
    submit_mode: 'draft' | 'submit';
    root_values: Record<string, unknown>;
    subform_values?: Record<string, Array<Record<string, unknown>>>;
  }) {
    const definitionId = currentDefinitionId.value;
    if (!definitionId) throw new Error('请先在设计器中保存表单定义');
    return saveFormInstance({
      ...formsScopeParams(),
      definition_id: definitionId,
      submit_mode: payload.submit_mode,
      root_values: payload.root_values,
      subform_values: payload.subform_values,
    });
  }

  async function patchInstance(payload: {
    mongo_instance_id: string;
    submit_mode?: 'draft' | 'submit';
    root_values: Record<string, unknown>;
    subform_values?: Record<string, Array<Record<string, unknown>>>;
    expected_updated_at?: string | null;
  }) {
    const definitionId = currentDefinitionId.value;
    if (!definitionId) throw new Error('缺少表单定义');
    return updateFormInstance({
      ...formsScopeParams(),
      definition_id: definitionId,
      mongo_instance_id: payload.mongo_instance_id,
      submit_mode: payload.submit_mode,
      root_values: payload.root_values,
      subform_values: payload.subform_values,
      expected_updated_at: payload.expected_updated_at,
    });
  }

  async function removeInstance(mongoInstanceId: string) {
    const definitionId = currentDefinitionId.value;
    if (!definitionId) throw new Error('缺少表单定义');
    return deleteFormInstance({
      ...formsScopeParams(),
      definition_id: definitionId,
      mongo_instance_id: mongoInstanceId,
    });
  }

  function getRowMongoId(row: DynamicTableRow): string | null {
    const raw = row[ROW_MONGO_INSTANCE_ID];
    return raw !== undefined && raw !== null && String(raw).trim() ? String(raw) : null;
  }

  async function loadSubformLines(
    mongoInstanceId: string,
    subformFieldId: string,
    paging: { page?: number; perPage?: number } = {},
  ) {
    const definitionId = currentDefinitionId.value;
    if (!definitionId) throw new Error('缺少表单定义');
    return getSubformLinePage({
      ...formsScopeParams(),
      definition_id: definitionId,
      mongo_instance_id: mongoInstanceId,
      subform_field_id: subformFieldId,
      page: paging.page ?? 1,
      per_page: paging.perPage ?? 500,
    });
  }

  watch(
    () => options.systemId.value,
    async (appId) => {
      treeData.value = [];
      currentFd.value = null;
      currentDefinitionId.value = null;
      currentSystemId.value = null;
      currentColumnId.value = null;
      apiMode.value = false;
      runtimeMode.value = 'data-manage';
      effectiveAccess.value = null;
      publishAccessResolved.value = false;
      publishAccessDenied.value = false;
      if (!appId || appId <= 0) return;
      await loadColumnTree(appId);
    },
    { immediate: true },
  );

  watch(
    () => [options.systemId.value, options.selectedNodeId.value, treeData.value] as const,
    async ([systemId, nodeId, nodes]) => {
      const node = nodeId ? findTreeNodeById(nodes, nodeId) : null;
      if (!systemId || !node || !isRuntimeLeafKind(node.kind)) {
        if (!node || !isRuntimeLeafKind(node.kind)) {
          clearLeafContext();
        }
        return;
      }
      await loadRuntimeLeafContext(systemId, node);
    },
    { immediate: true, deep: true },
  );

  return {
    treeData,
    treeLoading,
    currentFd,
    currentDefinitionId,
    currentSystemId,
    currentColumnId,
    formContextLoading,
    listLoading,
    serverListTotal,
    serverStatusCounts,
    apiMode,
    runtimeMode,
    effectiveAccess,
    publishAccessResolved,
    publishAccessDenied,
    fetchInstanceRows,
    loadInstanceDetail,
    createInstance,
    patchInstance,
    removeInstance,
    getRowMongoId,
    loadSubformLines,
  };
}
