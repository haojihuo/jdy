import { computed, reactive, toRefs } from 'vue';
import {
  DEPARTMENT_PARENT_SCOPE_UNRESOLVED_HINT,
  applyDepartmentFieldRules,
  fetchDepartmentPickerData,
  flattenDepartmentTree,
  isNewDepartmentSelectionAllowed,
  resolveDepartmentsByIds,
} from '../service/department-api';
import type {
  DepartmentId,
  DepartmentPickerResult,
  OpenDepartmentPickerOptions,
  PickerDepartment,
  PickerDepartmentNode,
} from '../types';
import {
  buildDescendantIdMap,
  isCoveredBySelectedAncestor,
  pruneCoveredDepartmentIds,
} from '../utils/dept-descendant';

export class DepartmentPickerCancelledError extends Error {
  constructor() {
    super('Department picker cancelled');
    this.name = 'DepartmentPickerCancelledError';
  }
}

export interface DepartmentPickerState {
  visible: boolean;
  title: string;
  multiple: boolean;
  maxSelection: number | null;
  allowSelectParent: boolean;
  /** 受限范围下无法定位当前主部门。与范围内没有可选项不同。 */
  scopeUnresolved: boolean;
  selectionHint: string;
  tree: PickerDepartmentNode[];
  flat: PickerDepartment[];
  selectedExtra: PickerDepartment[];
  keyword: string;
  selectedIds: DepartmentId[];
  queryParams: OpenDepartmentPickerOptions['params'];
  conditionMode: boolean;
  showUnfilled: boolean;
  showIncludeSubDepts: boolean;
  includeEmpty: boolean;
  includeSubDepts: boolean;
}

function createInitialState(): DepartmentPickerState {
  return {
    visible: false,
    title: '选择部门',
    multiple: false,
    maxSelection: null,
    allowSelectParent: true,
    scopeUnresolved: false,
    selectionHint: '',
    tree: [],
    flat: [],
    selectedExtra: [],
    keyword: '',
    selectedIds: [],
    queryParams: undefined,
    conditionMode: false,
    showUnfilled: false,
    showIncludeSubDepts: false,
    includeEmpty: false,
    includeSubDepts: false,
  };
}

