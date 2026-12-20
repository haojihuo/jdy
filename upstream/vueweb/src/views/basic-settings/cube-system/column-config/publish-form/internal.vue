<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { Close } from '@element-plus/icons-vue';
import type { PickerMember } from '@/features/member-picker';
import MemberPanel from './comm/member-panel.vue';
import type {
  ColumnPublishKind,
  FormPermissionBlockModel,
  MemberPickerContext,
  PageMemberPermissionModel,
  PublishDataScopeOption,
} from './types';

defineOptions({ name: 'PublishFormInternal' });

const PERMISSION_SECTIONS = [
  { name: 'internal', title: '内部权限' },
  { name: 'button', title: '按钮权限' },
  { name: 'field', title: '字段权限' },
  { name: 'data', title: '数据权限' },
] as const;

type PermissionSectionName = (typeof PERMISSION_SECTIONS)[number]['name'];

/** 当前仅渲染内部权限；恢复按钮/字段/数据权限时改回 PERMISSION_SECTIONS */
const RENDER_PERMISSION_SECTIONS: (typeof PERMISSION_SECTIONS)[number][] =
  PERMISSION_SECTIONS.filter((section) => section.name === 'internal');

const props = withDefaults(
  defineProps<{
    kind: ColumnPublishKind;
    nodeName?: string;
    dialogLoading?: boolean;
    canAddPermission?: boolean;
    formBlocks?: FormPermissionBlockModel[];
    savedCustomMembersByBlockId?: Record<string, PickerMember[]>;
    dataScopeOptions?: PublishDataScopeOption[];
    accessMembers?: PickerMember[];
    accessMembersLoading?: boolean;
    pickerContext?: MemberPickerContext;
  }>(),
  {
    nodeName: '',
    dialogLoading: false,
    canAddPermission: false,
    formBlocks: () => [],
    savedCustomMembersByBlockId: () => ({}),
    dataScopeOptions: () => [],
    accessMembers: () => [],
    accessMembersLoading: false,
  },
);

const emit = defineEmits<{
  'update:formBlocks': [FormPermissionBlockModel[]];
  addPermission: [];
  removePermission: [index: number];
}>();

const isFormKind = computed(() => props.kind === 'form' || props.kind === 'flow_form');

const defaultNodeLabel = computed(() => {
  if (props.kind === 'custom_page') return '未命名页面';
  if (props.kind === 'aggregate') return '未命名聚合页';
  if (props.kind === 'dashboard') return '未命名仪表盘';
  if (props.kind === 'flow_form') return '未命名流程表单';
  return '未命名表单';
});

const displayName = computed(() => props.nodeName.trim() || defaultNodeLabel.value);

const internalDesc = computed(
  () => '配置访问成员及使用权限，权限类型决定用户可进行的数据操作范围；成员来自系统已授权人员。',
);

const expandedSectionsByBlockId = ref<Record<string, PermissionSectionName[]>>({});
const groupNameDraft = ref('');
const editingBlockId = ref<string | null>(null);
const groupNameErrors = ref<Record<string, string>>({});
const groupNameInputRef = ref<{ focus: () => void; select?: () => void } | null>(null);

function setGroupNameInputRef(instance: unknown) {
  groupNameInputRef.value = instance as typeof groupNameInputRef.value;
}

function getExpandedSections(blockId: string): PermissionSectionName[] {
  return expandedSectionsByBlockId.value[blockId] ?? ['internal'];
}

function setExpandedSections(blockId: string, value: PermissionSectionName[]) {
  expandedSectionsByBlockId.value = {
    ...expandedSectionsByBlockId.value,
    [blockId]: value,
  };
}

function getDisabledDataScopesForBlock(currentIndex: number): string[] {
  const used = new Set(
    props.formBlocks
      .filter((_, itemIndex) => itemIndex !== currentIndex)
      .map((block) => block.dataScope),
  );
  return [...used];
}

function isDataScopeDisabled(blockIndex: number, value: string): boolean {
  return getDisabledDataScopesForBlock(blockIndex).includes(value);
}

function updateFormBlock(index: number, value: FormPermissionBlockModel) {
  const next = props.formBlocks.map((item, itemIndex) => (itemIndex === index ? value : item));
  emit('update:formBlocks', next);
}

function handleDataScopeChange(index: number, value: string) {
  const block = props.formBlocks[index];
  if (!block || isDataScopeDisabled(index, value)) return;
  updateFormBlock(index, { ...block, dataScope: value });
}

function displayGroupName(block: FormPermissionBlockModel, index: number): string {
  return block.name?.trim() || `权限 ${index + 1}`;
}

function startEditGroupName(block: FormPermissionBlockModel, index: number) {
  editingBlockId.value = block.id;
  groupNameDraft.value = block.name ?? displayGroupName(block, index);
  nextTick(() => {
    groupNameInputRef.value?.focus();
    groupNameInputRef.value?.select?.();
  });
}

