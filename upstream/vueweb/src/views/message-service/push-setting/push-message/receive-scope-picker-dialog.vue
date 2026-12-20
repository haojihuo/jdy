<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { ArrowRight, Grid, OfficeBuilding, User, UserFilled } from '@element-plus/icons-vue';
import type { FormDesignerDisplayFieldItem } from '@/service/api/form-designer';
import StandardDialog from '@/components/common/standard-dialog.vue';
import MemberFieldView from '@/views/form-designer/modules/canvas/member-field-view.vue';
import DepartmentFieldView from '@/views/form-designer/modules/canvas/department-field-view.vue';
import {
  type ReceiveScopeState,
  type ReceiveScopeTabKey,
  cloneReceiveScopeState,
  normalizeReceiveScopeMutex,
  resolveReceiveScopeSummary,
  validateReceiveScopeState,
} from './receive-scope';
import TipCircle from './tip-circle.vue';

defineOptions({ name: 'ReceiveScopePickerDialog' });

const props = withDefaults(
  defineProps<{
    formMemberFieldOptions: FormDesignerDisplayFieldItem[];
    hasBusinessScenario: boolean;
    allowFormMemberFields?: boolean;
  }>(),
  {
    allowFormMemberFields: true,
  },
);

const visible = defineModel<boolean>('visible', { required: true });
const scopeModel = defineModel<ReceiveScopeState>('modelValue', { required: true });

const MEMBER_PICKER_SETTINGS = { scope: 'all_members' };
const DEPARTMENT_PICKER_SETTINGS = {
  scope: 'all',
  allowSelectParent: true,
  maxCount: 50,
  buttonText: '选择组织',
};

const NAV_ITEMS: Array<{
  key: ReceiveScopeTabKey;
  label: string;
  group: 'fixed' | 'dynamic';
  icon: typeof User;
}> = [
  { key: 'all_staff', label: '企业全员', group: 'fixed', icon: OfficeBuilding },
  { key: 'org_tree', label: '按组织树', group: 'fixed', icon: Grid },
  { key: 'specified_users', label: '指定人员', group: 'fixed', icon: User },
  { key: 'form_designer', label: '表单成员字段', group: 'dynamic', icon: UserFilled },
];

const activeTab = ref<ReceiveScopeTabKey>('all_staff');
const draft = ref<ReceiveScopeState>(cloneReceiveScopeState(scopeModel.value));

watch(
  () => visible.value,
  (open) => {
    if (!open) return;
    draft.value = normalizeReceiveScopeMutex(cloneReceiveScopeState(scopeModel.value));
    if (!props.allowFormMemberFields) {
      draft.value.formDesigner = false;
      draft.value.formMemberFields = [];
    } else {
      // 选项尚未加载时不要清空已选动态字段（复用场景常见）
      const optionIds = new Set(props.formMemberFieldOptions.map((item) => item.field_id));
      if (optionIds.size > 0) {
        draft.value.formMemberFields = draft.value.formMemberFields.filter((item) =>
          optionIds.has(item.fieldKey),
        );
        if (!draft.value.formMemberFields.length) {
          draft.value.formDesigner = false;
        }
      }
    }
    draft.value = normalizeReceiveScopeMutex(draft.value);
    activeTab.value = 'all_staff';
  },
);

const fixedNavItems = computed(() => NAV_ITEMS.filter((item) => item.group === 'fixed'));
const dynamicNavItems = computed(() =>
  props.allowFormMemberFields ? NAV_ITEMS.filter((item) => item.group === 'dynamic') : [],
);

const tabBadges = computed(() => ({
  all_staff: draft.value.allStaff ? 1 : 0,
  org_tree: draft.value.recipientDepartments.length,
  specified_users: draft.value.recipientMembers.length,
  form_member: draft.value.formMemberFields.length,
}));

function navBadgeText(key: ReceiveScopeTabKey) {
  if (key === 'all_staff') return draft.value.allStaff ? '已选' : '';
  if (key === 'org_tree') {
    const n = tabBadges.value.org_tree;
    return n ? `${n} 个组织` : '';
  }
  if (key === 'specified_users') {
    const n = tabBadges.value.specified_users;
    return n ? `${n} 人` : '';
  }
  const n = tabBadges.value.form_member;
  return n ? `${n} 个字段` : '';
}

function clearFixedRecipientsExceptAllStaff() {
  draft.value.orgTree = false;
  draft.value.recipientDepartments = [];
  draft.value.specifiedUsers = false;
  draft.value.recipientMembers = [];
}

