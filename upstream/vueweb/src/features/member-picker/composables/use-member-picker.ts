import { computed, reactive, toRefs, watch } from 'vue';
import {
  canNewlySelectMember,
  fetchMemberList,
  fetchMemberPickerData,
  queryFilteredMembers,
  resolvePickerMembersByIds,
  syncMemberPickerCache,
} from '../service/member-api';
import type {
  MemberId,
  MemberPickerResult,
  OpenMemberPickerOptions,
  PickerMember,
  PickerOrgNode,
} from '../types';
import { toMemberPickerRow } from '../types';

export class MemberPickerCancelledError extends Error {
  constructor() {
    super('Member picker cancelled');
    this.name = 'MemberPickerCancelledError';
  }
}

/** ------------------------------------------------------------------ */
/** 状态结构（集中管理）                                                */
/** ------------------------------------------------------------------ */

/** 列表查询条件 */
export interface MemberPickerQueryState {
  orgId: string | null;
  keyword: string;
  page: number;
  pageSize: number;
}

/** 分页列表结果 */
export interface MemberPickerListState {
  members: PickerMember[];
  total: number;
  loading: boolean;
}

/**
 * MemberPicker 完整状态
 *
 * - `selectedIds` 为选中唯一真相源
 * - `selectedMembers` 由 selectedIds + memberPool 计算得出
 * - `list` 由 query（orgId / keyword / page）驱动刷新
 */
export interface MemberPickerState {
  /** 弹框可见性 */
  visible: boolean;
  /** 弹框标题 */
  title: string;
  /** 组织树 */
  orgTree: PickerOrgNode[];
  /** 成员候选池（初始化加载） */
  memberPool: PickerMember[];
  /** 回显补全：不在候选池中的已选成员 */
  selectedMembersExtra: PickerMember[];
  /** 接口查询参数（各业务场景传入） */
  queryParams: OpenMemberPickerOptions['params'];
  /** 自定义范围成员快照（配置阶段保存的 id/name，用于补全候选池） */
  scopeMembers: PickerMember[];
  /** 筛选 & 分页条件 */
  query: MemberPickerQueryState;
  /** 当前页成员列表 */
  list: MemberPickerListState;
  /** 已选成员 ID（唯一真相源，顺序即展示顺序） */
  selectedIds: MemberId[];
  /** 自定义可选范围成员 ID；null 表示不限制 */
  allowedMemberIds: MemberId[] | null;
  /** 部门联动等场景下的裁剪组织树；null 表示使用完整组织树 */
  scopeOrgTree: PickerOrgNode[] | null;
  /** 最大可选人数；null 表示不限制 */
  maxSelection: number | null;
  /** 只读查看模式 */
  readonly: boolean;
  /** 冻结成员可展示、可取消，不可新选 */
  blockFrozenSelection: boolean;
  conditionMode: boolean;
  showUnfilled: boolean;
  includeEmpty: boolean;
}

function createInitialState(): MemberPickerState {
  return {
    visible: false,
    title: '选择成员',
    orgTree: [],
    memberPool: [],
    selectedMembersExtra: [],
    queryParams: undefined,
    scopeMembers: [],
    query: {
      orgId: null,
      keyword: '',
      page: 1,
      pageSize: 10,
    },
    list: {
      members: [],
      total: 0,
      loading: false,
    },
    selectedIds: [],
    allowedMemberIds: null,
    scopeOrgTree: null,
    maxSelection: null,
    readonly: false,
    blockFrozenSelection: false,
    conditionMode: false,
    showUnfilled: false,
    includeEmpty: false,
  };
}

/** ------------------------------------------------------------------ */
/** 核心 Store 工厂（可复用）                                           */
/** ------------------------------------------------------------------ */

