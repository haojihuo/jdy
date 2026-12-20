<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Search } from '@element-plus/icons-vue';
import {
  DepartmentPickerCancelledError,
  type PickerDepartment,
  fetchDepartmentPickerData,
  openDepartmentPicker,
} from '@/features/department-picker';
import {
  type DepartmentFieldRef,
  buildDepartmentPickerOpenOptions,
  departmentAvatarChar,
  departmentAvatarColor,
  normalizeDepartmentFieldValue,
  normalizeDepartmentMultiValue,
  resolveCurrentDepartmentRef,
  resolveDepartmentFieldScope,
  retainAllowedDepartments,
} from '../../utils/department-field-utils';
import { useOrgDefaultInitialization } from '../../utils/org-default-initialization';

defineOptions({ name: 'DepartmentFieldView' });

const props = withDefaults(
  defineProps<{
    specialSettings?: Record<string, unknown>;
    modelValue?: unknown;
    readonly?: boolean;
    multiple?: boolean;
    variant?: 'default' | 'runtime-bare';
  }>(),
  {
    specialSettings: () => ({}),
    modelValue: null,
    readonly: false,
    multiple: false,
    variant: 'default',
  },
);

const emit = defineEmits<{
  'update:modelValue': [value: DepartmentFieldRef | DepartmentFieldRef[] | null];
}>();

const popoverVisible = ref(false);
const dropdownKeyword = ref('');
const candidatePool = ref<PickerDepartment[]>([]);
const poolLoading = ref(false);
const currentDepartmentId = ref<string | null>(null);
const parentScopeUnresolved = ref(false);
const parentScopeHint = ref('');
const beginDefaultInitialization = useOrgDefaultInitialization();
let loadVersion = 0;
let modelVersion = 0;
watch(
  () => props.modelValue,
  () => {
    modelVersion += 1;
  },
  { flush: 'sync', deep: true },
);
onBeforeUnmount(() => {
  loadVersion += 1;
});

const buttonLabel = computed(() => {
  const custom = String(props.specialSettings?.buttonText ?? '').trim();
  return custom || '选择部门';
});

const selectedSingle = computed(() =>
  props.multiple ? null : normalizeDepartmentFieldValue(props.modelValue),
);

const selectedMulti = computed(() =>
  props.multiple ? normalizeDepartmentMultiValue(props.modelValue) : [],
);

const scopedCandidates = computed(() => candidatePool.value);

const filteredDropdownDepartments = computed(() => {
  const text = dropdownKeyword.value.trim().toLowerCase();
  const list = scopedCandidates.value;
  if (!text) return list.slice(0, 8);
  return list
    .filter(
      (dept) =>
        dept.name.toLowerCase().includes(text) ||
        String(dept.path || '')
          .toLowerCase()
          .includes(text),
    )
    .slice(0, 8);
});

const showViewAllLink = computed(() => scopedCandidates.value.length > 0);

async function loadCandidatePool(): Promise<void> {
  loadVersion += 1;
  const version = loadVersion;
  const initialModelVersion = modelVersion;
  const finishDefaultInitialization = beginDefaultInitialization(
    !props.multiple &&
      props.specialSettings?.defaultCurrentDepartment === true &&
      !normalizeDepartmentFieldValue(props.modelValue),
  );
  poolLoading.value = true;
  try {
    const [current, { tree }] = await Promise.all([
      resolveCurrentDepartmentRef().then((department) => {
        if (version !== loadVersion) return department;
        currentDepartmentId.value = department?.id ?? null;
        // 默认值不等待候选列表；异步期间用户操作过字段则不再回填。
        if (
          modelVersion === initialModelVersion &&
          !props.multiple &&
          props.specialSettings?.defaultCurrentDepartment === true &&
          !normalizeDepartmentFieldValue(props.modelValue) &&
          department
        ) {
          emit('update:modelValue', department);
        }
        finishDefaultInitialization();
        return department;
      }),
      fetchDepartmentPickerData({
        scene: 'form-runtime-department-dropdown',
        scope: String(props.specialSettings?.scope ?? 'all'),
      }),
    ]);
    if (version !== loadVersion) return;
    const scope = resolveDepartmentFieldScope({
      tree,
      specialSettings: props.specialSettings,
      currentDepartmentId: current?.id ?? null,
    });
    parentScopeUnresolved.value = scope.unresolved;
    parentScopeHint.value = scope.hint;
    candidatePool.value = scope.candidates;
  } finally {
    if (version === loadVersion) poolLoading.value = false;
    finishDefaultInitialization();
  }
}

function mapDept(dept: PickerDepartment): DepartmentFieldRef {
  return { id: dept.id, name: dept.name, ...(dept.path ? { path: dept.path } : {}) };
}