function clearDynamicRecipients() {
  draft.value.formDesigner = false;
  draft.value.formMemberFields = [];
}

function handleAllStaffChange(enabled: boolean) {
  draft.value.allStaff = enabled;
  if (enabled) {
    clearFixedRecipientsExceptAllStaff();
    clearDynamicRecipients();
  }
}

function handleOrgTreeChange(enabled: boolean) {
  draft.value.orgTree = enabled;
  if (enabled) {
    draft.value.allStaff = false;
  }
  if (!enabled) {
    draft.value.recipientDepartments = [];
  }
}

function handleSpecifiedUsersChange(enabled: boolean) {
  draft.value.specifiedUsers = enabled;
  if (enabled) {
    draft.value.allStaff = false;
  }
  if (!enabled) {
    draft.value.recipientMembers = [];
  }
}

function isFormMemberFieldChecked(fieldId: string) {
  return draft.value.formMemberFields.some((item) => item.fieldKey === fieldId);
}

function toggleFormMemberField(field: FormDesignerDisplayFieldItem, checked: boolean) {
  if (!checked) {
    draft.value.formMemberFields = draft.value.formMemberFields.filter(
      (item) => item.fieldKey !== field.field_id,
    );
    if (!draft.value.formMemberFields.length) {
      draft.value.formDesigner = false;
    }
    return;
  }
  if (draft.value.allStaff) {
    draft.value.allStaff = false;
    ElMessage.info('已取消「企业全员」，改为按表单成员字段接收');
  }
  draft.value.formDesigner = true;
  if (isFormMemberFieldChecked(field.field_id)) return;
  draft.value.formMemberFields = [
    ...draft.value.formMemberFields,
    {
      fieldKey: field.field_id,
      fieldLabel: field.label,
      fieldType: field.type,
    },
  ];
}

function handleConfirm() {
  if (!props.allowFormMemberFields) {
    draft.value.formDesigner = false;
    draft.value.formMemberFields = [];
  }
  draft.value = normalizeReceiveScopeMutex(draft.value);
  const message = validateReceiveScopeState(draft.value);
  if (message) {
    ElMessage.warning(message);
    return;
  }
  scopeModel.value = cloneReceiveScopeState(draft.value);
  visible.value = false;
}

function handleCancel() {
  visible.value = false;
}
</script>