export function createMemberPickerStore() {
  const state = reactive<MemberPickerState>(createInitialState());

  /** 成员 ID → 成员对象（回显补全 + 候选池；同 id 以候选池为准，避免空部门等残缺回显覆盖列表数据） */
  const memberMap = computed(() => {
    const map = new Map<MemberId, PickerMember>();
    [...state.selectedMembersExtra, ...state.memberPool].forEach((member) => {
      map.set(member.id, member);
    });
    return map;
  });

  /** 已选 ID 集合，O(1) 判断 */
  const selectedIdSet = computed(() => new Set(state.selectedIds));

  /** 已选成员完整列表（与 selectedIds 顺序一致） */
  const selectedMembers = computed(() =>
    state.selectedIds
      .map((id) => memberMap.value.get(id))
      .filter((member): member is PickerMember => Boolean(member)),
  );

  /** 当前筛选条件下的全部成员（不分页） */
  function getFilteredMembers(): PickerMember[] {
    return queryFilteredMembers({
      orgId: state.query.orgId,
      keyword: state.query.keyword,
      allowedMemberIds: state.allowedMemberIds,
    });
  }

  function selectableFilteredMembers(): PickerMember[] {
    return getFilteredMembers().filter((member) =>
      canNewlySelectMember(member, state.blockFrozenSelection),
    );
  }

  /** 当前筛选结果是否已全部选中（冻结禁选时不把冻结成员算进“全部”） */
  const isAllFilteredChecked = computed(() => {
    const filtered = selectableFilteredMembers();
    if (!filtered.length) return false;
    return filtered.every((member) => selectedIdSet.value.has(member.id));
  });

  /** 当前筛选结果是否部分选中 */
  const isAllFilteredIndeterminate = computed(() => {
    const filtered = selectableFilteredMembers();
    if (!filtered.length) return false;
    const checkedCount = filtered.filter((member) => selectedIdSet.value.has(member.id)).length;
    return checkedCount > 0 && checkedCount < filtered.length;
  });

  const showSelectAllFiltered = computed(() => state.maxSelection !== 1);

  /** 刷新成员列表（org 切换 / 搜索 / 分页均调用） */
  async function refreshMemberList() {
    state.list.loading = true;
    try {
      const result = await fetchMemberList({
        orgId: state.query.orgId,
        keyword: state.query.keyword,
        page: state.query.page,
        pageSize: state.query.pageSize,
        allowedMemberIds: state.allowedMemberIds,
      });
      state.list.members = result.list;
      state.list.total = result.total;
      // 分页结果并入候选池，保证勾选后能解析完整成员对象
      const pool = new Map(state.memberPool.map((m) => [m.id, m]));
      result.list.forEach((m) => pool.set(m.id, m));
      state.memberPool = Array.from(pool.values());
    } finally {
      state.list.loading = false;
    }
  }

  function isMemberSelected(memberId: MemberId) {
    return selectedIdSet.value.has(memberId);
  }

  /** 选中成员（受 maxSelection 约束） */
  function selectMember(memberId: MemberId) {
    if (state.readonly) return;
    if (!canNewlySelectMember(memberMap.value.get(memberId), state.blockFrozenSelection)) return;
    if (state.maxSelection === 1) {
      state.selectedIds = [memberId];
      return;
    }
    if (selectedIdSet.value.has(memberId)) return;
    if (
      state.maxSelection !== null &&
      state.maxSelection > 0 &&
      state.selectedIds.length >= state.maxSelection
    ) {
      return;
    }
    state.selectedIds.push(memberId);
  }

  /** 取消选中成员 */
  function deselectMember(memberId: MemberId) {
    if (state.readonly) return;
    state.selectedIds = state.selectedIds.filter((id) => id !== memberId);
  }

  /** 切换单个成员选中状态 */
  function toggleMember(memberId: MemberId, checked: boolean) {
    if (checked) {
      selectMember(memberId);
      return;
    }
    deselectMember(memberId);
  }

  /** 全选 / 取消全选当前筛选结果（跨分页） */
  function toggleSelectAllFiltered(checked: boolean) {
    if (state.readonly) return;
    const filtered = getFilteredMembers();
    const selectable = selectableFilteredMembers();
    const filteredIds = filtered.map((member) => member.id);
    if (!checked) {
      if (!filteredIds.length) return;
      const filteredIdSet = new Set(filteredIds);
      state.selectedIds = state.selectedIds.filter((id) => !filteredIdSet.has(id));
      return;
    }
    const selectableIds = selectable.map((member) => member.id);
    if (!selectableIds.length) return;

    if (state.maxSelection === 1) {
      state.selectedIds = [selectableIds[0]];
      return;
    }

    const merged = new Set([...state.selectedIds, ...selectableIds]);
    let next = [...merged];
    if (state.maxSelection !== null && state.maxSelection > 0) {
      next = next.slice(0, state.maxSelection);
    }
    state.selectedIds = next;

    const pool = new Map(state.memberPool.map((member) => [member.id, member]));
    filtered.forEach((member) => pool.set(member.id, member));
    state.memberPool = Array.from(pool.values());
  }

  /** 从已选列表移除单个成员 */
  function removeSelected(memberId: MemberId) {
    deselectMember(memberId);
  }

  /** 清空已选 */
  function clearSelected() {
    state.selectedIds = [];
  }

  /** 切换组织（重置页码并刷新列表） */
  function setSelectedOrgId(orgId: string | null) {
    state.query.orgId = orgId;
    state.query.page = 1;
    refreshMemberList().catch(() => undefined);
  }

  function setKeyword(keyword: string) {
    state.query.keyword = keyword;
    state.query.page = 1;
    refreshMemberList().catch(() => undefined);
  }

  function setPage(page: number) {
    state.query.page = page;
    refreshMemberList().catch(() => undefined);
  }

  function setPageSize(pageSize: number) {
    state.query.pageSize = pageSize;
    state.query.page = 1;
    refreshMemberList().catch(() => undefined);
  }

  function resetQuery() {
    state.query.orgId = null;
    state.query.keyword = '';
    state.query.page = 1;
    state.query.pageSize = 10;
    state.list.members = [];
    state.list.total = 0;
    state.list.loading = false;
  }

  function resetSelection() {
    state.selectedIds = [];
    state.selectedMembersExtra = [];
    state.scopeMembers = [];
    state.allowedMemberIds = null;
    state.scopeOrgTree = null;
    state.maxSelection = null;
    state.readonly = false;
    state.blockFrozenSelection = false;
    state.conditionMode = false;
    state.showUnfilled = false;
    state.includeEmpty = false;
  }

  function resetAll() {
    resetQuery();
    resetSelection();
  }

  function setIncludeEmpty(value: boolean) {
    state.includeEmpty = value;
  }

  function getSelectionResult(): MemberPickerResult {
    const ids = [...state.selectedIds];
    const members = resolvePickerMembersByIds(ids, state.memberPool, state.selectedMembersExtra);
    return { ids, members, includeEmpty: state.includeEmpty };
  }

  return {
    state,
    ...toRefs(state),
    memberMap,
    selectedIdSet,
    selectedMembers,
    isAllFilteredChecked,
    isAllFilteredIndeterminate,
    showSelectAllFiltered,
    isPageAllChecked: isAllFilteredChecked,
    isPageIndeterminate: isAllFilteredIndeterminate,
    refreshMemberList,
    isMemberSelected,
    selectMember,
    deselectMember,
    toggleMember,
    togglePageSelectAll: toggleSelectAllFiltered,
    toggleSelectAllFiltered,
    removeSelected,
    clearSelected,
    setSelectedOrgId,
    setKeyword,
    setPage,
    setPageSize,
    setIncludeEmpty,
    resetQuery,
    resetSelection,
    resetAll,
    getSelectionResult,
  };
}