export function createDepartmentPickerStore() {
  const state = reactive<DepartmentPickerState>(createInitialState());

  const departmentMap = computed(() => {
    const map = new Map<DepartmentId, PickerDepartment>();
    [...state.flat, ...state.selectedExtra].forEach((dept) => map.set(dept.id, dept));
    return map;
  });

  const descendantIdMap = computed(() => buildDescendantIdMap(state.tree));

  const selectedIdSet = computed(() => new Set(state.selectedIds));

  const selectedDepartments = computed(() =>
    state.selectedIds
      .map((id) => departmentMap.value.get(id))
      .filter((dept): dept is PickerDepartment => Boolean(dept)),
  );

  const filteredTree = computed(() => {
    const tokens = state.keyword.trim().toLowerCase().split(/\s+/).filter(Boolean);
    if (!tokens.length) return state.tree;

    const filterNodes = (nodes: PickerDepartmentNode[]): PickerDepartmentNode[] => {
      const out: PickerDepartmentNode[] = [];
      for (const node of nodes) {
        const children = node.children?.length ? filterNodes(node.children) : [];
        const name = node.name.toLowerCase();
        const selfMatch = tokens.every((token) => name.includes(token));
        if (selfMatch || children.length) {
          out.push({
            ...node,
            children: children.length ? children : undefined,
          });
        }
      }
      return out;
    };
    return filterNodes(state.tree);
  });

  const selectableIds = computed(() =>
    state.flat
      .filter((dept) => isNewDepartmentSelectionAllowed(state.tree, dept.id))
      .map((dept) => dept.id),
  );

  const isAllSelected = computed(() => {
    const ids = selectableIds.value;
    return ids.length > 0 && ids.every((id) => isEffectivelySelected(id));
  });

  function isCovered(id: DepartmentId): boolean {
    return (
      state.includeSubDepts &&
      isCoveredBySelectedAncestor(id, state.selectedIds, descendantIdMap.value)
    );
  }

  function isEffectivelySelected(id: DepartmentId): boolean {
    return selectedIdSet.value.has(id) || isCovered(id);
  }

  function isSelected(id: DepartmentId) {
    return isEffectivelySelected(id);
  }

  function isNodeDisabled(node: PickerDepartmentNode) {
    return Boolean(node.disabled) || isCovered(node.id);
  }

  function pruneCovered(): void {
    if (!state.includeSubDepts) return;
    state.selectedIds = pruneCoveredDepartmentIds(state.selectedIds, descendantIdMap.value);
  }

  function selectDepartment(id: DepartmentId) {
    if (!isNewDepartmentSelectionAllowed(state.tree, id) || isCovered(id)) return;
    if (state.maxSelection === 1 || !state.multiple) {
      state.selectedIds = [id];
      return;
    }
    if (selectedIdSet.value.has(id)) return;
    if (
      state.maxSelection !== null &&
      state.maxSelection > 0 &&
      state.selectedIds.length >= state.maxSelection
    ) {
      return;
    }
    state.selectedIds.push(id);
    pruneCovered();
  }

  function deselectDepartment(id: DepartmentId) {
    state.selectedIds = state.selectedIds.filter((item) => item !== id);
  }

  function toggleDepartment(id: DepartmentId, checked?: boolean) {
    const next = checked === undefined ? !selectedIdSet.value.has(id) : checked;
    if (next) {
      selectDepartment(id);
      return;
    }
    deselectDepartment(id);
  }

  function removeSelected(id: DepartmentId) {
    deselectDepartment(id);
  }

  function clearSelected() {
    state.selectedIds = [];
  }

  function setSelectAll(checked: boolean) {
    if (!state.multiple) return;
    if (!checked) {
      state.selectedIds = [];
      return;
    }
    if (state.scopeUnresolved) return;
    let ids = [...selectableIds.value];
    if (state.maxSelection !== null && state.maxSelection > 0) {
      ids = ids.slice(0, state.maxSelection);
    }
    state.selectedIds = ids;
    pruneCovered();
  }

  function setIncludeSubDepts(value: boolean) {
    state.includeSubDepts = value;
    pruneCovered();
  }

  function setKeyword(keyword: string) {
    state.keyword = keyword;
  }

  function resetAll() {
    Object.assign(state, createInitialState());
  }

  function getSelectionResult(): DepartmentPickerResult {
    const ids = [...state.selectedIds];
    const departments = resolveDepartmentsByIds(ids, state.flat, state.selectedExtra);
    return {
      ids,
      departments,
      includeEmpty: state.includeEmpty,
      includeSubDepts: state.includeSubDepts,
    };
  }

  return {
    state,
    ...toRefs(state),
    departmentMap,
    selectedIdSet,
    selectedDepartments,
    filteredTree,
    isAllSelected,
    isSelected,
    isNodeDisabled,
    selectDepartment,
    deselectDepartment,
    toggleDepartment,
    removeSelected,
    clearSelected,
    setSelectAll,
    setIncludeSubDepts,
    setKeyword,
    resetAll,
    getSelectionResult,
  };
}

export type DepartmentPickerStore = ReturnType<typeof createDepartmentPickerStore>;

const globalStore = createDepartmentPickerStore();

let pendingResolve: ((result: DepartmentPickerResult) => void) | null = null;
let pendingReject: ((reason: unknown) => void) | null = null;

function resetPending() {
  pendingResolve = null;
  pendingReject = null;
}

function resolveInitialSelectedIds(options: OpenDepartmentPickerOptions): DepartmentId[] {
  if (options.selectedIds?.length) return [...options.selectedIds];
  if (options.selectedDepartments?.length) {
    return options.selectedDepartments.map((dept) => dept.id);
  }
  return [];
}

function closeAsCancel() {
  if (globalStore.state.visible) {
    pendingReject?.(new DepartmentPickerCancelledError());
    resetPending();
    globalStore.state.visible = false;
  }
  globalStore.resetAll();
}

