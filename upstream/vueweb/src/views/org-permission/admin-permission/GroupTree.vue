<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue';
import type { FormInstance, FormRules } from 'element-plus';
import { Delete, EditPen } from '@element-plus/icons-vue';
import { confirmDelete } from '@/hooks/common/confirm-delete';
import StandardDialog from '@/components/common/standard-dialog.vue';

defineOptions({ name: 'AdminPermissionGroupTree' });

interface AdminGroup {
  id: string;
  name: string;
  memberCount?: number;
}

const props = defineProps<{
  groups: AdminGroup[];
  selectedId: string;
  keyword: string;
  title?: string;
  validateName?: (name: string, excludeGroupId?: string) => string | true;
}>();

const sidebarTitle = computed(() => props.title ?? '分组列表');

const emit = defineEmits<{
  'update:keyword': [keyword: string];
  select: [groupId: string];
  create: [name: string];
  updateGroup: [groupId: string, name: string];
  delete: [groupId: string];
}>();

const formDialogVisible = ref(false);
const formDialogMode = ref<'create' | 'edit'>('create');
const editingGroupId = ref<string | null>(null);
const formRef = ref<FormInstance>();
const formModel = reactive({ name: '' });

const formDialogTitle = computed(() => (formDialogMode.value === 'edit' ? '修改分组' : '新建分组'));

const formRules: FormRules<typeof formModel> = {
  name: [
    { required: true, message: '请输入分组名称', trigger: 'blur' },
    {
      validator: (_rule, value, callback) => {
        const result = props.validateName?.(
          String(value ?? '').trim(),
          editingGroupId.value ?? undefined,
        );
        if (result === true || result === undefined) {
          callback();
          return;
        }
        callback(new Error(typeof result === 'string' ? result : '分组名称无效'));
      },
      trigger: 'blur',
    },
  ],
};

watch(formDialogVisible, (open) => {
  if (!open) {
    formModel.name = '';
    editingGroupId.value = null;
    formRef.value?.clearValidate();
    return;
  }
  if (formDialogMode.value === 'edit' && editingGroupId.value) {
    const group = props.groups.find((item) => item.id === editingGroupId.value);
    formModel.name = group?.name ?? '';
    return;
  }
  formModel.name = '';
});

function handleKeywordInput(value: string) {
  emit('update:keyword', value);
}

function openCreateDialog() {
  formDialogMode.value = 'create';
  editingGroupId.value = null;
  formDialogVisible.value = true;
}

function openEditDialog(groupId: string) {
  formDialogMode.value = 'edit';
  editingGroupId.value = groupId;
  formDialogVisible.value = true;
}

async function openDeleteDialog(groupId: string) {
  const name = props.groups.find((group) => group.id === groupId)?.name ?? '';
  const accepted = await confirmDelete({
    title: '删除分组',
    message: `确定删除分组「${name}」吗？\n删除后该分组下的成员与权限配置将一并移除。`,
  });
  if (!accepted) return;
  emit('delete', groupId);
}

function closeFormDialog() {
  formDialogVisible.value = false;
}

async function submitFormDialog() {
  if (!formRef.value) return;
  const valid = await formRef.value.validate().catch(() => false);
  if (!valid) return;

  const name = formModel.name.trim();
  if (formDialogMode.value === 'create') {
    emit('create', name);
  } else if (editingGroupId.value) {
    emit('updateGroup', editingGroupId.value, name);
  }
  formDialogVisible.value = false;
}
</script>

<template>
  <aside class="group-tree">
    <div class="group-tree__header">
      <h3 class="group-tree__title">{{ sidebarTitle }}</h3>
      <button type="button" class="group-tree__add-btn" @click="openCreateDialog">
        + 新建分组
      </button>
    </div>

    <div class="group-tree__search-wrap">
      <ElInput
        :model-value="keyword"
        clearable
        class="group-tree__search-input"
        placeholder="搜索分组名称"
        @update:model-value="handleKeywordInput"
      />
    </div>

    <div class="group-tree__cards">
      <div
        v-for="group in groups"
        :key="group.id"
        class="group-card"
        :class="{ 'is-selected': selectedId === group.id }"
        role="button"
        tabindex="0"
        @click="emit('select', group.id)"
        @keydown.enter="emit('select', group.id)"
        @keydown.space.prevent="emit('select', group.id)"
      >
        <span class="group-card__active-bar" aria-hidden="true" />

        <div class="group-card__icon-box">
          <SvgIcon local-icon="menu-cube" class="group-card__icon" />
        </div>

        <div class="group-card__content">
          <span class="group-card__name" :title="group.name">{{ group.name }}</span>
          <span class="group-card__meta">已授权 {{ group.memberCount ?? 0 }} 人</span>
        </div>

        <div class="group-card__actions">
          <button
            type="button"
            class="group-card__action"
            aria-label="修改分组"
            @click.stop="openEditDialog(group.id)"
          >
            <ElIcon :size="14"><EditPen /></ElIcon>
          </button>
          <button
            type="button"
            class="group-card__action group-card__action--danger"
            aria-label="删除分组"
            @click.stop="openDeleteDialog(group.id)"
          >
            <ElIcon :size="14"><Delete /></ElIcon>
          </button>
        </div>
      </div>

      <div v-if="!groups.length" class="group-tree__empty">暂无分组</div>
    </div>

    <StandardDialog
      v-model="formDialogVisible"
      :title="formDialogTitle"
      width="560px"
      :show-fullscreen="false"
    >
      <ElForm ref="formRef" :model="formModel" :rules="formRules" label-width="88px">
        <ElFormItem label="分组名称" prop="name" required>
          <ElInput
            v-model="formModel.name"
            maxlength="50"
            placeholder="请输入分组名称"
            clearable
            @keyup.enter="submitFormDialog"
          />
        </ElFormItem>
      </ElForm>

      <template #footer>
        <ElButton @click="closeFormDialog">取消</ElButton>
        <ElButton type="primary" @click="submitFormDialog">确定</ElButton>
      </template>
    </StandardDialog>
  </aside>