async function openFullPicker(): Promise<void> {
  if (props.readonly) return;
  try {
    const selected = props.multiple ? selectedMulti.value : selectedSingle.value;
    const { departments } = await openDepartmentPicker(
      buildDepartmentPickerOpenOptions({
        specialSettings: props.specialSettings,
        selected,
        multiple: props.multiple,
        currentDepartmentId: currentDepartmentId.value,
      }),
    );
    if (props.multiple) {
      emit(
        'update:modelValue',
        departments.map((dept) => mapDept(dept)),
      );
    } else {
      const first = departments[0];
      emit('update:modelValue', first ? mapDept(first) : null);
    }
    popoverVisible.value = false;
  } catch (error) {
    if (error instanceof DepartmentPickerCancelledError) return;
    throw error;
  }
}

function selectFromDropdown(dept: PickerDepartment): void {
  if (props.readonly || parentScopeUnresolved.value) return;
  if (!scopedCandidates.value.some((item) => item.id === dept.id)) return;
  if (props.multiple) {
    const exists = selectedMulti.value.some((item) => item.id === dept.id);
    const next = exists
      ? selectedMulti.value.filter((item) => item.id !== dept.id)
      : [...selectedMulti.value, mapDept(dept)];
    const maxCount = Number(props.specialSettings?.maxCount ?? 50);
    if (!exists && next.length > maxCount) return;
    emit('update:modelValue', next);
  } else {
    emit('update:modelValue', mapDept(dept));
    popoverVisible.value = false;
  }
  dropdownKeyword.value = '';
}

function clearSelected(): void {
  if (props.readonly) return;
  emit('update:modelValue', props.multiple ? [] : null);
}

function removeMultiTag(id: string): void {
  if (props.readonly) return;
  emit(
    'update:modelValue',
    selectedMulti.value.filter((item) => item.id !== id),
  );
}

onMounted(() => {
  loadCandidatePool().catch(() => undefined);
});

watch(
  () => [props.specialSettings?.scope, props.specialSettings?.allowSelectParent],
  () => {
    loadCandidatePool().catch(() => undefined);
  },
);

watch(
  () => [scopedCandidates.value, poolLoading.value] as const,
  ([list, loading]) => {
    const allowedIds = list.map((dept) => dept.id);
    if (props.multiple) {
      const next = retainAllowedDepartments(selectedMulti.value, allowedIds, {
        loading,
        readonly: props.readonly,
        unresolved: parentScopeUnresolved.value,
      });
      if (next.length !== selectedMulti.value.length) {
        emit('update:modelValue', next);
      }
      return;
    }
    const current = selectedSingle.value ? [selectedSingle.value] : [];
    const next = retainAllowedDepartments(current, allowedIds, {
      loading,
      readonly: props.readonly,
      unresolved: parentScopeUnresolved.value,
    });
    if (current.length !== next.length) {
      emit('update:modelValue', null);
    }
  },
);

watch(popoverVisible, (visible) => {
  if (!visible) dropdownKeyword.value = '';
});
</script>

<template>
  <div
    class="department-field-view"
    :class="{
      'department-field-view--readonly': readonly,
      'department-field-view--runtime-bare': variant === 'runtime-bare',
      'department-field-view--multiple': multiple,
    }"
  >
    <ElPopover
      v-model:visible="popoverVisible"
      trigger="click"
      placement="bottom-start"
      :width="280"
      :teleported="true"
      :persistent="false"
      popper-class="department-field-view__popover"
      :disabled="readonly"
    >
      <template #reference>
        <button type="button" class="department-field-view__trigger" :disabled="readonly">
          <template v-if="!multiple && selectedSingle">
            <span class="department-field-view__tag department-field-view__tag--single">
              <span
                class="department-field-view__avatar"
                :style="{ backgroundColor: departmentAvatarColor(selectedSingle.name) }"
              >
                {{ departmentAvatarChar(selectedSingle.name) }}
              </span>
              <span class="department-field-view__selected-name">{{ selectedSingle.name }}</span>
              <span
                v-if="!readonly"
                class="department-field-view__clear"
                @click.stop="clearSelected"
              >
                ×
              </span>
            </span>
          </template>
          <template v-else-if="multiple && selectedMulti.length">
            <div class="department-field-view__tags">
              <span v-for="dept in selectedMulti" :key="dept.id" class="department-field-view__tag">
                {{ dept.name }}
                <i v-if="!readonly" @click.stop="removeMultiTag(dept.id)">×</i>
              </span>
            </div>
          </template>
          <span v-else class="department-field-view__placeholder">+ {{ buttonLabel }}</span>
        </button>
      </template>

      <div v-loading="poolLoading" class="department-field-view__panel">
        <ElInput
          v-model="dropdownKeyword"
          clearable
          :prefix-icon="Search"
          placeholder="搜索"
          class="department-field-view__search"
        />

        <ul v-if="filteredDropdownDepartments.length" class="department-field-view__list">
          <li
            v-for="dept in filteredDropdownDepartments"
            :key="dept.id"
            class="department-field-view__item"
            @click="selectFromDropdown(dept)"
          >
            <span
              class="department-field-view__avatar"
              :style="{ backgroundColor: departmentAvatarColor(dept.name) }"
            >
              {{ departmentAvatarChar(dept.name) }}
            </span>
            <span class="department-field-view__name">{{ dept.name }}</span>
          </li>
        </ul>
        <div v-else class="department-field-view__empty">
          {{ parentScopeHint || '暂无可选部门' }}
        </div>

        <button
          v-if="showViewAllLink"
          type="button"
          class="department-field-view__view-all"
          @click="openFullPicker"
        >
          查看全部部门
        </button>

        <div class="department-field-view__divider" />

        <button type="button" class="department-field-view__add-btn" @click="openFullPicker">
          + {{ buttonLabel }}
        </button>
      </div>
    </ElPopover>
  </div>