<template>
  <StandardDialog
    v-model="visible"
    title="配置接收范围"
    width="880px"
    class="message-push-receive-scope-dialog"
    footer-align="space-between"
  >
    <div class="message-push-receive-scope-dialog__title-row">
      <span>选择接收方式</span>
      <TipCircle content="企业全员不可与其它方式同选；组织、指定人、表单成员字段可叠加。" />
    </div>
    <div class="message-push-receive-scope-dialog__body">
      <nav class="message-push-receive-scope-nav" aria-label="接收方式">
        <p class="message-push-receive-scope-nav__group-title">固定通知</p>
        <button
          v-for="item in fixedNavItems"
          :key="item.key"
          type="button"
          class="message-push-receive-scope-nav__item"
          :class="{ 'is-active': activeTab === item.key }"
          @click="activeTab = item.key"
        >
          <ElIcon class="message-push-receive-scope-nav__icon">
            <component :is="item.icon" />
          </ElIcon>
          <span class="message-push-receive-scope-nav__label">{{ item.label }}</span>
          <span v-if="navBadgeText(item.key)" class="message-push-receive-scope-nav__badge">
            {{ navBadgeText(item.key) }}
          </span>
          <ElIcon class="message-push-receive-scope-nav__arrow">
            <ArrowRight />
          </ElIcon>
        </button>

        <template v-if="dynamicNavItems.length">
          <p class="message-push-receive-scope-nav__group-title">表单动态</p>
          <button
            v-for="item in dynamicNavItems"
            :key="item.key"
            type="button"
            class="message-push-receive-scope-nav__item"
            :class="{ 'is-active': activeTab === item.key }"
            @click="activeTab = item.key"
          >
            <ElIcon class="message-push-receive-scope-nav__icon">
              <component :is="item.icon" />
            </ElIcon>
            <span class="message-push-receive-scope-nav__label">{{ item.label }}</span>
            <span v-if="navBadgeText(item.key)" class="message-push-receive-scope-nav__badge">
              {{ navBadgeText(item.key) }}
            </span>
            <ElIcon class="message-push-receive-scope-nav__arrow">
              <ArrowRight />
            </ElIcon>
          </button>
        </template>
      </nav>

      <section class="message-push-receive-scope-panel-wrap">
        <div v-if="activeTab === 'all_staff'" class="message-push-receive-scope-panel">
          <p class="message-push-receive-scope-panel__title">企业全员</p>
          <p class="message-push-receive-scope-panel__desc">
            通知企业内全部成员。与组织、指定人员、表单成员字段不可同时选择。
          </p>
          <ElCheckbox
            :model-value="draft.allStaff"
            @change="(val) => handleAllStaffChange(Boolean(val))"
          >
            启用企业全员
          </ElCheckbox>
        </div>

        <div v-else-if="activeTab === 'org_tree'" class="message-push-receive-scope-panel">
          <p class="message-push-receive-scope-panel__title">按组织树选择</p>
          <p class="message-push-receive-scope-panel__desc">
            按部门通知；可与指定人员、表单成员字段叠加（发送时去重）。
          </p>
          <ElCheckbox
            :model-value="draft.orgTree"
            @change="(val) => handleOrgTreeChange(Boolean(val))"
          >
            启用按组织树选择
          </ElCheckbox>
          <DepartmentFieldView
            v-if="draft.orgTree"
            v-model="draft.recipientDepartments"
            multiple
            variant="runtime-bare"
            :special-settings="DEPARTMENT_PICKER_SETTINGS"
            class="message-push-receive-scope-panel__picker"
          />
        </div>

        <div v-else-if="activeTab === 'specified_users'" class="message-push-receive-scope-panel">
          <p class="message-push-receive-scope-panel__title">指定人员</p>
          <p class="message-push-receive-scope-panel__desc">
            固定抄送指定人；可与组织、表单成员字段叠加，不可与企业全员同时选。
          </p>
          <ElCheckbox
            :model-value="draft.specifiedUsers"
            @change="(val) => handleSpecifiedUsersChange(Boolean(val))"
          >
            启用指定人员
          </ElCheckbox>
          <MemberFieldView
            v-if="draft.specifiedUsers"
            v-model="draft.recipientMembers"
            multiple
            variant="runtime-bare"
            :special-settings="MEMBER_PICKER_SETTINGS"
            class="message-push-receive-scope-panel__picker"
          />
        </div>

        <div v-else class="message-push-receive-scope-panel">
          <p class="message-push-receive-scope-panel__title">表单成员字段</p>
          <p class="message-push-receive-scope-panel__desc">
            按单据成员字段通知相关人；可与组织 /
            指定人员叠加。勾选字段时若已启用企业全员，将自动取消全员。
          </p>
          <p v-if="!hasBusinessScenario" class="message-push-receive-scope-panel__empty">
            请先选择业务场景，再配置表单成员字段。
          </p>
          <div
            v-else-if="!formMemberFieldOptions.length"
            class="message-push-receive-scope-panel__empty"
          >
            当前表单暂无成员单选 / 成员多选字段。
          </div>
          <div v-else class="message-push-receive-scope-field-list">
            <p v-if="draft.allStaff" class="message-push-receive-scope-panel__hint">
              当前仍启用企业全员；勾选下方字段后会自动取消全员。
            </p>
            <label
              v-for="field in formMemberFieldOptions"
              :key="field.field_id"
              class="message-push-receive-scope-field-list__item"
            >
              <ElCheckbox
                :model-value="isFormMemberFieldChecked(field.field_id)"
                @change="(val) => toggleFormMemberField(field, Boolean(val))"
              />
              <span class="message-push-receive-scope-field-list__body">
                <span class="message-push-receive-scope-field-list__name">{{ field.label }}</span>
                <span class="message-push-receive-scope-field-list__meta">
                  {{ field.type === 'member_multi' ? '成员多选' : '成员单选' }}
                </span>
              </span>
            </label>
          </div>
        </div>
      </section>
    </div>

    <p class="message-push-receive-scope-dialog__summary">
      当前配置：{{ resolveReceiveScopeSummary(draft) }}
    </p>

    <template #footer>
      <ElButton @click="handleCancel">取消</ElButton>
      <ElButton type="primary" @click="handleConfirm">确认</ElButton>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
.message-push-receive-scope-dialog__title-row {
  display: flex;
  align-items: center;
  gap: 4px;
  margin: 0 0 12px;
  color: #303133;
  font-size: 13px;
  font-weight: 500;
  line-height: 18px;
}