/** 命令式打开全局选部门弹框 */
export async function openDepartmentPicker(
  options: OpenDepartmentPickerOptions = {},
): Promise<DepartmentPickerResult> {
  closeAsCancel();

  const multiple = options.multiple === true;
  let maxSelection: number | null = 1;
  if (multiple) {
    maxSelection =
      options.maxSelection !== undefined && options.maxSelection > 0
        ? Math.floor(options.maxSelection)
        : null;
  }

  const { tree } = await fetchDepartmentPickerData(options.params);
  const applied = applyDepartmentFieldRules({
    tree,
    scope: options.scope ?? 'all',
    currentDepartmentId: options.currentDepartmentId,
    allowSelectParent: options.allowSelectParent !== false,
  });
  const withParentRule = applied.tree;

  globalStore.state.queryParams = options.params;
  globalStore.state.scopeUnresolved = applied.unresolved;
  globalStore.state.selectionHint = applied.unresolved
    ? DEPARTMENT_PARENT_SCOPE_UNRESOLVED_HINT
    : '';
  globalStore.state.tree = withParentRule;
  globalStore.state.flat = flattenDepartmentTree(withParentRule);
  globalStore.state.title = options.title ?? '选择部门';
  globalStore.state.multiple = multiple;
  globalStore.state.maxSelection = maxSelection;
  globalStore.state.allowSelectParent = options.allowSelectParent !== false;
  globalStore.state.selectedIds = resolveInitialSelectedIds(options);
  globalStore.state.selectedExtra = [...(options.selectedDepartments ?? [])];
  globalStore.state.keyword = '';
  globalStore.state.conditionMode = options.conditionMode === true;
  globalStore.state.showUnfilled = options.showUnfilled === true;
  globalStore.state.showIncludeSubDepts = options.showIncludeSubDepts === true;
  globalStore.state.includeEmpty = options.includeEmpty === true;
  globalStore.state.includeSubDepts = options.includeSubDepts === true;
  if (globalStore.state.includeSubDepts) {
    globalStore.state.selectedIds = pruneCoveredDepartmentIds(
      globalStore.state.selectedIds,
      buildDescendantIdMap(globalStore.state.tree),
    );
  }

  return new Promise<DepartmentPickerResult>((resolve, reject) => {
    pendingResolve = resolve;
    pendingReject = reject;
    globalStore.state.visible = true;
  });
}

export function confirmDepartmentPicker() {
  pendingResolve?.(globalStore.getSelectionResult());
  resetPending();
  globalStore.state.visible = false;
  globalStore.resetAll();
}

export function cancelDepartmentPicker() {
  closeAsCancel();
}

export function useDepartmentPicker() {
  return {
    open: openDepartmentPicker,
    DepartmentPickerCancelledError,
  };
}

export function useDepartmentPickerDialog() {
  const store = globalStore;

  const keyword = computed({
    get: () => store.state.keyword,
    set: (value: string) => store.setKeyword(value),
  });

  return {
    visible: store.visible,
    title: store.title,
    multiple: store.multiple,
    maxSelection: store.maxSelection,
    keyword,
    filteredTree: store.filteredTree,
    selectionHint: store.selectionHint,
    selectedIds: store.selectedIds,
    selectedDepartments: store.selectedDepartments,
    isSelected: store.isSelected,
    isNodeDisabled: store.isNodeDisabled,
    toggleDepartment: store.toggleDepartment,
    removeSelected: store.removeSelected,
    clearSelected: store.clearSelected,
    setKeyword: store.setKeyword,
    conditionMode: store.conditionMode,
    showUnfilled: store.showUnfilled,
    showIncludeSubDepts: store.showIncludeSubDepts,
    isAllSelected: store.isAllSelected,
    setSelectAll: store.setSelectAll,
    setIncludeSubDepts: store.setIncludeSubDepts,
    includeEmpty: store.includeEmpty,
    includeSubDepts: store.includeSubDepts,
    confirm: confirmDepartmentPicker,
    cancel: cancelDepartmentPicker,
  };
}

export function useDepartmentPickerStore() {
  return createDepartmentPickerStore();
}