function cancelGroupNameEdit() {
  editingBlockId.value = null;
}

function saveGroupName(blockId: string) {
  if (editingBlockId.value !== blockId) return;
  const index = props.formBlocks.findIndex((block) => block.id === blockId);
  const block = props.formBlocks[index];
  const name = groupNameDraft.value.trim();
  let error = '';
  if (!name) error = '请输入权限名称';
  else if (name.length > 100) error = '权限名称不能超过 100 个字符';
  groupNameErrors.value[blockId] = error;
  if (block) updateFormBlock(index, { ...block, name });
  if (error) return;
  editingBlockId.value = null;
}

function handleGroupNameKeydown(blockId: string, event: Event) {
  if (!(event instanceof KeyboardEvent)) return;
  if (event.key === 'Enter') {
    event.preventDefault();
    saveGroupName(blockId);
    return;
  }
  if (event.key === 'Escape') {
    event.preventDefault();
    cancelGroupNameEdit();
  }
}

function updateFormBlockMemberPermission(index: number, value: PageMemberPermissionModel) {
  const block = props.formBlocks[index];
  if (!block) return;
  updateFormBlock(index, { ...block, ...value });
}

watch(
  () => props.formBlocks.map((block) => block.id).join(','),
  () => {
    const validIds = new Set(props.formBlocks.map((block) => block.id));
    const nextExpanded: Record<string, PermissionSectionName[]> = {};
    for (const [id, sections] of Object.entries(expandedSectionsByBlockId.value)) {
      if (validIds.has(id)) nextExpanded[id] = sections;
    }
    expandedSectionsByBlockId.value = nextExpanded;
  },
);
</script>

<template>
  <div class="publish-internal">
    <header class="publish-internal__toolbar">
      <div class="publish-internal__meta">
        <h3 class="publish-internal__name">{{ displayName }}</h3>
        <p class="publish-internal__desc">{{ internalDesc }}</p>
      </div>
      <ElButton
        v-if="isFormKind"
        type="primary"
        :disabled="!canAddPermission || dialogLoading"
        @click="emit('addPermission')"
      >
        添加权限
      </ElButton>
    </header>

    <div class="publish-internal__list">
      <section
        v-for="(block, index) in formBlocks"
        :key="block.id"
        class="publish-internal__form-block permission-card"
      >
        <header class="publish-internal__form-block-header">
          <div class="publish-internal__form-block-heading">
            <ElInput
              v-if="editingBlockId === block.id"
              :ref="setGroupNameInputRef"
              v-model="groupNameDraft"
              class="publish-internal__group-name-input"
              :aria-invalid="Boolean(groupNameErrors[block.id])"
              @blur="saveGroupName(block.id)"
              @keydown="handleGroupNameKeydown(block.id, $event)"
            />
            <button
              v-else
              type="button"
              class="publish-internal__group-name"
              @click="startEditGroupName(block, index)"
            >
              {{ displayGroupName(block, index) }}
            </button>
            <span
              v-if="groupNameErrors[block.id]"
              class="publish-internal__group-name-error"
              role="alert"
            >
              {{ groupNameErrors[block.id] }}
            </span>
          </div>
          <ElButton
            v-if="isFormKind && formBlocks.length > 1"
            class="publish-internal__form-block-remove"
            text
            type="danger"
            :icon="Close"
            aria-label="删除权限"
            @click="emit('removePermission', index)"
          />
        </header>

        <div class="publish-internal__form-block-body">
          <ElCollapse
            :model-value="getExpandedSections(block.id)"
            class="publish-internal__collapse"
            @update:model-value="
              (value) => setExpandedSections(block.id, value as PermissionSectionName[])
            "
          >
            <ElCollapseItem
              v-for="section in RENDER_PERMISSION_SECTIONS"
              :key="section.name"
              :name="section.name"
              :title="section.title"
            >
              <template v-if="section.name === 'internal'">
                <ElForm
                  class="publish-internal__form"
                  label-width="108px"
                  label-position="left"
                  @submit.prevent
                >
                  <ElFormItem label="权限类型" class="publish-internal__data-scope-item">
                    <ElSelect
                      :model-value="block.dataScope"
                      class="publish-internal__data-scope-select"
                      placeholder="请选择权限类型"
                      @update:model-value="(value) => handleDataScopeChange(index, String(value))"
                    >
                      <ElOption
                        v-for="option in dataScopeOptions"
                        :key="option.value"
                        :label="option.label"
                        :value="option.value"
                        :disabled="isDataScopeDisabled(index, option.value)"
                      />
                    </ElSelect>
                  </ElFormItem>

                  <ElFormItem label="权限成员" class="publish-internal__member-item">
                    <MemberPanel
                      :member-scope="block.memberScope"
                      :members="block.members"
                      :saved-custom-members="savedCustomMembersByBlockId[block.id] ?? []"
                      :access-members="accessMembers"
                      :access-members-loading="accessMembersLoading"
                      :picker-context="pickerContext"
                      @update:member-permission="
                        (value) => updateFormBlockMemberPermission(index, value)
                      "
                    />
                  </ElFormItem>
                </ElForm>
              </template>
            </ElCollapseItem>
          </ElCollapse>
        </div>
      </section>
    </div>
  </div>