</template>

<style scoped lang="scss">
.department-field-view {
  width: 100%;
  min-width: 0;
  --picker-selected-tag-bg: var(--el-color-primary-light-9, #ecf5ff);
  --picker-selected-tag-text: var(--el-color-primary, #409eff);
}

.department-field-view__trigger {
  box-sizing: border-box;
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 8px;
  width: 100%;
  min-height: 42px;
  margin: 0;
  padding: 0 12px;
  border: 1px dashed var(--el-border-color, #dcdfe6);
  border-radius: var(--cube-form-control-radius, 8px);
  background: var(--el-fill-color-blank, #fff);
  color: #7f8aa3;
  font-size: 12px;
  line-height: 1.4;
  cursor: pointer;
}

.department-field-view--multiple .department-field-view__trigger {
  justify-content: flex-start;
  align-items: flex-start;
  flex-wrap: nowrap;
  min-height: 42px;
  padding: 6px 10px;
}

.department-field-view:not(.department-field-view--multiple)
  .department-field-view__trigger:has(.department-field-view__tag--single) {
  justify-content: flex-start;
  padding: 6px 10px;
}

.department-field-view__trigger:hover:not(:disabled) {
  border-color: var(--el-color-primary-light-5, #bfc9ff);
  color: var(--el-color-primary, #5f6fff);
}

.department-field-view__trigger:disabled {
  cursor: not-allowed;
  opacity: 0.72;
}

.department-field-view__placeholder {
  color: inherit;
}

.department-field-view__selected-name {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  text-align: left;
  color: var(--el-text-color-primary, #303133);
  font-size: 13px;
}

.department-field-view__tags {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  width: 100%;
  max-height: 128px;
  overflow-x: hidden;
  overflow-y: auto;
  align-content: flex-start;
  padding-right: 2px;
}

.department-field-view__tags::-webkit-scrollbar {
  width: 6px;
}

.department-field-view__tags::-webkit-scrollbar-thumb {
  border-radius: 3px;
  background: rgb(0 0 0 / 18%);
}

.department-field-view__tag {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  max-width: 100%;
  padding: 2px 8px;
  border-radius: 4px;
  background: var(--picker-selected-tag-bg);
  color: var(--picker-selected-tag-text);
  font-size: 12px;
}

.department-field-view__tag--single {
  gap: 8px;
  padding: 2px 8px 2px 4px;
}

.department-field-view__tag--single .department-field-view__selected-name {
  color: var(--picker-selected-tag-text);
  font-size: 12px;
}

.department-field-view__tag i {
  font-style: normal;
  cursor: pointer;
  opacity: 0.7;
}

.department-field-view__clear {
  flex-shrink: 0;
  width: 18px;
  height: 18px;
  border-radius: 50%;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  color: var(--el-text-color-secondary, #909399);
  font-size: 14px;
  line-height: 1;
}

.department-field-view__avatar {
  flex-shrink: 0;
  width: 24px;
  height: 24px;
  border-radius: 50%;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  color: #fff;
  font-size: 12px;
  font-weight: 600;
}

.department-field-view__panel {
  display: flex;
  flex-direction: column;
  min-height: 120px;
}

.department-field-view__search {
  margin-bottom: 8px;
}

.department-field-view__list {
  list-style: none;
  margin: 0;
  padding: 0;
  max-height: 220px;
  overflow: auto;
}

.department-field-view__item {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 8px 4px;
  border-radius: 6px;
  cursor: pointer;
}

.department-field-view__item:hover {
  background: var(--picker-selected-tag-bg);
}

.department-field-view__name {
  font-size: 13px;
  color: var(--el-text-color-primary, #303133);
}

.department-field-view__empty {
  padding: 12px 4px;
  font-size: 12px;
  color: var(--el-text-color-secondary, #909399);
  text-align: center;
}

.department-field-view__view-all {
  margin: 4px 0 0;
  padding: 4px;
  border: none;
  background: transparent;
  color: var(--el-color-primary, #00b578);
  font-size: 13px;
  text-align: left;
  cursor: pointer;
}

.department-field-view__divider {
  margin: 8px 0;
  height: 1px;
  background: var(--el-border-color-lighter, #ebeef5);
}

.department-field-view__add-btn {
  box-sizing: border-box;
  width: 100%;
  min-height: 36px;
  margin: 0;
  padding: 0 12px;
  border: 1px dashed var(--el-border-color, #dcdfe6);
  border-radius: 6px;
  background: var(--el-fill-color-blank, #fff);
  color: #7f8aa3;
  font-size: 12px;
  cursor: pointer;
}
</style>

<style lang="scss">
.department-field-view__popover.el-popover.el-popper {
  padding: 12px;
}
</style>
