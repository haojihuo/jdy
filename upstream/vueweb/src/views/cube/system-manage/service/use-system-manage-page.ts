import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { storeToRefs } from 'pinia';
import { ElMessage } from 'element-plus';
import { extractSystemAppErrorMessage, isSystemAppAuthError } from '@/service/api/system-app';
import { jdy2ShowRuleViolations } from '@/views/form-designer/jdy2-rules/violation-store'; // jdy2-z2: rule violations import
import {
  describeApprovalStartResult,
  fetchApprovalStatesByForms,
  fetchMyInitiatedInstances,
  rememberApprovalSystemId,
} from '@/service/api/approval-runtime';
import { formatPlatformUserName, loadPlatformUserNameMap } from '@/service/api/org-user-names';
import { fetchApprovalFlowVersions } from '@/service/api/approval-flow';
import { isFlowFormNode } from '@/service/api/system-column';
import { useSystemConfigListStore } from '@/store/modules/system-config-list';
import { confirmDelete } from '@/hooks/common/confirm-delete';
import { showBatchDeleteResult, showCounterWarnings, showSaveError } from '@/views/docgen/counter-errors';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import type { RuntimeScope } from '@/views/form-designer/modules/runtime/context';
import type { RuntimeValidateResult } from '@/views/form-designer/modules/runtime/utils/validate-runtime';
import { hasRuntimeWritableField } from '@/views/form-designer/modules/runtime/utils/runtime-node';
import {
  clearHiddenFieldValues,
  collectRelationHiddenFieldIds,
} from '@/views/form-designer/utils/relation-attribute-utils';
import { formatChoiceDisplayText } from '@/views/form-designer/modules/runtime/utils/choice-value';
import { inflateFields } from '@/views/form-designer/utils/schema-state';
import { hasConfiguredFieldDefault } from '@/views/form-designer/utils/default-value-utils';
import { cubeModelToRuntimeModel, runtimeModelToCubeModel } from '../runtime/form-runtime-adapter';
import {
  buildInstanceCreatePayloadFromSchema,
  buildInstanceEditPayloadFromSchema,
  mapDetailToDialogModel,
} from '../runtime/instance';
import {
  type ApprovalListCells,
  EMPTY_APPROVAL_LIST_CELLS,
  buildApprovalListCells,
  keepLatestHeldForms,
} from '../runtime/approval-list-cells';
import {
  buildEmptyRowDialogModelFromSchema,
  buildRowDialogModelFromTableRowSchema,
  formatDialogValueForTable as formatDialogValueForTableCell,
} from '../runtime/dialog-values';
import {
  getPersistableCubeFieldNodesFromSchema,
  hasVisibleCubeFields,
} from '../runtime/field-schema-walker';
import { buildTableRowRuntimeModel } from '../runtime/list-field-preview';
import { applyMockTableRowValues } from '../runtime/mock-persist';
import { resolveDraftRowSummary, resolveDraftRowTitle } from '../runtime/draft-display';
import type {
  AdvancedSearchFieldMeta,
  ColumnSettingItem,
  CubePersistedFileItem,
  DynamicTableColumn,
  DynamicTableRow,
  FdEntry,
  FdFieldSchemaItem,
  SelectedFdFieldItem,
  TreeNode,
} from '../types';
import {
  type NumberDisplaySettings,
  formatNumberDisplayText,
  percentDisplayContains,
  readNumberDisplaySettings,
} from './advanced-number-search';
import { buildInstanceQueryParams } from './instance-query-params';
import { useSystemManageApiData } from './use-system-manage-api-data';
import { isRuntimeLeafKind } from './resolve-effective-access';