</template>

<style scoped lang="scss">
.group-tree {
  --admin-perm-gap: 10px;
  position: relative;
  display: flex;
  height: 100%;
  flex-shrink: 0;
  flex-direction: column;
  overflow: hidden;
  background: #fff;
}

.group-tree__header {
  display: flex;
  height: 48px;
  flex-shrink: 0;
  align-items: center;
  justify-content: space-between;
  gap: var(--admin-perm-gap);
  padding: 0 var(--admin-perm-gap);
  border-bottom: 1px solid #f0f2f5;
}

.group-tree__title {
  margin: 0;
  flex-shrink: 0;
  font-size: 15px;
  font-weight: 600;
  line-height: 22px;
  color: #1f2937;
}

.group-tree__add-btn {
  flex-shrink: 0;
  padding: 0;
  border: none;
  background: transparent;
  color: #1677ff;
  font-size: 13px;
  font-weight: 400;
  line-height: 20px;
  cursor: pointer;
  transition: opacity 0.15s;

  &:hover {
    opacity: 0.85;
  }
}

.group-tree__search-wrap {
  flex-shrink: 0;
  padding: var(--admin-perm-gap);
  padding-bottom: 0;
}

.group-tree__search-input {
  :deep(.el-input__wrapper) {
    height: 32px;
    min-height: 32px;
    padding-top: 0;
    padding-bottom: 0;
    box-shadow: 0 0 0 1px #e5e7eb inset;
    border-radius: 6px;
  }

  :deep(.el-input__inner) {
    height: 30px;
    font-size: 13px;
    line-height: 30px;
  }
}

.group-tree__cards {
  display: flex;
  flex: 1;
  min-height: 0;
  flex-direction: column;
  gap: var(--admin-perm-gap);
  padding: var(--admin-perm-gap);
  overflow-x: hidden;
  overflow-y: auto;
  overscroll-behavior: contain;

  &::-webkit-scrollbar {
    width: 6px;
  }

  &::-webkit-scrollbar-thumb {
    border-radius: 3px;
    background: #d1d5db;

    &:hover {
      background: #9ca3af;
    }
  }

  &::-webkit-scrollbar-track {
    background: transparent;
  }
}

.group-card {
  position: relative;
  display: flex;
  flex-shrink: 0;
  align-items: center;
  gap: var(--admin-perm-gap);
  min-height: 52px;
  padding: var(--admin-perm-gap);
  border: none;
  border-radius: 6px;
  background: #fff;
  cursor: pointer;
  transition: background 0.2s ease;

  &:hover:not(.is-selected) {
    background: #f5f7fb;
  }

  &:hover .group-card__actions,
  &.is-selected .group-card__actions {
    opacity: 1;
    pointer-events: auto;
  }

  &.is-selected {
    background: #edf4ff;

    .group-card__active-bar {
      opacity: 1;
    }

    .group-card__icon-box {
      background: #e6f4ff;
    }

    .group-card__icon {
      color: #1677ff;
    }

    .group-card__name {
      color: #1677ff;
      font-weight: 600;
    }

    .group-card__meta {
      color: #64748b;
    }
  }
}

.group-card__active-bar {
  position: absolute;
  top: 6px;
  bottom: 6px;
  left: 0;
  width: 3px;
  border-radius: 0 2px 2px 0;
  background: #1677ff;
  opacity: 0;
  transition: opacity 0.15s ease;
}

.group-card__icon-box {
  display: flex;
  width: 32px;
  height: 32px;
  flex-shrink: 0;
  align-items: center;
  justify-content: center;
  border-radius: 8px;
  background: #f5f7fb;
  transition: background 0.15s ease;
}

.group-card__icon {
  font-size: 16px;
  color: #64748b;
  transition: color 0.2s ease;
}

.group-card__content {
  display: flex;
  min-width: 0;
  flex: 1;
  flex-direction: column;
  gap: var(--admin-perm-gap);
}

.group-card__name {
  overflow: hidden;
  color: #1f2937;
  font-size: 14px;
  font-weight: 500;
  line-height: 20px;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.group-card__meta {
  color: #94a3b8;
  font-size: 12px;
  font-weight: 400;
  line-height: 16px;
}

.group-card__actions {
  display: inline-flex;
  flex-shrink: 0;
  align-items: center;
  gap: var(--admin-perm-gap);
  opacity: 0;
  pointer-events: none;
  transition: opacity 0.2s ease;
}

.group-card__action {
  display: inline-flex;
  width: 22px;
  height: 22px;
  align-items: center;
  justify-content: center;
  padding: 0;
  border: none;
  border-radius: 4px;
  background: transparent;
  color: #64748b;
  cursor: pointer;
  transition: all 0.2s ease;

  &:hover {
    color: #1677ff;
    background: #e6f4ff;
  }

  &--danger:hover {
    color: #f56c6c;
    background: #fef0f0;
  }
}

.group-tree__empty {
  padding: var(--admin-perm-gap);
  color: #94a3b8;
  font-size: 12px;
  line-height: 18px;
  text-align: center;
}

@media (max-width: 768px) {
  .group-tree {
    width: 100% !important;
    max-height: 320px;
  }
}
</style>