</template>

<style scoped lang="scss">
.publish-internal {
  display: flex;
  flex: 1 1 auto;
  flex-direction: column;
  width: 100%;
  min-height: 0;
  overflow: hidden;
}

.publish-internal__toolbar {
  display: flex;
  flex: 0 0 auto;
  align-items: flex-start;
  justify-content: space-between;
  gap: 16px;
  padding: 24px 32px 16px;
}

.publish-internal__meta {
  flex: 0 0 auto;
  min-width: 0;
}

.publish-internal__name {
  margin: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--el-text-color-primary);
  font-size: 16px;
  font-weight: 600;
  line-height: 1.4;
}

.publish-internal__desc {
  margin: 6px 0 0;
  color: var(--el-text-color-secondary);
  font-size: 12px;
  line-height: 1.5;
}

.publish-internal__list {
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: 16px;
  min-height: 0;
  padding: 0 26px 16px 32px;
  overflow-x: hidden;
  overflow-y: auto;
}

.publish-internal__form-block {
  flex-shrink: 0;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 12px;
  background: var(--el-bg-color);
  box-shadow: 0 2px 10px rgb(0 0 0 / 4%);
  overflow: hidden;

  &:hover {
    border-color: var(--el-color-primary-light-5);
  }
}

.publish-internal__form-block-header {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  min-height: 44px;
  padding: 0 16px;
  border-bottom: 1px solid var(--el-border-color-lighter);
  background: var(--el-fill-color-blank);
}

.publish-internal__form-block-heading {
  display: flex;
  align-items: flex-start;
  flex-direction: column;
  gap: 10px;
  min-width: 0;
  flex: 1;
}

.publish-internal__group-name-error {
  color: var(--el-color-danger);
  font-size: 12px;
  line-height: 18px;
}

.publish-internal__group-name {
  min-width: 0;
  padding: 0;
  border: none;
  background: transparent;
  color: var(--el-text-color-primary);
  font-size: 14px;
  font-weight: 600;
  line-height: 22px;
  text-align: left;
  cursor: pointer;

  &:hover {
    color: var(--el-color-primary);
  }
}

.publish-internal__group-name-input {
  width: auto;
  max-width: 100%;

  :deep(.el-input__wrapper) {
    min-height: 22px;
    padding: 0 4px;
    background: transparent;
    box-shadow: none;
  }

  :deep(.el-input__inner) {
    height: 22px;
    padding: 0;
    color: var(--el-text-color-primary);
    font-size: 14px;
    font-weight: 600;
    line-height: 22px;
  }

  :deep(.el-input__wrapper.is-focus) {
    box-shadow: 0 0 0 1px var(--el-color-primary-light-5) inset;
  }
}

.publish-internal__form-block-remove {
  flex-shrink: 0;
}

.publish-internal__form-block-body {
  height: auto;
  min-height: unset;
  padding: 8px 16px 12px;
  overflow: visible;
}

.publish-internal__collapse {
  border: none;

  :deep(.el-collapse-item__header) {
    height: 44px;
    padding: 0 8px;
    border-bottom: 1px solid var(--el-border-color-lighter);
    background: transparent;
    color: var(--el-text-color-primary);
    font-size: 14px;
    font-weight: 600;
    line-height: 44px;
  }

  :deep(.el-collapse-item__wrap) {
    border-bottom: 1px solid var(--el-border-color-lighter);
    background: transparent;
  }

  :deep(.el-collapse-item__content) {
    padding: 16px 8px 4px;
  }

  :deep(.el-collapse-item:last-child .el-collapse-item__wrap) {
    border-bottom: none;
  }
}

.publish-internal__form {
  :deep(.el-form-item) {
    margin-bottom: 18px;
  }

  :deep(.el-form-item__label) {
    padding-right: 16px;
    color: var(--el-text-color-regular);
    font-size: 13px;
    font-weight: 500;
    line-height: 32px;
  }
}

.publish-internal__data-scope-item {
  :deep(.el-form-item__content) {
    line-height: normal;
  }
}

.publish-internal__data-scope-select {
  width: 100%;
  max-width: 360px;
}

.publish-internal__member-item {
  :deep(.el-form-item__content) {
    line-height: normal;
  }
}
</style>