export function useSystemManagePage() {
  type DynamicTableViewKey = 'all' | 'submitted' | 'draft';
  type DynamicTableRowStatus = 'submitted' | 'draft';

  const ROW_STATUS_KEY = '__rowStatus';

  /** 与 property-registry 别名、旧数据一致，保证弹框能命中 `field.type === 'rich_text'` */
  function normalizeCubeFieldType(type: unknown): string {
    const s = String(type ?? '').trim();
    if (!s) return '';
    const key = s.toLowerCase().replace(/-/g, '_');
    if (key === 'richtext' || key === 'rich_text') return 'rich_text';
    return s;
  }

  const route = useRoute();
  const router = useRouter();
  const systemListStore = useSystemConfigListStore();
  const { accessibleItems: systems } = storeToRefs(systemListStore);

  const systemId = computed(() => {
    const raw = route.query.systemId;
    if (raw === null || raw === undefined || raw === '') return null;
    const n = Number(raw);
    return Number.isFinite(n) ? n : null;
  });

  watch(
    systemId,
    (sid) => {
      if (sid && sid > 0) rememberApprovalSystemId(sid);
    },
    { immediate: true },
  );

  const currentSystem = computed(() => {
    if (systemId.value === null) return null;
    return systems.value.find((s) => s.id === systemId.value) ?? null;
  });

  const selectedNodeId = ref('');
  const hasSystemId = computed(() => systemId.value !== null);

  const apiData = useSystemManageApiData({
    systemId,
    selectedNodeId,
  });

  const {
    treeData,
    treeLoading,
    currentFd,
    currentSystemId,
    currentColumnId,
    formContextLoading,
    listLoading,
    serverListTotal,
    serverStatusCounts,
    apiMode,
    runtimeMode,
    effectiveAccess,
    publishAccessDenied,
    fetchInstanceRows,
    loadInstanceDetail,
    createInstance,
    patchInstance,
    removeInstance,
    getRowMongoId,
    loadSubformLines,
  } = apiData;

  const selectedNode = computed(() => {
    if (!selectedNodeId.value || !treeData.value.length) return null;
    return findNodeById(treeData.value, selectedNodeId.value);
  });

  const isRuntimeLeafSelected = computed(() => isRuntimeLeafKind(selectedNode.value?.kind));

  const showColumnAccessDenied = computed(
    () => isRuntimeLeafSelected.value && publishAccessDenied.value,
  );

  const canCreateByPublish = computed(() => effectiveAccess.value?.can_create === true);
  const canReadByPublish = computed(() => effectiveAccess.value?.can_read === true);
  const canMutateByPublish = computed(() => effectiveAccess.value?.can_mutate === true);

  const selectedFd = computed<FdEntry | null>(() => currentFd.value);

  /** 当前栏目是否为流程表单：它的数据提交后归审批流管，不能在列表里直接改 */
  const isFlowFormColumn = computed(() =>
    selectedNode.value ? isFlowFormNode(selectedNode.value) : false,
  );

  /** 当前栏目列表是否已完成至少一次加载（用于首屏遮罩，翻页刷新不再隐藏整页） */
  const listLoadedOnce = ref(false);

  const pageContentLoading = computed(() => {
    if (formContextLoading.value) return true;
    if (selectedNode.value?.kind !== 'form' || !selectedFd.value) return false;
    return listLoading.value || !listLoadedOnce.value;
  });

  /** 栏目展示名：以栏目树 API（system_columns.name）为准，避免与 definition/schema 标题不一致 */
  const activeColumnName = computed(() => {
    const fromNode = selectedNode.value?.name?.trim();
    if (fromNode) return fromNode;
    const fromFd = selectedFd.value?.title?.trim();
    if (fromFd) return fromFd;
    return '';
  });

  const displayTitle = computed(() => {
    const raw = route.query.tabTitle;
    if (raw !== null && raw !== undefined && String(raw) !== '') {
      try {
        return decodeURIComponent(String(raw));
      } catch {
        return String(raw);
      }
    }
    return currentSystem.value?.name ?? '系统管理';
  });

  function findNodeById(nodes: TreeNode[], id: string): TreeNode | null {
    for (const n of nodes) {
      if (n.id === id) return n;
      if (n.children?.length) {
        const f = findNodeById(n.children, id);
        if (f) return f;
      }
    }
    return null;
  }

  function firstFormNode(nodes: TreeNode[]): TreeNode | null {
    for (const n of nodes) {
      if (n.kind === 'form') return n;
      if (n.children?.length) {
        const f = firstFormNode(n.children);
        if (f) return f;
      }
    }
    return null;
  }

  function handleApiAuthError(error: unknown): boolean {
    if (!isSystemAppAuthError(error)) return false;
    ElMessage.warning('登录已失效，请重新登录');
    router.push({ name: 'login' }).catch(() => undefined);
    return true;
  }

  async function waitForUiPaint(): Promise<void> {
    await nextTick();
    await new Promise<void>((resolve) => {
      requestAnimationFrame(() => requestAnimationFrame(() => resolve()));
    });
  }

  function isBlankParentId(pid: unknown): boolean {
    return pid === null || pid === undefined || String(pid).trim() === '';
  }

  function schemaItemToSelectedFdFieldItem(item: FdFieldSchemaItem): SelectedFdFieldItem {
    const ft = normalizeCubeFieldType(item.type);
    const ss = item.specialSettings || {};
    const enableOptionColor =
      ft === 'radio' || ft === 'checkbox' || ft === 'select' || ft === 'multi_select'
        ? ss.enableOptionColor === true
        : undefined;
    return {
      id: item.id,
      label: item.label,
      type: ft,
      name: item.code,
      placeholder: item.placeholder || item.specialSettings?.placeholder || '',
      rows: item.specialSettings?.rows,
      ...(item.subformWidth !== undefined ? { subformWidth: item.subformWidth } : {}),
      ...(enableOptionColor !== undefined ? { enableOptionColor } : {}),
      options: (item.specialSettings?.options || []).map((opt, index) => {
        const base = {
          label: String(opt.label || `选项${index + 1}`),
          value: String(opt.value || opt.label || `option_${index + 1}`),
        };
        const c = opt.color;
        if (typeof c === 'string' && c.trim()) {
          return { ...base, color: c.trim() };
        }
        return base;
      }),
    };
  }

  /** 弹框主列表与表格列：仅顶层字段，排除 tabs/subform 下的子字段 */
  const selectedFdRows = computed<SelectedFdFieldItem[]>(() => {
    if (!selectedFd.value) return [];
    const schema = selectedFd.value.schema;
    if (Array.isArray(schema.fieldSchema) && schema.fieldSchema.length) {
      return schema.fieldSchema
        .filter((item) => isBlankParentId(item.parentId))
        .map((item) => schemaItemToSelectedFdFieldItem(item));
    }
    return (schema.widgetList || []).map((item) => ({
      id: item.id,
      label: item.label,
      type: normalizeCubeFieldType(item.type),
      name: item.name,
      placeholder: item.placeholder || '',
      rows: undefined,
      options: [],
    }));
  });

  const tablePage = ref(1);
  const tablePageSize = ref(15);
  /**
   * 列排序状态。放在这里而不是表格组件里：apiMode 下排序要下推给服务端，取数时得读到它。
   * 与 Element Plus 的 sort-change 载荷同形，表头状态可直接回填。
   */
  const tableSortProp = ref('');
  const tableSortOrder = ref<'ascending' | 'descending' | null>(null);
  const selectedRowIds = ref<number[]>([]);
  const batchPrintVisible = ref(false);
  const dynamicTableData = ref<DynamicTableRow[]>([]);
  const activeTableView = ref<DynamicTableViewKey>('all');
  const rowDialogVisible = ref(false);
  const rowDialogLoading = ref(false);
  const rowDialogPersisting = ref(false);
  const rowDialogMode = ref<'create' | 'edit' | 'view'>('create');
  /** 弹窗当前打开的是否为草稿行；新增时为 false */
  const rowDialogIsDraft = ref(false);
  /** 正在编辑的这张是不是已经提交；拿不到状态时为 false */
  const rowDialogIsSubmitted = ref(false);
  const rowDialogModel = ref<Record<string, any>>({});
  /** view 模式 FormRuntime 专用 model（field.id 键）；不影响 rowDialogModel / submit */
  const runtimeDialogModel = ref<Record<string, unknown>>({});
  /** 记录详情转换完成后再挂载表单，避免空模型提前初始化并覆盖回显。 */
  const runtimeDialogModelReady = ref(false);
  const editingRowId = ref<number | null>(null);
  const editingMongoInstanceId = ref<string | null>(null);
  /** 打开编辑时读到的版本；保存时回传给服务端，别处已保存过则拒绝覆盖 */
  const editingInstanceUpdatedAt = ref<string | null>(null);
  const searchExpanded = ref(false);
  const searchDraft = ref<Record<string, string>>({});
  const searchApplied = ref<Record<string, string>>({});
  const searchKeywordDraft = ref('');
  const searchKeywordApplied = ref('');
  const columnSettingOpen = ref(false);
  const appliedColumnSettingItems = ref<ColumnSettingItem[]>([]);
  const draftColumnSettingItems = ref<ColumnSettingItem[]>([]);
  const showTableBorder = ref(true);
  const draftShowTableBorder = ref(true);
  /** 已应用的高级搜索条件（驱动列表过滤） */
  const advancedSearchModel = ref<Record<string, unknown>>({});
  /** 高级搜索 Popover 内编辑草稿 */
  const advancedSearchDraft = ref<Record<string, unknown>>({});

  /** 列表表头不展示的字段类型 */
  const TABLE_COLUMN_EXCLUDED_TYPES = new Set<string>(['divider']);

  const ADVANCED_SEARCH_TYPE_SET = new Set<string>([
    'input_text',
    'textarea',
    'number',
    'date_time',
    'date_range',
    'radio',
    'checkbox',
    'select',
    'multi_select',
    'member_picker',
    'member_multi',
    'department_picker',
    'department_multi',
    'select_data',
    'data_select',
    'serial_number',
  ]);

  /** 列表列：顶层可展示字段全部参与（不再截断为 8 列，避免表头与表单字段顺序脱节） */
  const dynamicTableColumns = computed<DynamicTableColumn[]>(() =>
    selectedFdRows.value
      .filter((item) => !TABLE_COLUMN_EXCLUDED_TYPES.has(normalizeCubeFieldType(item.type)))
      .map((item) => ({
        key: item.name || item.id,
        label: item.label || item.name || '未命名字段',
        type: item.type,
        ...(item.enableOptionColor === true ? { enableOptionColor: true as const } : {}),
        ...(item.options?.length ? { options: item.options } : {}),
      })),
  );

  const shownColumns = computed(() => {
    const items = columnSettingOpen.value
      ? draftColumnSettingItems.value
      : appliedColumnSettingItems.value;
    return items.filter((item) => item.checked);
  });

  const shownColumnOrderKey = computed(() => shownColumns.value.map((item) => item.key).join('|'));
  const searchColumns = computed(() => dynamicTableColumns.value);

  function resolveAdvancedSearchControlParts(
    ft: string,
    dateFormat: string,
  ): Pick<AdvancedSearchFieldMeta, 'control' | 'dateRangePickerType'> {
    const hasTimeToken = /(HH|hh|mm|ss)/.test(dateFormat);
    if (
      ft === 'input_text' ||
      ft === 'textarea' ||
      ft === 'number' ||
      ft === 'member_picker' ||
      ft === 'member_multi' ||
      ft === 'department_picker' ||
      ft === 'department_multi' ||
      ft === 'select_data' ||
      ft === 'data_select' ||
      ft === 'serial_number'
    ) {
      return { control: 'input' };
    }
    if (ft === 'date_time') {
      return { control: hasTimeToken ? 'datetime' : 'date' };
    }
    if (ft === 'date_range') {
      return {
        control: 'daterange',
        dateRangePickerType: hasTimeToken ? 'datetimerange' : 'daterange',
      };
    }
    if (ft === 'radio' || ft === 'select') {
      return { control: 'select' };
    }
    return { control: 'multiselect' };
  }

  function mapFieldSchemaItemToAdvancedMeta(
    item: FdFieldSchemaItem,
  ): AdvancedSearchFieldMeta | null {
    if (!isBlankParentId(item.parentId)) return null;
    const raw = item as unknown as Record<string, unknown>;
    const ft = normalizeCubeFieldType(item.type);
    const { visible } = resolveFieldFlags(raw);
    if (!visible || !ADVANCED_SEARCH_TYPE_SET.has(ft)) return null;
    const key = String(item.code || item.id || '');
    if (!key) return null;

    const ss = (item.specialSettings || {}) as Record<string, unknown>;
    const rawOptsFromSs = Array.isArray(ss.options) ? ss.options : [];
    const rawOptsFromField = Array.isArray(raw.options) ? raw.options : [];
    const rawOpts = rawOptsFromSs.length ? rawOptsFromSs : rawOptsFromField;
    const options = (rawOpts as Array<{ label?: string; value?: string }>).map((opt, index) => ({
      label: String(opt.label || `选项${index + 1}`),
      value: String(opt.value || opt.label || `option_${index + 1}`),
    }));
    const dateFormat =
      typeof ss.format === 'string' && ss.format.trim() ? ss.format.trim() : 'YYYY-MM-DD';
    const dateValueFormat = dateFormat;
    const controlParts = resolveAdvancedSearchControlParts(ft, dateFormat);
    const numberDisplay = ft === 'number' ? readNumberDisplaySettings(ss) : undefined;

    return {
      key,
      schemaFieldId: item.id,
      label: String(item.label || key),
      type: ft,
      control: controlParts.control,
      options,
      dateFormat,
      dateValueFormat,
      ...(controlParts.dateRangePickerType !== undefined
        ? { dateRangePickerType: controlParts.dateRangePickerType }
        : {}),
      ...(numberDisplay
        ? {
            numberDisplay: {
              formatType: numberDisplay.formatType,
              decimalEnabled: numberDisplay.decimalEnabled,
              precision: numberDisplay.precision,
            },
          }
        : {}),
    };
  }

  /** 顶层可搜索字段（来自 fieldSchema，与表格行 key 规则一致：code || id） */
  const advancedSearchFields = computed<AdvancedSearchFieldMeta[]>(() => {
    const list = selectedFd.value?.schema?.fieldSchema;
    if (!Array.isArray(list) || !list.length) return [];
    return list
      .map((item) => mapFieldSchemaItemToAdvancedMeta(item as FdFieldSchemaItem))
      .filter((meta): meta is AdvancedSearchFieldMeta => meta !== null);
  });

  function isEmptyAdvancedSearchCondition(value: unknown): boolean {
    if (value === null || value === undefined) return true;
    if (Array.isArray(value)) {
      if (!value.length) return true;
      if (
        value.length === 2 &&
        String(value[0] ?? '').trim() === '' &&
        String(value[1] ?? '').trim() === ''
      ) {
        return true;
      }
      return value.every((v) => v === '' || v === null || v === undefined);
    }
    if (typeof value === 'string') return value.trim() === '';
    if (typeof value === 'number') return false;
    return false;
  }

  const advancedSearchActiveCount = computed(() => {
    const model = advancedSearchModel.value;
    let n = 0;
    for (const f of advancedSearchFields.value) {
      if (!isEmptyAdvancedSearchCondition(model[f.key])) n += 1;
    }
    return n;
  });

  function getRowStatus(row: DynamicTableRow): DynamicTableRowStatus {
    return row[ROW_STATUS_KEY] === 'draft' ? 'draft' : 'submitted';
  }

  /**
   * 该行能否删除。
   *
   * 流程表单的已提交数据只有超级管理员能删：审批走到一半标的物被删掉，
   * 审批人手上的待办就成了空指向。草稿还没进流程，仍按栏目发布配置的常规权限删除。
   */
  function canDeleteRow(row: DynamicTableRow): boolean {
    if (!canMutateByPublish.value) return false;
    if (!isFlowFormColumn.value) return true;
    if (getRowStatus(row) === 'draft') return true;
    return effectiveAccess.value?.is_super_admin === true;
  }

  /** 球回到发起人手上的两种情形：被审批人退回、以及他自己撤回过 */
  type InitiatorHeldStatus = 'returned' | 'revoked';

  /**
   * 当前用户手上还能改的流程表单实例 id → 它是怎么回到他手上的。
   *
   * 列表接口不带审批状态，与其让 forms-service 每次查列表都去 workflow 兜一圈，
   * 不如按当前用户捞一次：这两类单的量都很小，且这里只决定按钮显不显示，
   * 真正的放行判定在 forms-service 的编辑守卫里。
   */
  const initiatorHeldInstances = ref<Map<string, InitiatorHeldStatus>>(new Map());

  async function reloadInitiatorHeldInstances(): Promise<void> {
    if (!isFlowFormColumn.value) {
      initiatorHeldInstances.value = new Map();
      return;
    }
    const sid = Number(currentSystemId.value || 0);
    if (!sid) {
      initiatorHeldInstances.value = new Map();
      return;
    }
    try {
      const groups = await Promise.all(
        (['returned', 'revoked'] as const).map(async (status) => {
          const list = await fetchMyInitiatedInstances({ systemId: sid, status });
          return list.map((i) => [String(i.form_instance_id), status] as const);
        }),
      );
      const held = new Map<string, InitiatorHeldStatus>(groups.flat());
      // 撤回后重新提交会另起实例，旧实例仍是 revoked；要以每张表单最新的那条为准
      const formIds = [...held.keys()];
      const chunks: string[][] = [];
      for (let i = 0; i < formIds.length; i += 100) chunks.push(formIds.slice(i, i + 100));
      const latest = (
        await Promise.all(
          chunks.map((ids) => fetchApprovalStatesByForms({ systemId: sid, formInstanceIds: ids })),
        )
      ).flat();
      initiatorHeldInstances.value = keepLatestHeldForms(held, latest);
    } catch {
      // 查不到就按不可编辑处理，后端仍会拦住越权修改
      initiatorHeldInstances.value = new Map();
    }
  }

  /** 当前页各行的审批进度，按表单实例 id 索引；只在流程表单栏目里有内容 */
  const approvalCellsByForm = ref<Map<string, ApprovalListCells>>(new Map());
  /** 翻页快于接口返回时，丢弃上一页迟到的结果 */
  let approvalCellsRequestSeq = 0;

  /**
   * 按当前页的行去取审批进度。
   *
   * 不和列表请求绑在一起等：三列是补充信息，取不到也不该拖住整张表。
   */
  async function reloadApprovalCells(rows: DynamicTableRow[]): Promise<void> {
    approvalCellsRequestSeq += 1;
    const seq = approvalCellsRequestSeq;
    const sid = Number(currentSystemId.value || 0);
    const formIds = isFlowFormColumn.value
      ? [
          ...new Set(
            rows
              .filter((row) => getRowStatus(row) !== 'draft')
              .map((row) => getRowMongoId(row))
              .filter((id): id is string => Boolean(id)),
          ),
        ]
      : [];
    if (!sid || !formIds.length) {
      approvalCellsByForm.value = new Map();
      return;
    }
    try {
      const [states, names] = await Promise.all([
        fetchApprovalStatesByForms({ systemId: sid, formInstanceIds: formIds }),
        loadPlatformUserNameMap(),
      ]);
      if (seq !== approvalCellsRequestSeq) return;
      const nameOf = (id: number) => formatPlatformUserName(names, id);
      approvalCellsByForm.value = new Map(
        states.map((s) => [String(s.form_instance_id), buildApprovalListCells(s, nameOf)]),
      );
    } catch {
      // 三列留空即可，列表本身已正常展示
      if (seq === approvalCellsRequestSeq) approvalCellsByForm.value = new Map();
    }
  }

  /** 该行的流程状态、当前节点、当前审批人；没起过审批或还是草稿时三格为空 */
  function approvalCellsOf(row: DynamicTableRow): ApprovalListCells {
    const mongoId = getRowMongoId(row);
    return (mongoId && approvalCellsByForm.value.get(mongoId)) || EMPTY_APPROVAL_LIST_CELLS;
  }

  /** 该行的审批实例是否正握在发起人手上；不是流程表单或还是草稿时返回 null */
  function initiatorHeldStatusOf(row: DynamicTableRow): InitiatorHeldStatus | null {
    if (!isFlowFormColumn.value || getRowStatus(row) === 'draft') return null;
    const mongoId = getRowMongoId(row);
    return (mongoId && initiatorHeldInstances.value.get(mongoId)) || null;
  }

  /**
   * 该行能否编辑。
   *
   * 流程表单的已提交数据归审批流管，不能在列表里直接改；例外是球已经回到发起人手上的单子——
   * 被退回的要他改完重交，自己撤回的也一样，不放行等于把单子锁死。
   */
  function canEditRow(row: DynamicTableRow): boolean {
    if (!canMutateByPublish.value) return false;
    if (!isFlowFormColumn.value) return true;
    if (getRowStatus(row) === 'draft') return true;
    return initiatorHeldStatusOf(row) !== null;
  }

  const tableViewCounts = computed(() => {
    // apiMode 下用服务端的全量计数：按当页行数统计只会得到当页的数字
    if (apiMode.value) {
      const counts = serverStatusCounts.value;
      const draft = counts.draft ?? 0;
      // 除 draft 外一律计入已提交，与 getRowStatus 的二分口径一致
      const submitted = Object.entries(counts).reduce(
        (sum, [status, count]) => (status === 'draft' ? sum : sum + count),
        0,
      );
      return { all: draft + submitted, submitted, draft };
    }

    let draft = 0;
    let submitted = 0;
    dynamicTableData.value.forEach((row) => {
      if (getRowStatus(row) === 'draft') draft += 1;
      else submitted += 1;
    });
    return {
      all: dynamicTableData.value.length,
      submitted,
      draft,
    };
  });

  const draftRows = computed(() =>
    dynamicTableData.value.filter((row) => getRowStatus(row) === 'draft'),
  );

  const viewFilteredDynamicTableData = computed(() => {
    // apiMode 下状态已由服务端按 status 过滤；这里再滤一遍只会把当页结果又切一刀
    if (apiMode.value) return dynamicTableData.value;
    if (activeTableView.value === 'draft') {
      return dynamicTableData.value.filter((row) => getRowStatus(row) === 'draft');
    }
    if (activeTableView.value === 'submitted') {
      return dynamicTableData.value.filter((row) => getRowStatus(row) !== 'draft');
    }
    return dynamicTableData.value;
  });

  function rowCellPartStrings(raw: unknown): string[] {
    return String(raw ?? '')
      .split(/[,，]/)
      .map((item) => item.trim())
      .filter(Boolean);
  }

  function advancedSearchMatchInputLikeRow(rowStr: string, cond: unknown): boolean {
    const needle = String(cond).trim();
    if (!needle) return true;
    return rowStr.includes(needle) || rowStr === needle;
  }

  function advancedSearchMatchDaterangeRow(rowStr: string, cond: unknown): boolean {
    const pair = Array.isArray(cond) ? cond : [];
    const a = String(pair[0] ?? '').trim();
    const b = String(pair[1] ?? '').trim();
    if (!a && !b) return true;
    if (!rowStr) return false;
    if (a && b) return rowStr.includes(a) && rowStr.includes(b);
    return rowStr.includes(a || b);
  }

  function advancedSearchMatchSelectRow(rowStr: string, cond: unknown): boolean {
    const sel = String(cond).trim();
    if (!sel) return true;
    return rowStr === sel || rowStr.includes(sel);
  }

  function advancedSearchMatchMultiselectRow(raw: unknown, rowStr: string, cond: unknown): boolean {
    const sels = Array.isArray(cond) ? cond.map((x) => String(x).trim()).filter(Boolean) : [];
    if (!sels.length) return true;
    const parts = rowCellPartStrings(raw);
    return sels.some(
      (sel) => parts.some((p) => p === sel || p.includes(sel)) || rowStr.includes(sel),
    );
  }

  function rowMatchesAdvancedSearchCondition(
    row: DynamicTableRow,
    field: AdvancedSearchFieldMeta,
    cond: unknown,
  ): boolean {
    if (isEmptyAdvancedSearchCondition(cond)) return true;
    const raw = row[field.key as keyof DynamicTableRow];
    const rowStr = String(raw ?? '').trim();

    if (field.control === 'input' || field.control === 'date' || field.control === 'datetime') {
      if (field.type === 'number' && field.numberDisplay?.formatType === 'percent') {
        return percentDisplayContains(
          raw,
          {
            formatType: 'percent',
            decimalEnabled: field.numberDisplay.decimalEnabled,
            precision: field.numberDisplay.precision,
            thousandSeparator: false,
          },
          String(cond ?? ''),
        );
      }
      return advancedSearchMatchInputLikeRow(rowStr, cond);
    }
    if (field.control === 'daterange') {
      return advancedSearchMatchDaterangeRow(rowStr, cond);
    }
    if (field.control === 'select') {
      return advancedSearchMatchSelectRow(rowStr, cond);
    }
    if (field.control === 'multiselect') {
      return advancedSearchMatchMultiselectRow(raw, rowStr, cond);
    }
    return true;
  }

  function applyAdvancedSearchToRows(rows: DynamicTableRow[]): DynamicTableRow[] {
    // apiMode 下高级搜索条件已翻译成服务端 filters
    if (apiMode.value) return rows;
    const fieldList = advancedSearchFields.value;
    const model = advancedSearchModel.value;
    const activeFields = fieldList.filter((f) => !isEmptyAdvancedSearchCondition(model[f.key]));
    if (!activeFields.length) return rows;
    return rows.filter((row) =>
      activeFields.every((field) =>
        rowMatchesAdvancedSearchCondition(row, field, model[field.key]),
      ),
    );
  }

  const searchFilteredDynamicTableData = computed(() => {
    const baseRows = viewFilteredDynamicTableData.value;
    // apiMode 下关键词已由服务端跨列搜索，且总数与之匹配
    if (apiMode.value) return baseRows;
    if (!searchExpanded.value) {
      const keyword = searchKeywordApplied.value.trim().toLowerCase();
      if (!keyword) return baseRows;
      return baseRows.filter((row) =>
        dynamicTableColumns.value.some((col) =>
          String(row[col.key] ?? '')
            .toLowerCase()
            .includes(keyword),
        ),
      );
    }

    const entries = Object.entries(searchApplied.value).filter(([, value]) =>
      String(value).trim(),
    ) as Array<[string, string]>;
    if (!entries.length) return baseRows;
    return baseRows.filter((row) =>
      entries.every(([key, keyword]) =>
        String(row[key] ?? '')
          .toLowerCase()
          .includes(keyword.trim().toLowerCase()),
      ),
    );
  });

  const filteredDynamicTableData = computed(() =>
    applyAdvancedSearchToRows(searchFilteredDynamicTableData.value),
  );

  const dynamicTableTotal = computed(() => {
    if (apiMode.value) return serverListTotal.value;
    return filteredDynamicTableData.value.length;
  });

  const checkAllColumns = computed({
    get: () =>
      draftColumnSettingItems.value.length > 0 &&
      draftColumnSettingItems.value.every((item) => item.checked),
    set: (checked: boolean) => {
      draftColumnSettingItems.value = draftColumnSettingItems.value.map((item) => ({
        ...item,
        checked,
        fixed: checked ? item.fixed : false,
      }));
      ensureAtLeastOneColumn(draftColumnSettingItems.value, false);
    },
  });

  const tableBorderEnabled = computed(() =>
    columnSettingOpen.value ? draftShowTableBorder.value : showTableBorder.value,
  );

  const dynamicTableRows = computed(() => {
    if (apiMode.value) return filteredDynamicTableData.value;
    const start = (tablePage.value - 1) * tablePageSize.value;
    const end = Math.min(filteredDynamicTableData.value.length, start + tablePageSize.value);
    return filteredDynamicTableData.value.slice(start, end);
  });

  async function reloadInstanceList(): Promise<void> {
    if (!apiMode.value) {
      dynamicTableData.value = [];
      serverListTotal.value = 0;
      listLoadedOnce.value = true;
      return;
    }
    try {
      const [rows] = await Promise.all([
        fetchInstanceRows({
          page: tablePage.value,
          perPage: tablePageSize.value,
          columns: dynamicTableColumns.value,
          query: buildInstanceQueryParams({
            columns: dynamicTableColumns.value,
            advancedSearchFields: advancedSearchFields.value,
            advancedSearchModel: advancedSearchModel.value,
            keyword: searchKeywordApplied.value,
            view: activeTableView.value,
            sortField: tableSortProp.value,
            sortOrder: tableSortOrder.value,
          }),
        }),
        reloadInitiatorHeldInstances(),
      ]);
      dynamicTableData.value = rows;
      reloadApprovalCells(rows);
    } catch (error) {
      if (handleApiAuthError(error)) return;
      ElMessage.error(extractSystemAppErrorMessage(error));
      dynamicTableData.value = [];
      approvalCellsByForm.value = new Map();
    } finally {
      listLoadedOnce.value = true;
    }
  }

  const numberDisplaySettingsByKey = computed(() => {
    const map = new Map<string, NumberDisplaySettings>();
    const fields = selectedFd.value?.schema?.fieldSchema || [];
    fields.forEach((item) => {
      if (item.type !== 'number') return;
      const key = String(item.code || item.id || '');
      if (!key) return;
      const specialSettings = (item.specialSettings || {}) as Record<string, unknown>;
      map.set(key, readNumberDisplaySettings(specialSettings));
    });
    return map;
  });

  const rowDialogFormTitle = computed(() => {
    if (activeColumnName.value) return activeColumnName.value;

    const formSchema = selectedFd.value?.schema?.formSchema as Record<string, unknown> | undefined;
    const formTitle = formSchema?.title;
    if (typeof formTitle === 'string' && formTitle.trim()) return formTitle.trim();

    const selectedTitle = selectedFd.value?.title;
    if (typeof selectedTitle === 'string' && selectedTitle.trim()) return selectedTitle.trim();

    return '数据';
  });

  const rowDialogTitle = computed(() => {
    if (rowDialogMode.value === 'create') return `新增${rowDialogFormTitle.value}`;
    if (rowDialogMode.value === 'edit') return `编辑${rowDialogFormTitle.value}`;
    return `查看${rowDialogFormTitle.value}`;
  });
  const rowDialogReadonly = computed(() => rowDialogMode.value === 'view');

  const rowDialogRuntimeScope = computed<RuntimeScope | undefined>(() => {
    const sid = currentSystemId.value;
    const cid = currentColumnId.value;
    if (sid === null || sid === undefined || cid === null || cid === undefined) return undefined;
    return {
      systemId: String(sid),
      columnId: String(cid),
    };
  });

  const rowDialogUsesFormRuntime = computed(() => {
    const fieldSchema = selectedFd.value?.schema?.fieldSchema;
    return Array.isArray(fieldSchema) && fieldSchema.length > 0;
  });

  interface RowDialogRuntimeBridge {
    validate: (action?: 'submit' | 'draft') => RuntimeValidateResult;
    confirmUnfinishedRichTextUpload: () => Promise<boolean>;
  }
  const rowDialogValidateFn = ref<RowDialogRuntimeBridge | null>(null);

  function setRowDialogValidate(bridge: RowDialogRuntimeBridge | null): void {
    rowDialogValidateFn.value = bridge;
  }

  function validateRowDialogViaFormRuntime(action: 'submit' | 'draft' = 'submit'): boolean {
    const bridge = rowDialogValidateFn.value;
    if (!bridge) {
      ElMessage.warning('表单尚未就绪');
      return false;
    }
    const result = bridge.validate(action);
    if (!result.valid) {
      ElMessage.warning(result.errors[0]?.message ?? '请完善必填项');
      return false;
    }
    return true;
  }

  function syncRuntimeDialogModelFromCube(): void {
    if (!rowDialogUsesFormRuntime.value) {
      runtimeDialogModel.value = {};
      runtimeDialogModelReady.value = true;
      return;
    }
    const fieldSchema = selectedFd.value?.schema?.fieldSchema;
    if (!Array.isArray(fieldSchema) || !fieldSchema.length) {
      runtimeDialogModel.value = {};
      runtimeDialogModelReady.value = true;
      return;
    }
    runtimeDialogModel.value = cubeModelToRuntimeModel(
      rowDialogModel.value,
      fieldSchema as PersistedFieldSchema[],
    );
    runtimeDialogModelReady.value = true;
  }

  async function waitForRowDialogFormReady(): Promise<void> {
    if (!rowDialogUsesFormRuntime.value) return;
    await new Promise<void>((resolve) => {
      let attempt = 0;
      const tick = () => {
        if (rowDialogValidateFn.value || attempt >= 120) {
          resolve();
          return;
        }
        attempt += 1;
        nextTick().then(() => {
          setTimeout(tick, 16);
        });
      };
      tick();
    });
  }

  async function finishRowDialogLoading(options: { syncModel?: boolean } = {}): Promise<void> {
    if (options.syncModel !== false) syncRuntimeDialogModelFromCube();
    await nextTick();
    await waitForRowDialogFormReady();
    await waitForUiPaint();
    rowDialogLoading.value = false;
  }

  function resolveRelationHiddenFieldIds(
    fieldSchema: PersistedFieldSchema[],
  ): Set<string> | undefined {
    if (!rowDialogUsesFormRuntime.value) return undefined;
    return collectRelationHiddenFieldIds(inflateFields(fieldSchema), runtimeDialogModel.value);
  }

  function resolveRowDialogSubmitModel(): Record<string, unknown> {
    if (!rowDialogUsesFormRuntime.value) {
      return rowDialogModel.value;
    }
    const fieldSchema = selectedFd.value?.schema?.fieldSchema;
    if (!Array.isArray(fieldSchema) || !fieldSchema.length) {
      return rowDialogModel.value;
    }
    clearHiddenFieldValues(
      inflateFields(fieldSchema as PersistedFieldSchema[]),
      runtimeDialogModel.value,
    );
    return runtimeModelToCubeModel(runtimeDialogModel.value, fieldSchema as PersistedFieldSchema[]);
  }

  /** 字段全部只读 / 隐藏时提交只会产生空记录：按钮置灰，点击仅提示不提交 */
  const rowDialogHasWritableField = computed(() => {
    const fieldSchema = selectedFd.value?.schema?.fieldSchema;
    if (!Array.isArray(fieldSchema) || !fieldSchema.length) return true;
    const persisted = fieldSchema as PersistedFieldSchema[];
    // 新增时带默认值的只读字段也会保存，全只读但有默认值的表单仍可提交
    if (rowDialogMode.value === 'create' && persisted.some((f) => hasConfiguredFieldDefault(f))) {
      return true;
    }
    return hasRuntimeWritableField(inflateFields(persisted));
  });

  const showSubmitButton = computed(() => {
    if (rowDialogReadonly.value) return false;
    const mode = rowDialogMode.value;
    if (mode === 'create' && !canCreateByPublish.value) return false;
    if (mode === 'edit' && !canMutateByPublish.value) return false;
    const formSchema = selectedFd.value?.schema?.formSchema as Record<string, unknown> | undefined;
    const buttonConfig = formSchema?.buttonConfig as Record<string, unknown> | undefined;
    return buttonConfig?.submit === true;
  });

  const showDraftButton = computed(() => {
    if (rowDialogReadonly.value) return false;
    const mode = rowDialogMode.value;
    if (mode === 'create' && !canCreateByPublish.value) return false;
    if (mode === 'edit' && !canMutateByPublish.value) return false;
    // 已提交的普通单子不能再变回草稿；流程表单（撤回、退回后）照旧
    if (mode === 'edit' && rowDialogIsSubmitted.value && !isFlowFormColumn.value) return false;
    const formSchema = selectedFd.value?.schema?.formSchema as Record<string, unknown> | undefined;
    const buttonConfig = formSchema?.buttonConfig as Record<string, unknown> | undefined;
    return buttonConfig?.draft === true;
  });

  function newUploadUid(): string {
    return `u_${Date.now()}_${Math.random().toString(36).slice(2, 10)}`;
  }

  function normalizePersistedUploadItems(input: unknown): CubePersistedFileItem[] {
    if (!Array.isArray(input)) return [];
    const objects = input.filter((item): item is Record<string, unknown> =>
      Boolean(item && typeof item === 'object'),
    );
    const mapped = objects.map((o) => {
      const name = String(o.name ?? '').trim();
      if (!name) return null;
      const base: CubePersistedFileItem = {
        name,
        size: Number(o.size ?? 0) || 0,
        type: String(o.type ?? ''),
        uid: String(o.uid ?? newUploadUid()),
      };
      if (typeof o.url === 'string' && o.url) {
        return { ...base, url: o.url };
      }
      return base;
    });
    return mapped.filter((item): item is CubePersistedFileItem => item !== null);
  }

  function parseUploadValueForEdit(raw: unknown): CubePersistedFileItem[] {
    if (Array.isArray(raw)) return normalizePersistedUploadItems(raw);
    if (typeof raw === 'string' && raw.trim()) {
      try {
        const p = JSON.parse(raw) as unknown;
        if (Array.isArray(p)) return normalizePersistedUploadItems(p);
      } catch {
        return [];
      }
    }
    return [];
  }

  function serializeUploadValueForTable(value: unknown): string {
    const items = normalizePersistedUploadItems(Array.isArray(value) ? value : []);
    return JSON.stringify(items);
  }

  function formatUploadNamesForTableCell(value: unknown): string {
    const items = parseUploadValueForEdit(value);
    return items
      .map((i) => i.name)
      .filter(Boolean)
      .join(', ');
  }

  function resolveFieldFlags(rawField: Record<string, unknown> | undefined) {
    const visible = rawField?.visible !== false;
    const readonly = rawField?.readonly === true;
    return { visible, readonly };
  }

  function getSelectedFieldSchema(): PersistedFieldSchema[] {
    return (selectedFd.value?.schema?.fieldSchema || []) as PersistedFieldSchema[];
  }

  function hasEditableCubeFields(): boolean {
    return hasVisibleCubeFields(getSelectedFieldSchema());
  }

  function getPersistableFieldsFromSelectedSchema() {
    return getPersistableCubeFieldNodesFromSchema(getSelectedFieldSchema());
  }

  function createEmptyRowDialogModelFromSelectedSchema(): Record<string, any> {
    return buildEmptyRowDialogModelFromSchema(
      (selectedFd.value?.schema?.fieldSchema || []) as PersistedFieldSchema[],
    );
  }

  function mergeTableRowIntoRowDialogModel(row: DynamicTableRow): Record<string, any> {
    return buildRowDialogModelFromTableRowSchema(
      (selectedFd.value?.schema?.fieldSchema || []) as PersistedFieldSchema[],
      row,
      { parseUpload: parseUploadValueForEdit },
    );
  }

  async function openCreateRowDialog(): Promise<void> {
    if (!hasEditableCubeFields()) {
      ElMessage.warning('当前表单暂无可编辑字段');
      return;
    }
    if (apiMode.value && !selectedFd.value) {
      ElMessage.warning('请先在表单设计器中保存表单定义');
      return;
    }
    rowDialogLoading.value = true;
    rowDialogMode.value = 'create';
    rowDialogIsDraft.value = false;
    rowDialogIsSubmitted.value = false;
    editingRowId.value = null;
    editingMongoInstanceId.value = null;
    editingInstanceUpdatedAt.value = null;
    rowDialogModel.value = createEmptyRowDialogModelFromSelectedSchema();
    // 运行态 model 必须在弹窗挂载前就绪：既不能带上一条的残留值（富文本编辑器按初始值初始化），
    // 挂载后也不能再整体替换——FormRuntime 只在挂载时应用一次自定义默认值，替换会把默认值冲掉
    syncRuntimeDialogModelFromCube();
    rowDialogVisible.value = true;
    debugProbeColumnApprovalFlow('打开新增数据界面').catch(() => {
      /* 调试探测失败忽略 */
    });
    await waitForUiPaint();
    try {
      await finishRowDialogLoading({ syncModel: false });
    } catch {
      rowDialogLoading.value = false;
    }
  }

  /** 调试：检测当前栏目是否有启用中的审批流（仅 console，不影响业务） */
  async function debugProbeColumnApprovalFlow(scene: string): Promise<void> {
    // jdy2-audit: Z-183 probe —— 生产环境不做这次只为打日志的探测（省一次请求，也不往控制台漏内部 id）
    if (import.meta.env.PROD) return;
    const sid = Number(currentSystemId.value || systemId.value || 0);
    const cid = Number(currentColumnId.value || 0);
    const columnName = selectedNode.value?.name || '';
    // eslint-disable-next-line no-console -- 临时排查审批启流链路
    console.info(`[审批调试] ${scene}`, { systemId: sid, columnId: cid, columnName });
    if (sid <= 0 || cid <= 0) {
      // eslint-disable-next-line no-console -- 临时排查审批启流链路
      console.warn('[审批调试] 缺少 systemId/columnId，无法检测审批流配置');
      return;
    }
    try {
      const versions = await fetchApprovalFlowVersions(sid, cid);
      const active = versions.find((v) => v.status === 'active');
      if (active) {
        // eslint-disable-next-line no-console -- 临时排查审批启流链路
        console.info('[审批调试] ✅ 已获取到启用中的审批流，正式提交后应生成审批实例/待办', {
          systemId: sid,
          columnId: cid,
          columnName,
          flowVersionId: active.id,
          version: active.version,
          status: active.status,
          nodeCount: active.node_count,
          shouldStartApprovalOnSubmit: true,
        });
      } else {
        // eslint-disable-next-line no-console -- 临时排查审批启流链路
        console.info('[审批调试] ❌ 当前栏目没有启用中的审批流，提交后不应生成审批', {
          systemId: sid,
          columnId: cid,
          columnName,
          versionCount: versions.length,
          versions: versions.map((v) => ({
            id: v.id,
            version: v.version,
            status: v.status,
            nodeCount: v.node_count,
          })),
          shouldStartApprovalOnSubmit: false,
        });
      }
    } catch (error) {
      // eslint-disable-next-line no-console -- 临时排查审批启流链路
      console.warn('[审批调试] 拉取审批流配置失败（接口或权限问题）', error);
    }
  }

  /**
   * 取某一行的完整运行态模型。
   *
   * 表格行只带「列表显示列」的值，标签页这类容器内部的字段不在列表里，直接从行推模型会全空，
   * 所以 API 模式下回表取实例明细；非 API 模式或取数失败时退回行内值。
   */
  async function loadRowRuntimeModel(row: DynamicTableRow): Promise<Record<string, unknown>> {
    const fieldSchema = (selectedFd.value?.schema?.fieldSchema || []) as PersistedFieldSchema[];
    const mongoInstanceId = getRowMongoId(row);

    if (apiMode.value && mongoInstanceId) {
      try {
        const detail = await loadInstanceDetail(mongoInstanceId);
        return cubeModelToRuntimeModel(mapDetailToDialogModel(detail, fieldSchema), fieldSchema);
      } catch (error) {
        if (handleApiAuthError(error)) return {};
        ElMessage.error(extractSystemAppErrorMessage(error));
      }
    }

    return buildTableRowRuntimeModel(fieldSchema, row);
  }

  async function openRowDialogByMode(mode: 'edit' | 'view', row: DynamicTableRow): Promise<void> {
    if (!hasEditableCubeFields()) {
      ElMessage.warning('当前表单暂无可编辑字段');
      return;
    }
    rowDialogLoading.value = true;
    rowDialogMode.value = mode;
    rowDialogIsDraft.value = getRowStatus(row) === 'draft';
    rowDialogIsSubmitted.value = false;
    runtimeDialogModelReady.value = false;
    runtimeDialogModel.value = {};
    editingRowId.value = Number(row.id);
    editingMongoInstanceId.value = getRowMongoId(row);
    editingInstanceUpdatedAt.value = null;
    rowDialogVisible.value = true;
    await waitForUiPaint();

    try {
      if (apiMode.value && editingMongoInstanceId.value) {
        try {
          const detail = await loadInstanceDetail(editingMongoInstanceId.value);
          editingInstanceUpdatedAt.value = detail.updated_at || null;
          rowDialogIsSubmitted.value = detail.status === 'submitted';
          rowDialogModel.value = mapDetailToDialogModel(
            detail,
            (selectedFd.value?.schema?.fieldSchema || []) as PersistedFieldSchema[],
          );
        } catch (error) {
          if (handleApiAuthError(error)) {
            rowDialogVisible.value = false;
            rowDialogLoading.value = false;
            return;
          }
          ElMessage.error(extractSystemAppErrorMessage(error));
          rowDialogModel.value = mergeTableRowIntoRowDialogModel(row);
        }
      } else {
        rowDialogModel.value = mergeTableRowIntoRowDialogModel(row);
      }
      await finishRowDialogLoading();
    } catch {
      // 与原有失败退回空表单的行为一致，避免就绪标记让遮罩一直保留。
      runtimeDialogModelReady.value = true;
      rowDialogLoading.value = false;
    }
  }

  function openEditRowDialog(row: DynamicTableRow): void {
    openRowDialogByMode('edit', row);
  }

  function openViewRowDialog(row: DynamicTableRow): void {
    openRowDialogByMode('view', row);
  }

  function closeRowDialog(): void {
    rowDialogVisible.value = false;
    rowDialogLoading.value = false;
    runtimeDialogModelReady.value = false;
    // 关闭后清空运行态，避免下次「新增」短暂复用旧值挂载富文本等控件
    runtimeDialogModel.value = {};
  }

  function formatDialogValueForTable(type: string, value: unknown): string | number {
    return formatDialogValueForTableCell(type, value, serializeUploadValueForTable);
  }

  function formatNumberDisplayBySettings(value: unknown, settings: NumberDisplaySettings): string {
    return formatNumberDisplayText(value, settings);
  }

  function formatNumberForDisplay(value: unknown, settings?: NumberDisplaySettings): string {
    if (!settings) {
      if (value === null || value === undefined || value === '') return '';
      return String(value);
    }
    return formatNumberDisplayBySettings(value, settings);
  }

  function parseSubformRowCount(value: unknown): number {
    if (Array.isArray(value)) return value.length;
    if (typeof value === 'string' && value.trim()) {
      try {
        const p = JSON.parse(value) as unknown;
        if (Array.isArray(p)) return p.length;
      } catch {
        return 0;
      }
    }
    return 0;
  }

  function formatChoiceColumnValue(column: DynamicTableColumn, value: unknown): string | undefined {
    if (
      column.type !== 'radio' &&
      column.type !== 'checkbox' &&
      column.type !== 'select' &&
      column.type !== 'multi_select'
    ) {
      return undefined;
    }
    return formatChoiceDisplayText(column.options, value);
  }

  function formatDisplayValueByColumn(column: DynamicTableColumn, value: unknown): string {
    const choiceText = formatChoiceColumnValue(column, value);
    if (choiceText !== undefined) return choiceText;
    if (column.type === 'subform') {
      const n = parseSubformRowCount(value);
      return `共 ${n} 条`;
    }
    if (column.type === 'attachment' || column.type === 'image_upload') {
      return formatUploadNamesForTableCell(value);
    }
    if (column.type === 'member_picker' || column.type === 'member_multi') {
      return String(formatDialogValueForTable(column.type, value) ?? '');
    }
    if (column.type === 'department_picker' || column.type === 'department_multi') {
      return String(formatDialogValueForTable(column.type, value) ?? '');
    }
    if (column.type === 'select_data' || column.type === 'data_select') {
      return String(formatDialogValueForTable(column.type, value) ?? '');
    }
    if (column.type !== 'number') {
      return value === null || value === undefined ? '' : String(value);
    }
    const settings = numberDisplaySettingsByKey.value.get(column.key);
    if (!settings) {
      return value === null || value === undefined ? '' : String(value);
    }
    return formatNumberForDisplay(value, settings);
  }

  function getDraftRowTitle(row: DynamicTableRow): string {
    return resolveDraftRowTitle(getPersistableFieldsFromSelectedSchema(), row);
  }

  function getDraftRowSummary(row: DynamicTableRow): Array<{ label: string; value: string }> {
    return resolveDraftRowSummary(getPersistableFieldsFromSelectedSchema(), row, (field, value) =>
      formatDisplayValueByColumn({ key: field.key, label: field.label, type: field.type }, value),
    );
  }

  function getDraftSavedTime(row: DynamicTableRow): string {
    const updatedAt = row.updatedAt ?? row.createdAt;
    if (updatedAt !== null && updatedAt !== undefined && String(updatedAt).trim()) {
      return String(updatedAt).trim();
    }
    return '暂无保存时间';
  }

  function validateRowDialogBeforeSubmit(action: 'submit' | 'draft'): boolean {
    if (action === 'submit') return validateRowDialogViaFormRuntime('submit');
    // 存草稿不要求必填，只拦上传中的文件；表单未挂载时沿用原先直接放行
    if (!rowDialogValidateFn.value) return true;
    return validateRowDialogViaFormRuntime('draft');
  }

  function getMockPersistableFieldsFromSelectedSchema() {
    return getPersistableFieldsFromSelectedSchema();
  }

  function writeMockPersistableFieldsToRow(
    row: DynamicTableRow,
    submitModel: Record<string, unknown>,
  ): void {
    applyMockTableRowValues(row, getMockPersistableFieldsFromSelectedSchema(), {
      submitModel,
      formatValue: formatDialogValueForTable,
    });
  }

  function notifyApprovalStartIfNeeded(submitMode: 'draft' | 'submit', approval: unknown): void {
    if (submitMode !== 'submit') return;
    const approvalHint = describeApprovalStartResult(approval);
    if (approvalHint) ElMessage.warning(approvalHint);
  }

  function debugLogSubmitIntent(input: {
    submitMode: 'draft' | 'submit';
    systemId: number;
    columnId: number;
    dialogMode: string;
  }): void {
    if (input.submitMode === 'submit') {
      // eslint-disable-next-line no-console -- 临时排查审批启流链路
      console.info(
        '[审批调试] 点击提交：前端将调用表单保存接口，后端应执行 tryStartApproval 启流',
        {
          systemId: input.systemId,
          columnId: input.columnId,
          dialogMode: input.dialogMode,
          willCallBackendApprovalStart: true,
          note: '前端不直接调 approval-runtime/start，由 forms-service 在 submitted 后同步启流',
        },
      );
      return;
    }
    // eslint-disable-next-line no-console -- 临时排查审批启流链路
    console.info('[审批调试] 保存草稿：不会执行审批启流', {
      systemId: input.systemId,
      columnId: input.columnId,
      willCallBackendApprovalStart: false,
    });
  }

  function debugLogApprovalResponse(input: {
    scene: string;
    submitMode: 'draft' | 'submit';
    approval: unknown;
    instanceId: string | undefined;
  }): void {
    // eslint-disable-next-line no-console -- 临时排查审批启流链路
    console.info(`[审批调试] ${input.scene}返回的 approval 字段（后端启流结果）`, {
      submitMode: input.submitMode,
      approval: input.approval ?? null,
      instanceId: input.instanceId,
    });
  }

  async function persistRowDialogViaApi(input: {
    submitMode: 'draft' | 'submit';
    submitModel: Record<string, unknown>;
    createMsg: string;
    updateMsg: string;
  }): Promise<void> {
    const fieldSchema = (selectedFd.value?.schema?.fieldSchema || []) as PersistedFieldSchema[];
    const relationHiddenFieldIds = resolveRelationHiddenFieldIds(fieldSchema);
    const buildPayload =
      rowDialogMode.value === 'create'
        ? buildInstanceCreatePayloadFromSchema
        : buildInstanceEditPayloadFromSchema;
    const { root_values, subform_values } = buildPayload(
      fieldSchema,
      input.submitModel,
      relationHiddenFieldIds,
    );
    const sid = Number(currentSystemId.value || systemId.value || 0);
    const cid = Number(currentColumnId.value || 0);
    debugLogSubmitIntent({
      submitMode: input.submitMode,
      systemId: sid,
      columnId: cid,
      dialogMode: rowDialogMode.value,
    });
    try {
      if (rowDialogMode.value === 'create') {
        const created = await createInstance({
          submit_mode: input.submitMode,
          root_values,
          subform_values,
        });
        tablePage.value = 1;
        ElMessage.success(input.createMsg);
        showCounterWarnings(created);
        debugLogApprovalResponse({
          scene: '新增保存接口',
          submitMode: input.submitMode,
          approval: created?.approval,
          instanceId: created?.mongo_instance_id || created?.instance_id,
        });
        notifyApprovalStartIfNeeded(input.submitMode, created?.approval);
      } else {
        const mongoId = editingMongoInstanceId.value;
        if (!mongoId) {
          ElMessage.error('缺少实例标识，无法保存');
          return;
        }
        const patched = await patchInstance({
          mongo_instance_id: mongoId,
          submit_mode: input.submitMode,
          root_values,
          subform_values,
          expected_updated_at: editingInstanceUpdatedAt.value,
        });
        ElMessage.success(input.updateMsg);
        showCounterWarnings(patched);
        debugLogApprovalResponse({
          scene: '更新保存接口',
          submitMode: input.submitMode,
          approval: patched?.approval,
          instanceId: mongoId,
        });
        notifyApprovalStartIfNeeded(input.submitMode, patched?.approval);
      }
      rowDialogVisible.value = false;
      await reloadInstanceList();
    } catch (error) {
      // eslint-disable-next-line no-console -- 临时排查审批启流链路
      console.warn('[审批调试] 表单保存失败，未完成启流', error);
      // jdy2-audit: Z-088 reverted —— 单据已保存但没进审批、被退回了草稿：说明情况，关弹窗并刷新列表
      // （单据已经在草稿里了，弹窗留着让人再点一次「提交」会多建一条）
      if ((error as { jdy2RevertedToDraft?: boolean } | null)?.jdy2RevertedToDraft === true) {
        ElMessage({
          type: 'warning',
          message: (error as Error).message || '提交没有进入审批，单据已退回草稿',
          duration: 8000,
          showClose: true,
        });
        if (rowDialogMode.value === 'create') tablePage.value = 1;
        rowDialogVisible.value = false;
        await reloadInstanceList();
        return;
      }
      if (handleApiAuthError(error)) return;
      // jdy2-z2: rule violations catch —— 422 FORM_RULE_VIOLATION：错误显示在字段下方 / 表单顶部
      if (jdy2ShowRuleViolations(error, { systemId: currentSystemId.value, columnId: currentColumnId.value })) return;
      // 已经存好、只是数稍后才算完：照保存成功收尾，留着弹窗会让人再交一次
      if (!showSaveError(error)) return;
      if (rowDialogMode.value === 'create') tablePage.value = 1;
      rowDialogVisible.value = false;
      await reloadInstanceList();
    }
  }

  async function persistRowDialog(action: 'submit' | 'draft'): Promise<void> {
    if (rowDialogPersisting.value) return;
    if (!hasEditableCubeFields()) return;
    if (rowDialogReadonly.value) {
      rowDialogVisible.value = false;
      return;
    }
    rowDialogPersisting.value = true;
    try {
      if (!validateRowDialogBeforeSubmit(action)) return;
      const agreed = await rowDialogValidateFn.value?.confirmUnfinishedRichTextUpload();
      if (agreed === false) return;
      const submitModel = resolveRowDialogSubmitModel();

      const createMsg = action === 'draft' ? '已新增草稿' : '已新增一条数据';
      const updateMsg = action === 'draft' ? '已更新草稿' : '已更新数据';
      const submit_mode = action === 'draft' ? 'draft' : 'submit';
      rowDialogLoading.value = true;

      if (apiMode.value) {
        await persistRowDialogViaApi({
          submitMode: submit_mode,
          submitModel,
          createMsg,
          updateMsg,
        });
        return;
      }

      if (rowDialogMode.value === 'create') {
        const nextId =
          dynamicTableData.value.reduce((max, row) => Math.max(max, Number(row.id)), 0) + 1;
        const row: DynamicTableRow = { id: nextId };
        writeMockPersistableFieldsToRow(row, submitModel);
        row[ROW_STATUS_KEY] = action === 'draft' ? 'draft' : 'submitted';
        dynamicTableData.value.unshift(row);
        tablePage.value = 1;
        ElMessage.success(createMsg);
      } else {
        const rowId = editingRowId.value;
        if (rowId === null) return;
        const target = dynamicTableData.value.find((item) => Number(item.id) === rowId);
        if (!target) return;
        writeMockPersistableFieldsToRow(target, submitModel);
        target[ROW_STATUS_KEY] = action === 'draft' ? 'draft' : 'submitted';
        ElMessage.success(updateMsg);
      }
      rowDialogVisible.value = false;
    } finally {
      rowDialogPersisting.value = false;
      rowDialogLoading.value = false;
    }
  }

  function warnIfRowDialogAllReadonly(): boolean {
    if (rowDialogHasWritableField.value) return false;
    ElMessage.warning('所有字段均为只读，不可提交');
    return true;
  }

  function submitRowDialog(): void {
    if (warnIfRowDialogAllReadonly()) return;
    persistRowDialog('submit');
  }

  function submitDraftRowDialog(): void {
    if (warnIfRowDialogAllReadonly()) return;
    persistRowDialog('draft');
  }

  async function deleteRow(row: DynamicTableRow): Promise<void> {
    const accepted = await confirmDelete({
      title: '删除',
      message: '确定删除当前数据吗？',
    });
    if (!accepted) return;
    try {
      if (apiMode.value) {
        const mongoId = getRowMongoId(row);
        if (!mongoId) {
          ElMessage.error('缺少实例标识，无法删除');
          return;
        }
        await removeInstance(mongoId);
        selectedRowIds.value = selectedRowIds.value.filter((id) => id !== Number(row.id));
        await reloadInstanceList();
        ElMessage.success('已删除数据');
        return;
      }
      dynamicTableData.value = dynamicTableData.value.filter(
        (item) => Number(item.id) !== Number(row.id),
      );
      selectedRowIds.value = selectedRowIds.value.filter((id) => id !== Number(row.id));
      ElMessage.success('已删除数据');
    } catch (error) {
      if (handleApiAuthError(error)) return;
      if (showSaveError(error, 'delete')) await reloadInstanceList();
    }
  }

  async function deleteDraftRow(row: DynamicTableRow): Promise<void> {
    if (getRowStatus(row) !== 'draft') return;
    const accepted = await confirmDelete({
      title: '删除草稿',
      message: '确定删除当前草稿吗？',
    });
    if (!accepted) return;
    try {
      if (apiMode.value) {
        const mongoId = getRowMongoId(row);
        if (!mongoId) {
          ElMessage.error('缺少实例标识，无法删除');
          return;
        }
        await removeInstance(mongoId);
        selectedRowIds.value = selectedRowIds.value.filter((id) => id !== Number(row.id));
        await reloadInstanceList();
        ElMessage.success('已删除草稿');
        return;
      }
      dynamicTableData.value = dynamicTableData.value.filter(
        (item) => Number(item.id) !== Number(row.id),
      );
      selectedRowIds.value = selectedRowIds.value.filter((id) => id !== Number(row.id));
      ElMessage.success('已删除草稿');
    } catch (error) {
      if (handleApiAuthError(error)) return;
      if (showSaveError(error, 'delete')) await reloadInstanceList();
    }
  }

  function onSearchDynamicTable(): void {
    if (!searchExpanded.value) {
      searchKeywordApplied.value = String(searchKeywordDraft.value || '').trim();
    } else {
      searchApplied.value = Object.fromEntries(
        Object.entries(searchDraft.value).map(([key, value]) => [key, String(value || '').trim()]),
      );
    }
    tablePage.value = 1;
  }

  function setActiveTableView(view: DynamicTableViewKey): void {
    activeTableView.value = view;
    tablePage.value = 1;
    selectedRowIds.value = [];
  }

  /**
   * 表头排序变化。回到第一页：排序变了之后当前页码指向的内容已经不是同一批数据。
   */
  function setTableSort(prop: string, order: 'ascending' | 'descending' | null): void {
    tableSortProp.value = order ? prop : '';
    tableSortOrder.value = order;
    tablePage.value = 1;
    selectedRowIds.value = [];
  }

  function clearTableSort(): void {
    tableSortProp.value = '';
    tableSortOrder.value = null;
  }

  function cloneAdvancedSearchRecord(src: Record<string, unknown>): Record<string, unknown> {
    try {
      return JSON.parse(JSON.stringify(src)) as Record<string, unknown>;
    } catch {
      return { ...src };
    }
  }

  function pruneAdvancedSearchRecord(target: Record<string, unknown>): Record<string, unknown> {
    const allowed = new Set(advancedSearchFields.value.map((f) => f.key));
    const next: Record<string, unknown> = {};
    for (const [k, v] of Object.entries(target)) {
      if (allowed.has(k)) next[k] = v;
    }
    return next;
  }

  function syncAdvancedSearchDraft(): void {
    advancedSearchDraft.value = cloneAdvancedSearchRecord(advancedSearchModel.value);
  }

  function applyAdvancedSearchFromPanel(): void {
    advancedSearchModel.value = pruneAdvancedSearchRecord(
      cloneAdvancedSearchRecord(advancedSearchDraft.value),
    );
    tablePage.value = 1;
    selectedRowIds.value = [];
  }

  function resetAdvancedSearchPanel(): void {
    advancedSearchDraft.value = {};
    advancedSearchModel.value = {};
    tablePage.value = 1;
    selectedRowIds.value = [];
  }

  function onResetDynamicTableSearch(): void {
    if (!searchExpanded.value) {
      searchKeywordDraft.value = '';
      searchKeywordApplied.value = '';
    } else {
      const cleared = Object.fromEntries(searchColumns.value.map((col) => [col.key, ''])) as Record<
        string,
        string
      >;
      searchDraft.value = cleared;
      searchApplied.value = cleared;
    }
    tablePage.value = 1;
  }

  function mockCellValue(type: string, rowIndex: number): string {
    if (type === 'input_text' || type === 'textarea') return `示例文本${rowIndex + 1}`;
    if (type === 'number') return `${1000 + rowIndex}`;
    if (type === 'date_time')
      return `2026-04-${String((rowIndex % 28) + 1).padStart(2, '0')} 10:00`;
    if (type === 'date_range') return '2026-04-01 ~ 2026-04-30';
    if (type === 'radio' || type === 'select') return `选项${(rowIndex % 3) + 1}`;
    if (type === 'checkbox' || type === 'multi_select') return '选项1, 选项2';
    if (type === 'attachment')
      return JSON.stringify([
        {
          name: `附件${rowIndex + 1}.pdf`,
          size: 1200,
          type: 'application/pdf',
          uid: `mock_att_${rowIndex}`,
        },
      ]);
    if (type === 'image_upload')
      return JSON.stringify([
        {
          name: `图片${rowIndex + 1}.png`,
          size: 2400,
          type: 'image/png',
          uid: `mock_img_${rowIndex}`,
        },
      ]);
    if (type === 'subform') return JSON.stringify([{}]);
    return `数据${rowIndex + 1}`;
  }

  function buildMockRows(total = 200): DynamicTableRow[] {
    if (!dynamicTableColumns.value.length) return [];
    return Array.from({ length: total }, (_, index) => {
      const row: DynamicTableRow = { id: index + 1, __rowStatus: 'submitted' };
      dynamicTableColumns.value.forEach((col) => {
        row[col.key] = mockCellValue(col.type, index);
      });
      return row;
    });
  }

  function cloneSettingItems(items: ColumnSettingItem[]): ColumnSettingItem[] {
    return items.map((item) => ({ ...item }));
  }

  function ensureAtLeastOneColumn(items: ColumnSettingItem[], showWarning = true): void {
    if (items.some((item) => item.checked)) return;
    if (!items.length) return;
    items[0]!.checked = true;
    if (showWarning) {
      ElMessage.warning('请至少保留一列');
    }
  }

  function onSelectionChange(rows: DynamicTableRow[]): void {
    selectedRowIds.value = rows.map((row) => Number(row.id));
  }

  function addRow(): void {
    if (!canCreateByPublish.value) return;
    openCreateRowDialog();
  }

  function openBatchPrint(): void {
    if (!selectedRowIds.value.length) {
      ElMessage.warning('请先在 Cube 勾选要打印的数据；字段码二维码会绑定所选单据。');
      return;
    }
    batchPrintVisible.value = true;
  }

  async function batchDeleteRows(): Promise<void> {
    if (!selectedRowIds.value.length) {
      ElMessage.warning('请先选择要删除的数据');
      return;
    }

    // 勾选不受删除权限约束，先把删不动的剔除，否则整批请求会被后端逐条拒掉
    const selectedIds = new Set(selectedRowIds.value);
    const deletable = dynamicTableData.value.filter(
      (row) => selectedIds.has(Number(row.id)) && canDeleteRow(row),
    );
    const blockedCount = selectedRowIds.value.length - deletable.length;
    if (!deletable.length) {
      ElMessage.warning('选中的数据已提交审批，仅超级管理员可以删除');
      return;
    }

    const accepted = await confirmDelete({
      title: '批量删除',
      message:
        blockedCount > 0
          ? `选中的 ${blockedCount} 条数据已提交审批需超级管理员删除，确定删除其余 ${deletable.length} 条吗？`
          : `确定删除已选中的 ${deletable.length} 条数据吗？`,
    });
    if (!accepted) return;
    try {
      const deletableIds = new Set(deletable.map((row) => Number(row.id)));
      if (apiMode.value) {
        // 每条各记各的结果：有一条不让删时，别的已经删掉了，列表要刷新，也要说清是哪几条
        const titleKey = dynamicTableColumns.value.find((col) => ['input_text', 'serial_number', 'textarea'].includes(col.type))?.key;
        const results = await Promise.all(
          deletable.flatMap((row) => {
            const mongoId = getRowMongoId(row);
            if (!mongoId) return [];
            const title = titleKey ? String(row[titleKey] ?? '').trim().slice(0, 30) : '';
            const name = title ? `「${title}」` : `第 ${dynamicTableData.value.indexOf(row) + 1} 行`;
            return [removeInstance(mongoId).then(() => ({ name, error: undefined as unknown }), (error: unknown) => ({ name, error }))];
          }),
        );
        const expired = results.find((x) => x.error && isSystemAppAuthError(x.error));
        if (expired && handleApiAuthError(expired.error)) return;
        selectedRowIds.value = [];
        await reloadInstanceList();
        showBatchDeleteResult(results);
        return;
      }
      dynamicTableData.value = dynamicTableData.value.filter(
        (row) => !deletableIds.has(Number(row.id)),
      );
      selectedRowIds.value = [];
      if (
        (tablePage.value - 1) * tablePageSize.value >= dynamicTableData.value.length &&
        tablePage.value > 1
      ) {
        tablePage.value -= 1;
      }
      ElMessage.success('已删除选中数据');
    } catch (error) {
      if (handleApiAuthError(error)) return;
      ElMessage.error(extractSystemAppErrorMessage(error));
    }
  }

  async function refreshRows(): Promise<void> {
    if (apiMode.value) {
      await reloadInstanceList();
      selectedRowIds.value = [];
      ElMessage.success('列表已刷新');
      return;
    }
    dynamicTableData.value = buildMockRows();
    selectedRowIds.value = [];
    tablePage.value = 1;
    ElMessage.success('列表已刷新');
  }

  function onToggleColumn(key: string, checked: boolean): void {
    const target = draftColumnSettingItems.value.find((item) => item.key === key);
    if (!target) return;
    target.checked = checked;
    if (!checked) target.fixed = false;
    ensureAtLeastOneColumn(draftColumnSettingItems.value);
  }

  function onColumnFixedChange(key: string, fixed: boolean): void {
    const target = draftColumnSettingItems.value.find((item) => item.key === key);
    if (!target) return;
    target.fixed = fixed;
  }

  function onCheckAllChange(checked: string | number | boolean): void {
    checkAllColumns.value = Boolean(checked);
  }

  function onItemCheckedChange(key: string, checked: string | number | boolean): void {
    onToggleColumn(key, Boolean(checked));
  }

  function onColumnPopoverShow(): void {
    draftColumnSettingItems.value = cloneSettingItems(appliedColumnSettingItems.value);
    draftShowTableBorder.value = showTableBorder.value;
  }

  function cancelColumnSetting(): void {
    draftColumnSettingItems.value = cloneSettingItems(appliedColumnSettingItems.value);
    draftShowTableBorder.value = showTableBorder.value;
    columnSettingOpen.value = false;
  }

  function applyColumnSetting(): void {
    ensureAtLeastOneColumn(draftColumnSettingItems.value);
    appliedColumnSettingItems.value = cloneSettingItems(draftColumnSettingItems.value);
    showTableBorder.value = draftShowTableBorder.value;
    columnSettingOpen.value = false;
  }

  const rightTitle = computed(() => {
    if (selectedNode.value?.kind === 'group') return selectedNode.value.name;
    if (activeColumnName.value) return activeColumnName.value;
    if (selectedFd.value?.title) return selectedFd.value.title;
    if (selectedNode.value?.name) return selectedNode.value.name;
    return '详情';
  });

  watch(
    () => [treeData.value, systemId.value] as const,
    () => {
      const first = firstFormNode(treeData.value);
      selectedNodeId.value = first?.id ?? '';
    },
    { immediate: true, deep: true },
  );

  watch(
    () => selectedNodeId.value,
    () => {
      listLoadedOnce.value = false;
    },
  );

  watch(formContextLoading, (loading) => {
    if (loading) listLoadedOnce.value = false;
  });

  let reloadScheduled = false;

  /**
   * 合并同一 tick 内的多次触发。
   *
   * 列变化、翻页、筛选条件变化可能同时发生（例如换栏目会一次性重置列与页码），
   * 逐个触发就会连发几个请求。直接 await reloadInstanceList 的调用方不走这里，不受影响。
   */
  function scheduleReloadInstanceList(): void {
    if (reloadScheduled) return;
    reloadScheduled = true;
    queueMicrotask(() => {
      reloadScheduled = false;
      reloadInstanceList().catch(() => undefined);
    });
  }

  async function loadMockTableRows(): Promise<void> {
    await waitForUiPaint();
    // 等待两帧期间真实栏目可能已加载完成（apiMode 置真），此时写入会把真实数据覆盖成示例数据
    if (apiMode.value) return;
    dynamicTableData.value = buildMockRows();
    listLoadedOnce.value = true;
  }

  function scheduleMockTableRows(): void {
    loadMockTableRows().catch(() => undefined);
  }

  watch(
    () => dynamicTableColumns.value,
    () => {
      tablePage.value = 1;
      selectedRowIds.value = [];
      if (apiMode.value) {
        listLoadedOnce.value = false;
        scheduleReloadInstanceList();
      } else {
        listLoadedOnce.value = false;
        scheduleMockTableRows();
      }
      const columnMap = new Map(dynamicTableColumns.value.map((item) => [item.key, item] as const));
      const oldSettings = new Map(
        appliedColumnSettingItems.value.map((item) => [item.key, item] as const),
      );
      const buildColumnSettingItem = (
        col: (typeof dynamicTableColumns.value)[number],
        prev?: ColumnSettingItem,
      ): ColumnSettingItem => ({
        key: col.key,
        label: col.label,
        type: col.type,
        checked: prev?.checked ?? true,
        fixed: prev?.fixed ?? false,
        ...(col.enableOptionColor === true ? { enableOptionColor: true as const } : {}),
        ...(col.options?.length ? { options: col.options } : {}),
      });

      let nextApplied: ColumnSettingItem[];
      if (!appliedColumnSettingItems.value.length) {
        nextApplied = dynamicTableColumns.value.map((item) => buildColumnSettingItem(item));
      } else {
        nextApplied = [];
        appliedColumnSettingItems.value.forEach((prev) => {
          const col = columnMap.get(prev.key);
          if (!col) return;
          nextApplied.push(buildColumnSettingItem(col, prev));
        });
        dynamicTableColumns.value.forEach((col) => {
          if (oldSettings.has(col.key)) return;
          nextApplied.push(buildColumnSettingItem(col));
        });
      }
      ensureAtLeastOneColumn(nextApplied, false);
      appliedColumnSettingItems.value = nextApplied;
      draftColumnSettingItems.value = cloneSettingItems(nextApplied);
      const nextSearchDraft: Record<string, string> = {};
      const nextSearchApplied: Record<string, string> = {};
      searchColumns.value.forEach((col) => {
        nextSearchDraft[col.key] = searchDraft.value[col.key] ?? '';
        nextSearchApplied[col.key] = searchApplied.value[col.key] ?? '';
      });
      searchDraft.value = nextSearchDraft;
      searchApplied.value = nextSearchApplied;
      advancedSearchModel.value = pruneAdvancedSearchRecord(advancedSearchModel.value);
      advancedSearchDraft.value = pruneAdvancedSearchRecord(advancedSearchDraft.value);
    },
    { immediate: true },
  );

  /**
   * 取数入参指纹：分页 + 翻译成服务端条件后的筛选状态。
   *
   * 关键词、高级搜索、视图页签、排序现在都由服务端算，改动其中任何一样都必须重新取数。
   * 逐个 watch 容易漏（而且这些操作大多把页码重置为 1，页码本来就是 1 时watch 不会触发），
   * 所以统一比对指纹：内容没变不会重复请求。
   */
  const instanceQuerySignature = computed(() => {
    if (!apiMode.value) return '';
    return JSON.stringify({
      page: tablePage.value,
      perPage: tablePageSize.value,
      query: buildInstanceQueryParams({
        columns: dynamicTableColumns.value,
        advancedSearchFields: advancedSearchFields.value,
        advancedSearchModel: advancedSearchModel.value,
        keyword: searchKeywordApplied.value,
        view: activeTableView.value,
        sortField: tableSortProp.value,
        sortOrder: tableSortOrder.value,
      }),
    });
  });

  watch(instanceQuerySignature, (signature) => {
    if (!apiMode.value || !signature) return;
    scheduleReloadInstanceList();
  });

  watch(
    () => [dynamicTableTotal.value, tablePageSize.value] as const,
    () => {
      const totalPages = Math.max(1, Math.ceil(dynamicTableTotal.value / tablePageSize.value));
      if (tablePage.value > totalPages) {
        tablePage.value = totalPages;
      }
    },
  );

  function onTreeNodeClick(
    data: TreeNode,
    node: { expanded: boolean; expand: () => void; collapse: () => void },
  ) {
    if (data.kind === 'group') {
      if (node.expanded) node.collapse();
      else node.expand();
      return;
    }
    selectedNodeId.value = data.id;
  }

  onMounted(() => {
    systemListStore.fetchAccessibleList().catch(() => undefined);
  });

  return {
    currentSystem,
    treeData,
    displayTitle,
    selectedNodeId,
    hasSystemId,
    selectedNode,
    selectedFd,
    isFlowFormColumn,
    tablePage,
    tablePageSize,
    activeTableView,
    tableViewCounts,
    draftRows,
    selectedRowIds,
    rowDialogVisible,
    rowDialogLoading,
    rowDialogMode,
    rowDialogIsDraft,
    rowDialogTitle,
    rowDialogReadonly,
    showSubmitButton,
    showDraftButton,
    rowDialogHasWritableField,
    runtimeDialogModel,
    runtimeDialogModelReady,
    rowDialogRuntimeScope,
    rowDialogUsesFormRuntime,
    advancedSearchFields,
    advancedSearchDraft,
    advancedSearchActiveCount,
    syncAdvancedSearchDraft,
    applyAdvancedSearchFromPanel,
    resetAdvancedSearchPanel,
    searchKeywordDraft,
    dynamicTableRows,
    shownColumns,
    shownColumnOrderKey,
    appliedColumnSettingItems,
    draftColumnSettingItems,
    checkAllColumns,
    columnSettingOpen,
    draftShowTableBorder,
    tableBorderEnabled,
    dynamicTableTotal,
    formatDisplayValueByColumn,
    rightTitle,
    treeLoading,
    formContextLoading,
    listLoading,
    listLoadedOnce,
    pageContentLoading,
    publishAccessDenied,
    showColumnAccessDenied,
    isRuntimeLeafSelected,
    canCreateByPublish,
    canReadByPublish,
    canMutateByPublish,
    apiMode,
    runtimeMode,
    onTreeNodeClick,
    setActiveTableView,
    tableSortProp,
    tableSortOrder,
    setTableSort,
    clearTableSort,
    getRowStatus,
    canDeleteRow,
    canEditRow,
    initiatorHeldStatusOf,
    approvalCellsOf,
    onSearchDynamicTable,
    onResetDynamicTableSearch,
    addRow,
    openBatchPrint,
    batchPrintVisible,
    batchDeleteRows,
    refreshRows,
    onColumnPopoverShow,
    onCheckAllChange,
    onItemCheckedChange,
    onColumnFixedChange,
    cancelColumnSetting,
    applyColumnSetting,
    onSelectionChange,
    openEditRowDialog,
    openViewRowDialog,
    deleteRow,
    deleteDraftRow,
    getDraftRowTitle,
    getDraftRowSummary,
    getDraftSavedTime,
    closeRowDialog,
    setRowDialogValidate,
    submitRowDialog,
    submitDraftRowDialog,
    currentSystemId,
    currentColumnId,
    loadSubformLines,
    loadRowRuntimeModel,
    loadInstanceDetail,
    getRowMongoId,
    patchInstance, // jdy2: export patchInstance
    editingMongoInstanceId, // jdy2: export editingMongoInstanceId
    createLockedByRule: computed(
      () => (effectiveAccess.value as { create_locked?: boolean } | null)?.create_locked === true,
    ), // jdy2: docgen create lock
    instanceQuerySignature, // jdy2-z1: export query signature
    createInstance,
  };
}

export type SystemManagePageApi = ReturnType<typeof useSystemManagePage>;