export type MemberPickerStore = ReturnType<typeof createMemberPickerStore>;

/** ------------------------------------------------------------------ */
/** 全局单例（命令式弹框）                                              */
/** ------------------------------------------------------------------ */

const globalStore = createMemberPickerStore();

let pendingResolve: ((result: MemberPickerResult) => void) | null = null;
let pendingReject: ((reason: unknown) => void) | null = null;

function resetPending() {
  pendingResolve = null;
  pendingReject = null;
}

function resolveInitialSelectedIds(options: OpenMemberPickerOptions): MemberId[] {
  if (options.selectedIds?.length) return [...options.selectedIds];
  if (options.selectedMembers?.length) {
    return options.selectedMembers.map((member) => member.id);
  }
  return [];
}

function settlePendingPicker() {
  if (!pendingResolve && !pendingReject) return;
  if (globalStore.state.readonly) {
    pendingResolve?.(globalStore.getSelectionResult());
  } else {
    pendingReject?.(new MemberPickerCancelledError());
  }
  resetPending();
}

function closeAsCancel() {
  settlePendingPicker();
  globalStore.state.visible = false;
  globalStore.resetAll();
}

watch(
  () => globalStore.state.visible,
  (visible, prevVisible) => {
    if (prevVisible && !visible) {
      // Same-tick reopen: visible is already true again; do not cancel the new open.
      if (globalStore.state.visible) return;
      settlePendingPicker();
      globalStore.resetAll();
    }
  },
);

