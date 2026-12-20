<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Search } from '@element-plus/icons-vue';
import type { OrgMemberDto } from '@/service/api/org';
import {
  MemberPickerCancelledError,
  type PickerMember,
  type PickerOrgNode,
  fetchMemberPickerData,
  openMemberPicker,
} from '@/features/member-picker';
import type { FieldSchema } from '../../types/schema';
import {
  MEMBER_RELATED_DEPARTMENT_MISSING_HINT,
  type MemberFieldRef,
  buildMemberPickerOpenOptions,
  buildMemberRefFromOrgMember,
  filterMembersByFieldScope,
  getMemberScopeEmptyHint,
  isAllowSelfEnabled,
  isRelatedDepartmentFieldMissing,
  memberAvatarChar,
  memberAvatarColor,
  normalizeMemberFieldValue,
  normalizeMemberMultiValue,
} from '../../utils/member-field-utils';
import { fetchCurrentOrgMember } from '../../utils/department-field-utils';
import { useOrgDefaultInitialization } from '../../utils/org-default-initialization';

defineOptions({ name: 'MemberFieldView' });

const props = withDefaults(
  defineProps<{
    specialSettings?: Record<string, unknown>;
    modelValue?: unknown;
    readonly?: boolean;
    multiple?: boolean;
    formModel?: Record<string, unknown>;
    dialogFields?: Array<Record<string, unknown>>;
    schemaFields?: FieldSchema[];
    variant?: 'default' | 'runtime-bare';
  }>(),
  {
    specialSettings: () => ({}),
    modelValue: null,
    readonly: false,
    multiple: false,
    formModel: () => ({}),
    dialogFields: () => [],
    schemaFields: () => [],
    variant: 'default',
  },
);

const emit = defineEmits<{
  'update:modelValue': [value: MemberFieldRef | MemberFieldRef[] | null];
}>();

const popoverVisible = ref(false);
const dropdownKeyword = ref('');
const candidatePool = ref<PickerMember[]>([]);
const orgTree = ref<PickerOrgNode[]>([]);
const poolLoading = ref(false);
const currentMemberId = ref<string | null>(null);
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
  return custom || '选择成员';
});

const selectedSingle = computed(() =>
  props.multiple ? null : normalizeMemberFieldValue(props.modelValue),
);

const selectedMulti = computed(() =>
  props.multiple ? normalizeMemberMultiValue(props.modelValue) : [],
);

const maxSelection = computed(() => {
  if (!props.multiple) return 1;
  const raw = Number(props.specialSettings?.maxCount);
  if (Number.isFinite(raw) && raw > 0) return Math.floor(raw);
  return undefined;
});

const scopedCandidates = computed(() =>
  filterMembersByFieldScope(candidatePool.value, {
    specialSettings: props.specialSettings,
    formModel: props.formModel,
    dialogFields: props.dialogFields,
    orgTree: orgTree.value,
    currentMemberId: currentMemberId.value,
  }),
);

const emptyHint = computed(() =>
  getMemberScopeEmptyHint({
    specialSettings: props.specialSettings,
    formModel: props.formModel,
    dialogFields: props.dialogFields,
    schemaFields: props.schemaFields,
  }),
);

/** 关联的部门控件已删除：可选范围无法确定，不退回全部成员（会扩大范围），只提示 */
const relatedDepartmentMissing = computed(() =>
  isRelatedDepartmentFieldMissing(props.specialSettings, props.schemaFields),
);

