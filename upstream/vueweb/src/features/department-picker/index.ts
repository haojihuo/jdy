export type {
  DepartmentId,
  DepartmentPickerData,
  DepartmentPickerQueryParams,
  DepartmentPickerResult,
  DepartmentPickerScope,
  OpenDepartmentPickerOptions,
  PickerDepartment,
  PickerDepartmentNode,
} from './types';

export {
  DEFAULT_DEPARTMENT_TREE,
  DEPARTMENT_PARENT_SCOPE_UNRESOLVED_HINT,
  applyAllowSelectParent,
  applyDepartmentFieldRules,
  resolveScopedDepartmentTree,
  restrictParentDepartments,
  fetchDepartmentPickerData,
  filterDepartmentTreeByScope,
  flattenDepartmentTree,
  flattenSelectableDepartmentNodes,
  resolveDepartmentsByIds,
} from './service/department-api';

export {
  DepartmentPickerCancelledError,
  cancelDepartmentPicker,
  confirmDepartmentPicker,
  createDepartmentPickerStore,
  openDepartmentPicker,
  useDepartmentPicker,
  useDepartmentPickerDialog,
  useDepartmentPickerStore,
} from './composables/use-department-picker';

export type {
  DepartmentPickerState,
  DepartmentPickerStore,
} from './composables/use-department-picker';

export { default as DepartmentPicker } from './index.vue';