/** 将配置阶段的范围成员快照并入候选池（去重，保留接口成员优先） */
function mergeScopeMembersIntoPool(
  members: PickerMember[],
  scopeMembers: PickerMember[] | undefined,
): PickerMember[] {
  if (!scopeMembers?.length) return members;
  const map = new Map<MemberId, PickerMember>();
  members.forEach((member) => map.set(member.id, member));
  scopeMembers.forEach((member) => {
    if (!map.has(member.id)) map.set(member.id, member);
  });
  return [...map.values()];
}

/**
 * 按 allowedMemberIds 收窄候选。
 * - undefined：不限制
 * - []：明确限制为空（自定义未配置 / 部门未选）
 * - 非空数组：仅保留这些 ID
 */
function filterPoolByAllowedIds(
  members: PickerMember[],
  allowedMemberIds: MemberId[] | undefined,
): PickerMember[] {
  if (allowedMemberIds === undefined) return members;
  const allowed = new Set(allowedMemberIds);
  return members.filter((member) => allowed.has(member.id));
}

/**
 * 加载全局弹框数据（组织树 + 候选池种子 + 首屏列表）。
 * 依据 scopeMembers / allowedMemberIds 收窄候选，并同步到列表查询缓存；失败也保持弹框打开。
 */
async function loadGlobalPickerData() {
  globalStore.state.list.loading = true;
  try {
    const { orgTree, members } = await fetchMemberPickerData(globalStore.state.queryParams);
    const merged = mergeScopeMembersIntoPool(members, globalStore.state.scopeMembers);
    // state.allowedMemberIds：null=不限制 → undefined；[]=空；非空=仅这些
    const scoped = filterPoolByAllowedIds(merged, globalStore.state.allowedMemberIds ?? undefined);
    const displayTree = globalStore.state.scopeOrgTree ?? orgTree;
    globalStore.state.orgTree = displayTree;
    globalStore.state.memberPool = scoped;
    syncMemberPickerCache({ orgTree: displayTree, members: scoped });
  } catch {
    globalStore.state.orgTree = globalStore.state.scopeOrgTree ?? [];
    globalStore.state.memberPool = [];
    syncMemberPickerCache({ orgTree: globalStore.state.orgTree, members: [] });
  } finally {
    globalStore.state.list.loading = false;
  }

  if (globalStore.state.orgTree.length) {
    globalStore.setSelectedOrgId(globalStore.state.orgTree[0].id);
    return;
  }
  await globalStore.refreshMemberList().catch(() => undefined);
}