const filteredDropdownMembers = computed(() => {
  const text = dropdownKeyword.value.trim().toLowerCase();
  const list = scopedCandidates.value;
  if (!text) return list.slice(0, 8);
  return list
    .filter(
      (member) =>
        member.name.toLowerCase().includes(text) ||
        member.jobNo.toLowerCase().includes(text) ||
        member.department.toLowerCase().includes(text),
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
      Boolean(props.specialSettings?.defaultCurrentAccount) &&
      !normalizeMemberFieldValue(props.modelValue),
  );
  poolLoading.value = true;
  const applyCurrentDefault = (me: OrgMemberDto | null, members?: PickerMember[]) => {
    if (
      version === loadVersion &&
      modelVersion === initialModelVersion &&
      !props.multiple &&
      Boolean(props.specialSettings?.defaultCurrentAccount) &&
      !normalizeMemberFieldValue(props.modelValue) &&
      me
    ) {
      emit('update:modelValue', buildMemberRefFromOrgMember(me, members));
    }
  };
  try {
    const [currentMember, data] = await Promise.all([
      fetchCurrentOrgMember().then((me) => {
        if (version !== loadVersion) return me;
        currentMemberId.value = me ? String(me.id) : null;
        // 当前成员只查询一次，默认值独立于全量候选列表回填。
        // 有范围限制的可编辑字段仍等候选范围确定，避免提前展示不可选成员。
        const scope = String(props.specialSettings?.scope ?? 'all_members');
        if (
          props.readonly ||
          (scope === 'all_members' && isAllowSelfEnabled(props.specialSettings)) ||
          (scope === 'custom' &&
            filterMembersByFieldScope([], {
              specialSettings: props.specialSettings,
              currentMemberId: currentMemberId.value,
            }).some((member) => member.id === currentMemberId.value))
        ) {
          applyCurrentDefault(me);
          finishDefaultInitialization();
        }
        if (!me) finishDefaultInitialization();
        return me;
      }),
      fetchMemberPickerData({
        scene: 'form-runtime-member-dropdown',
        scope: String(props.specialSettings?.scope ?? 'all_members'),
      }),
    ]);
    if (version !== loadVersion) return;
    candidatePool.value = data.members;
    orgTree.value = data.orgTree;
    applyCurrentDefault(currentMember, data.members);
  } finally {
    if (version === loadVersion) poolLoading.value = false;
    finishDefaultInitialization();
  }
}

function mapPickerMember(member: PickerMember): MemberFieldRef {
  const department = String(member.department ?? '').trim();
  const jobNo = String(member.jobNo ?? '').trim();
  return {
    id: member.id,
    name: member.name,
    ...(department ? { department } : {}),
    ...(jobNo ? { jobNo } : {}),
  };
}

function buildOpenOptions(selected: MemberFieldRef | MemberFieldRef[] | null) {
  return buildMemberPickerOpenOptions({
    specialSettings: props.specialSettings,
    formModel: props.formModel,
    dialogFields: props.dialogFields,
    schemaFields: props.schemaFields,
    selected,
    title: '选择成员',
    maxSelection: maxSelection.value,
    scopedCandidates: scopedCandidates.value,
    orgTree: orgTree.value,
  });
}

async function openFullPicker(): Promise<void> {
  if (props.readonly) return;
  try {
    const selected = props.multiple ? selectedMulti.value : selectedSingle.value;
    const { members } = await openMemberPicker(buildOpenOptions(selected));
    if (props.multiple) {
      emit(
        'update:modelValue',
        members.map((member) => mapPickerMember(member)),
      );
    } else {
      const first = members[0];
      emit('update:modelValue', first ? mapPickerMember(first) : null);
    }
    popoverVisible.value = false;
  } catch (error) {
    if (error instanceof MemberPickerCancelledError) return;
    throw error;
  }
}

function selectFromDropdown(member: PickerMember): void {
  if (props.readonly) return;
  if (props.multiple) {
    const exists = selectedMulti.value.some((item) => item.id === member.id);
    const next = exists
      ? selectedMulti.value.filter((item) => item.id !== member.id)
      : [...selectedMulti.value, mapPickerMember(member)];
    if (!exists && maxSelection.value !== undefined && next.length > maxSelection.value) {
      return;
    }
    emit('update:modelValue', next);
  } else {
    emit('update:modelValue', mapPickerMember(member));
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
  () => [
    props.specialSettings?.scope,
    props.specialSettings?.customScopeMembers,
    props.specialSettings?.relatedDepartmentFieldId,
  ],
  () => {
    dropdownKeyword.value = '';
  },
);

/** 可选范围变化后，清掉不在范围内的已选值 */
watch(
  () => [scopedCandidates.value, poolLoading.value] as const,
  ([list, loading]) => {
    // 部门控件已删除时候选恒为空，若照常清理会把已保存的成员悄悄清掉
    if (loading || props.readonly || relatedDepartmentMissing.value) return;
    const scope = String(props.specialSettings?.scope ?? 'all_members');
    if (scope === 'all_members' && isAllowSelfEnabled(props.specialSettings)) return;
    const allowed = new Set(list.map((member) => member.id));
    if (props.multiple) {
      const next = selectedMulti.value.filter((member) => allowed.has(member.id));
      if (next.length !== selectedMulti.value.length) {
        emit('update:modelValue', next);
      }
      return;
    }
    if (selectedSingle.value && !allowed.has(selectedSingle.value.id)) {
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
    class="member-field-view"
    :class="{
      'member-field-view--readonly': readonly,
      'member-field-view--runtime-bare': variant === 'runtime-bare',
      'member-field-view--multiple': multiple,
    }"
  >
    <ElPopover
      v-model:visible="popoverVisible"
      trigger="click"
      placement="bottom-start"
      :width="280"
      :teleported="true"
      :persistent="false"
      popper-class="member-field-view__popover"
      :disabled="readonly"
    >
      <template #reference>
        <button type="button" class="member-field-view__trigger" :disabled="readonly">
          <template v-if="!multiple && selectedSingle">
            <span class="member-field-view__tag member-field-view__tag--single">
              <span
                class="member-field-view__avatar"
                :style="{ backgroundColor: memberAvatarColor(selectedSingle.name) }"
              >
                {{ memberAvatarChar(selectedSingle.name) }}
              </span>
              <span class="member-field-view__selected-name">{{ selectedSingle.name }}</span>
              <span v-if="!readonly" class="member-field-view__clear" @click.stop="clearSelected">
                ×
              </span>
            </span>
          </template>
          <template v-else-if="multiple && selectedMulti.length">
            <div class="member-field-view__tags">
              <span v-for="member in selectedMulti" :key="member.id" class="member-field-view__tag">
                <span
                  class="member-field-view__avatar member-field-view__avatar--sm"
                  :style="{ backgroundColor: memberAvatarColor(member.name) }"
                >
                  {{ memberAvatarChar(member.name) }}
                </span>
                {{ member.name }}
                <i v-if="!readonly" @click.stop="removeMultiTag(member.id)">×</i>
              </span>
            </div>
          </template>
          <span v-else class="member-field-view__placeholder">+ {{ buttonLabel }}</span>
        </button>
      </template>

      <div v-loading="poolLoading" class="member-field-view__panel">
        <ElInput
          v-model="dropdownKeyword"
          clearable
          :prefix-icon="Search"
          placeholder="搜索"
          class="member-field-view__search"
        />

        <ul v-if="filteredDropdownMembers.length" class="member-field-view__list">
          <li
            v-for="member in filteredDropdownMembers"
            :key="member.id"
            class="member-field-view__item"
            :class="{
              'is-selected': multiple && selectedMulti.some((item) => item.id === member.id),
            }"
            @click="selectFromDropdown(member)"
          >
            <span
              class="member-field-view__avatar"
              :style="{ backgroundColor: memberAvatarColor(member.name) }"
            >
              {{ memberAvatarChar(member.name) }}
            </span>
            <span class="member-field-view__name">{{ member.name }}</span>
          </li>
        </ul>
        <div v-else class="member-field-view__empty">{{ emptyHint }}</div>

        <button
          v-if="showViewAllLink"
          type="button"
          class="member-field-view__view-all"
          @click="openFullPicker"
        >
          查看全部成员
        </button>

        <template v-if="!relatedDepartmentMissing">
          <div class="member-field-view__divider" />

          <button type="button" class="member-field-view__add-btn" @click="openFullPicker">
            + {{ buttonLabel }}
          </button>
        </template>
      </div>
    </ElPopover>
    <p v-if="relatedDepartmentMissing && !readonly" class="member-field-view__invalid" role="alert">
      {{ MEMBER_RELATED_DEPARTMENT_MISSING_HINT }}
    </p>
  </div>
</template>

<style scoped lang="scss">
.member-field-view {
  width: 100%;
  min-width: 0;
  --picker-selected-tag-bg: var(--el-color-primary-light-9, #ecf5ff);
  --picker-selected-tag-text: var(--el-color-primary, #409eff);
}

.member-field-view__trigger {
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

.member-field-view--multiple .member-field-view__trigger {
  justify-content: flex-start;
  align-items: flex-start;
  flex-wrap: nowrap;
  min-height: 42px;
  padding: 6px 10px;
}

.member-field-view:not(.member-field-view--multiple)
  .member-field-view__trigger:has(.member-field-view__tag--single) {
  justify-content: flex-start;
  padding: 6px 10px;
}

.member-field-view__trigger:hover:not(:disabled) {
  border-color: var(--el-color-primary-light-5, #bfc9ff);
  color: var(--el-color-primary, #5f6fff);
}

.member-field-view__trigger:disabled {
  cursor: not-allowed;
  opacity: 0.72;
}

.member-field-view__placeholder {
  color: inherit;
}

.member-field-view__selected-name {
  flex: 1;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  text-align: left;
  color: var(--el-text-color-primary, #303133);
  font-size: 13px;
}

.member-field-view__tags {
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

.member-field-view__tags::-webkit-scrollbar {
  width: 6px;
}

.member-field-view__tags::-webkit-scrollbar-thumb {
  border-radius: 3px;
  background: rgb(0 0 0 / 18%);
}

.member-field-view__tag {
  display: inline-flex;
  align-items: center;
  gap: 4px;
  max-width: 100%;
  padding: 2px 8px 2px 4px;
  border-radius: 4px;
  background: var(--picker-selected-tag-bg);
  color: var(--picker-selected-tag-text);
  font-size: 12px;
}

.member-field-view__tag--single {
  gap: 8px;
  padding: 2px 8px 2px 4px;
}

.member-field-view__tag--single .member-field-view__selected-name {
  color: var(--picker-selected-tag-text);
  font-size: 12px;
}

.member-field-view__tag i {
  font-style: normal;
  cursor: pointer;
  opacity: 0.7;
}

.member-field-view__clear {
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

.member-field-view__clear:hover {
  background: var(--el-fill-color-light, #f5f7fa);
  color: var(--el-text-color-primary, #303133);
}

.member-field-view__avatar {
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

.member-field-view__avatar--sm {
  width: 18px;
  height: 18px;
  font-size: 10px;
}

.member-field-view__panel {
  display: flex;
  flex-direction: column;
  gap: 0;
  min-height: 120px;
}

.member-field-view__search {
  margin-bottom: 8px;
}

.member-field-view__list {
  list-style: none;
  margin: 0;
  padding: 0;
  max-height: 220px;
  overflow: auto;
}

.member-field-view__item {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 8px 4px;
  border-radius: 6px;
  cursor: pointer;
}

.member-field-view__item:hover,
.member-field-view__item.is-selected {
  background: var(--picker-selected-tag-bg);
}

.member-field-view__name {
  font-size: 13px;
  color: var(--el-text-color-primary, #303133);
}

.member-field-view__empty {
  padding: 12px 4px;
  font-size: 12px;
  color: var(--el-text-color-secondary, #909399);
  text-align: center;
}

.member-field-view__invalid {
  margin: 4px 0 0;
  font-size: 12px;
  line-height: 1.5;
  color: var(--el-color-danger);
}

.member-field-view__view-all {
  margin: 4px 0 0;
  padding: 4px;
  border: none;
  background: transparent;
  color: var(--el-color-primary, #00b578);
  font-size: 13px;
  text-align: left;
  cursor: pointer;
}

.member-field-view__view-all:hover {
  opacity: 0.85;
}

.member-field-view__divider {
  margin: 8px 0;
  height: 1px;
  background: var(--el-border-color-lighter, #ebeef5);
}

.member-field-view__add-btn {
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

.member-field-view__add-btn:hover {
  border-color: var(--el-color-primary-light-5, #bfc9ff);
  color: var(--el-color-primary, #5f6fff);
}
</style>

<style lang="scss">
.member-field-view__popover.el-popover.el-popper {
  padding: 12px;
}
</style>