.message-push-receive-scope-dialog__body {
  display: flex;
  min-height: 380px;
  overflow: hidden;
  border: 1px solid #e4e7ed;
  border-radius: 8px;
  background: #fff;
}

.message-push-receive-scope-nav {
  display: flex;
  flex-shrink: 0;
  flex-direction: column;
  width: 220px;
  padding: 8px;
  border-right: 1px solid #e4e7ed;
  background: #f7f8fa;
  gap: 4px;
}

.message-push-receive-scope-nav__group-title {
  margin: 8px 8px 4px;
  color: #909399;
  font-size: 12px;
  font-weight: 600;
  line-height: 18px;
}

.message-push-receive-scope-nav__item {
  display: flex;
  width: 100%;
  align-items: center;
  gap: 8px;
  padding: 10px 12px;
  border: 1px solid transparent;
  border-radius: 8px;
  background: #fff;
  color: #303133;
  font-size: 13px;
  line-height: 20px;
  text-align: left;
  cursor: pointer;
  transition:
    border-color 0.15s ease,
    background-color 0.15s ease,
    box-shadow 0.15s ease;

  &:hover:not(.is-disabled) {
    border-color: #c6e2ff;
    background: #f0f7ff;
    box-shadow: 0 1px 2px rgb(22 119 255 / 8%);
  }

  &.is-active {
    border-color: #91caff;
    background: #e6f4ff;
    color: #1677ff;
    box-shadow: 0 1px 3px rgb(22 119 255 / 12%);

    .message-push-receive-scope-nav__arrow {
      opacity: 1;
    }
  }

  &.is-disabled {
    opacity: 0.45;
    cursor: not-allowed;
    box-shadow: none;
  }
}

.message-push-receive-scope-nav__icon {
  flex-shrink: 0;
  font-size: 16px;
}

.message-push-receive-scope-nav__label {
  min-width: 0;
  flex: 1;
  font-weight: 500;
}

.message-push-receive-scope-nav__badge {
  flex-shrink: 0;
  padding: 0 6px;
  border-radius: 999px;
  background: rgb(22 119 255 / 10%);
  color: #1677ff;
  font-size: 11px;
  line-height: 18px;
}

.message-push-receive-scope-nav__arrow {
  flex-shrink: 0;
  opacity: 0.35;
  font-size: 14px;
}

.message-push-receive-scope-panel-wrap {
  min-width: 0;
  flex: 1;
  overflow: auto;
}

.message-push-receive-scope-panel {
  display: flex;
  flex-direction: column;
  gap: 12px;
  padding: 20px;
}

.message-push-receive-scope-panel__title {
  margin: 0;
  color: #1f2329;
  font-size: 15px;
  font-weight: 600;
  line-height: 22px;
}

.message-push-receive-scope-panel__desc {
  margin: 0;
  color: #909399;
  font-size: 13px;
  line-height: 20px;
}

.message-push-receive-scope-panel__empty {
  margin: 0;
  padding: 32px 0;
  color: #c0c4cc;
  font-size: 13px;
  text-align: center;
}

.message-push-receive-scope-panel__hint {
  margin: 0 0 4px;
  padding: 8px 10px;
  border-radius: 6px;
  background: #f4f8ff;
  color: #3d6eb5;
  font-size: 12px;
  line-height: 18px;
}

.message-push-receive-scope-panel__picker {
  margin-top: 4px;
}

.message-push-receive-scope-field-list {
  display: flex;
  flex-direction: column;
  gap: 8px;
}

.message-push-receive-scope-field-list__item {
  display: flex;
  align-items: flex-start;
  gap: 10px;
  padding: 12px 14px;
  border: 1px solid #e4e7ed;
  border-radius: 8px;
  background: #fafbfc;
  cursor: pointer;
  transition: border-color 0.15s ease;

  &:hover {
    border-color: #c6e2ff;
  }
}

.message-push-receive-scope-field-list__body {
  display: flex;
  min-width: 0;
  flex: 1;
  flex-direction: column;
  gap: 2px;
}

.message-push-receive-scope-field-list__name {
  color: #303133;
  font-size: 13px;
  font-weight: 500;
  line-height: 20px;
}

.message-push-receive-scope-field-list__meta {
  color: #909399;
  font-size: 12px;
  line-height: 18px;
}

.message-push-receive-scope-dialog__summary {
  margin: 12px 0 0;
  padding: 10px 12px;
  border-radius: 6px;
  background: #f5f7fa;
  color: #606266;
  font-size: 12px;
  line-height: 20px;
}
</style>