/** 命令式打开全局选人弹框：先弹出，再异步加载数据（避免点击后长时间无响应） */
export async function openMemberPicker(
  options: OpenMemberPickerOptions = {},
): Promise<MemberPickerResult> {
  closeAsCancel();

  globalStore.state.queryParams = options.params;
  globalStore.state.title = options.title ?? '选择成员';
  globalStore.state.orgTree = [];
  globalStore.state.memberPool = [];
  globalStore.state.selectedIds = resolveInitialSelectedIds(options);
  globalStore.state.selectedMembersExtra = [...(options.selectedMembers ?? [])];
  globalStore.state.scopeMembers = [...(options.scopeMembers ?? [])];
  globalStore.state.scopeOrgTree = options.scopeOrgTree ?? null;
  // undefined = 不限制（存 null）；数组（含空数组）= 严格按范围限制
  globalStore.state.allowedMemberIds =
    options.allowedMemberIds !== undefined ? [...options.allowedMemberIds] : null;
  globalStore.state.maxSelection =
    options.maxSelection !== undefined && options.maxSelection > 0
      ? Math.floor(options.maxSelection)
      : null;
  globalStore.state.readonly = Boolean(options.readonly);
  globalStore.state.blockFrozenSelection = options.blockFrozenSelection === true;
  globalStore.state.conditionMode = options.conditionMode === true;
  globalStore.state.showUnfilled = options.showUnfilled === true;
  globalStore.state.includeEmpty = options.includeEmpty === true;
  globalStore.resetQuery();
  globalStore.state.visible = true;

  const promise = new Promise<MemberPickerResult>((resolve, reject) => {
    pendingResolve = resolve;
    pendingReject = reject;
  });

  loadGlobalPickerData().catch(() => undefined);

  return promise;
}

export function confirmMemberPicker() {
  pendingResolve?.(globalStore.getSelectionResult());
  resetPending();
  globalStore.state.visible = false;
  globalStore.resetAll();
}

export function cancelMemberPicker() {
  closeAsCancel();
}

/** 业务页调用：命令式打开选人弹框 */
export function useMemberPicker() {
  return {
    open: openMemberPicker,
    MemberPickerCancelledError,
  };
}

/** index.vue 绑定弹框状态与交互（唯一数据入口） */
export function useMemberPickerDialog() {
  const store = globalStore;

  const selectedOrgId = computed({
    get: () => store.state.query.orgId ?? '',
    set: (value: string) => store.setSelectedOrgId(value || null),
  });

  const keyword = computed({
    get: () => store.state.query.keyword,
    set: (value: string) => store.setKeyword(value),
  });

  const page = computed({
    get: () => store.state.query.page,
    set: (value: number) => store.setPage(value),
  });

  const pageSize = computed({
    get: () => store.state.query.pageSize,
    set: (value: number) => store.setPageSize(value),
  });

  const pageMembers = computed(() => store.state.list.members);
  const pageTotal = computed(() => store.state.list.total);
  const listLoading = computed(() => store.state.list.loading);

  const tableMembers = computed(() => pageMembers.value.map(toMemberPickerRow));
  const panelMembers = computed(() => store.selectedMembers.value.map(toMemberPickerRow));
  const showSelectAllFiltered = computed(() => store.state.maxSelection !== 1);

  return {
    visible: store.visible,
    title: store.title,
    readonly: store.readonly,
    blockFrozenSelection: store.blockFrozenSelection,
    orgTree: store.orgTree,
    selectedOrgId,
    keyword,
    page,
    pageSize,
    pageMembers,
    pageTotal,
    listLoading,
    tableMembers,
    panelMembers,
    selectedIds: store.selectedIds,
    selectedMembers: store.selectedMembers,
    conditionMode: store.conditionMode,
    showUnfilled: store.showUnfilled,
    includeEmpty: store.includeEmpty,
    isAllFilteredChecked: store.isAllFilteredChecked,
    isAllFilteredIndeterminate: store.isAllFilteredIndeterminate,
    showSelectAllFiltered,
    isPageAllChecked: store.isAllFilteredChecked,
    isPageIndeterminate: store.isAllFilteredIndeterminate,
    setSelectedOrgId: store.setSelectedOrgId,
    setKeyword: store.setKeyword,
    setPage: store.setPage,
    setPageSize: store.setPageSize,
    setIncludeEmpty: store.setIncludeEmpty,
    toggleMember: store.toggleMember,
    togglePageSelectAll: store.toggleSelectAllFiltered,
    toggleSelectAllFiltered: store.toggleSelectAllFiltered,
    removeSelected: store.removeSelected,
    clearSelected: store.clearSelected,
    confirm: confirmMemberPicker,
    cancel: cancelMemberPicker,
  };
}

/** 独立实例（非全局弹框场景复用） */
export function useMemberPickerStore() {
  return createMemberPickerStore();
}
