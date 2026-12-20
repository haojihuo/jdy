<script setup lang="ts">
import { computed } from 'vue';
import { ElButton, ElOption, ElSelect } from 'element-plus';
import { MemberPickerCancelledError, openMemberPicker } from '@/features/member-picker';
import type { FieldSchema } from '../../../types/schema';
import { normalizeMemberScopeRefs } from '../../../utils/member-field-utils';
import PropertySwitch from '../shared/property-switch.vue';
import PropertyTextInput from '../shared/property-text-input.vue';

defineOptions({ name: 'PropMemberSpecial' });

export type MemberScopeRef = { id: string; name: string };

const props = defineProps<{
  field: FieldSchema;
  allFields: FieldSchema[];
  updateValue: (path: string, value: unknown) => void;
}>();

const isSingle = computed(() => props.field.type === 'member_picker');

const buttonText = computed({
  get: () => String(props.field.specialSettings.buttonText ?? '选择成员'),
  set: (v: string) => props.updateValue('specialSettings.buttonText', v),
});

const scope = computed({
  get: () => String(props.field.specialSettings.scope ?? 'all_members'),
  set: (v: string) => {
    props.updateValue('specialSettings.scope', v);
    if (v !== 'by_department_field') {
      props.updateValue('specialSettings.relatedDepartmentFieldId', '');
    }
    if (v !== 'custom') {
      props.updateValue('specialSettings.customScopeMembers', []);
    }
  },
});

const customScopeMembers = computed({
  get: () => normalizeMemberScopeRefs(props.field.specialSettings.customScopeMembers),
  set: (members: MemberScopeRef[]) => {
    props.updateValue('specialSettings.customScopeMembers', members);
  },
});

const customScopeSummary = computed(() => {
  const members = customScopeMembers.value;
  if (!members.length) return '未设置成员，请点击「设置」选择可选成员';
  if (members.length <= 3) {
    return `已选：${members.map((m) => m.name).join('、')}（共 ${members.length} 人）`;
  }
  const preview = members
    .slice(0, 3)
    .map((m) => m.name)
    .join('、');
  return `已选：${preview} 等 ${members.length} 人`;
});

async function openCustomScopePicker(): Promise<void> {
  try {
    const { members } = await openMemberPicker({
      title: '选择成员',
      selectedIds: customScopeMembers.value.map((m) => m.id),
      selectedMembers: customScopeMembers.value.map((m) => ({
        id: m.id,
        name: m.name,
        jobNo: '',
        department: '',
        orgId: '',
        permissionRole: 'employee',
        status: 'normal',
      })),
      params: {
        scene: 'form-designer-member-scope',
        fieldId: props.field.id,
        fieldType: props.field.type,
      },
    });
    customScopeMembers.value = members.map((m) => ({ id: m.id, name: m.name }));
  } catch (error) {
    if (error instanceof MemberPickerCancelledError) return;
    throw error;
  }
}

const relatedDepartmentFieldId = computed({
  get: () => String(props.field.specialSettings.relatedDepartmentFieldId ?? ''),
  set: (v: string) => props.updateValue('specialSettings.relatedDepartmentFieldId', v),
});

const allowSelf = computed({
  get: () => props.field.specialSettings.allowSelf !== false,
  set: (v: boolean) => props.updateValue('specialSettings.allowSelf', v),
});

const defaultCurrentAccount = computed({
  get: () => Boolean(props.field.specialSettings.defaultCurrentAccount),
  set: (v: boolean) => props.updateValue('specialSettings.defaultCurrentAccount', v),
});

const departmentFieldOptions = computed(() => {
  const list: Array<{ id: string; label: string }> = [];
  const stack = [...(props.allFields || [])];
  while (stack.length) {
    const f = stack.shift();
    if (!f) {
      // no-op
    } else {
      if (
        f.id !== props.field.id &&
        (f.type === 'department_picker' || f.type === 'department_multi')
      ) {
        list.push({ id: f.id, label: f.label });
      }
      if (Array.isArray(f.children) && f.children.length) stack.push(...f.children);
    }
  }
  return list;
});

/** 已关联的部门控件被删除：下拉显示占位而非残留 id，并提示重新选择 */
const relatedDepartmentMissing = computed(
  () =>
    scope.value === 'by_department_field' &&
    Boolean(relatedDepartmentFieldId.value) &&
    !departmentFieldOptions.value.some((opt) => opt.id === relatedDepartmentFieldId.value),
);

const relatedDepartmentSelectValue = computed({
  get: () => (relatedDepartmentMissing.value ? '' : relatedDepartmentFieldId.value),
  set: (v: string) => {
    relatedDepartmentFieldId.value = v;
  },
});
</script>

<template>
  <div class="org-special">
    <div class="org-special__block">
      <div class="org-special__label">按钮文案</div>
      <PropertyTextInput v-model="buttonText" placeholder="选择成员" />
    </div>

    <div class="org-special__block">
      <div class="org-special__label">可选范围</div>
      <ElSelect v-model="scope" class="org-special__select">
        <ElOption label="全部成员" value="all_members" />
        <ElOption label="自定义" value="custom" />
        <ElOption label="由部门字段确定" value="by_department_field" />
      </ElSelect>
    </div>

    <div v-if="scope === 'by_department_field'" class="org-special__block">
      <div class="org-special__label">关联部门控件</div>
      <ElSelect
        v-model="relatedDepartmentSelectValue"
        class="org-special__select"
        placeholder="请选择部门控件"
      >
        <ElOption label="请选择部门控件" value="" />
        <ElOption
          v-for="opt in departmentFieldOptions"
          :key="opt.id"
          :label="opt.label"
          :value="opt.id"
        />
      </ElSelect>
      <p
        v-if="relatedDepartmentMissing"
        class="org-special__tip org-special__tip--danger"
        role="alert"
      >
        原关联的部门控件已删除，请重新选择；未重新选择前，填写时将无法选择成员。
      </p>
      <p v-else class="org-special__tip">
        {{
          departmentFieldOptions.length
            ? '成员选择范围将根据所选部门控件的值自动过滤。'
            : '当前还没有可关联的部门控件，请先在表单中添加部门单选或部门多选。'
        }}
      </p>
    </div>

    <div v-if="scope === 'custom'" class="org-special__block">
      <ElButton class="org-special__setup-btn" @click="openCustomScopePicker">设置</ElButton>
      <p class="org-special__tip">{{ customScopeSummary }}</p>
    </div>

    <div class="org-special__switch-row">
      <span class="org-special__switch-label">允许选择自己</span>
      <PropertySwitch v-model="allowSelf" />
    </div>

    <div v-if="isSingle" class="org-special__block">
      <div class="org-special__switch-row">
        <span class="org-special__switch-label">默认当前账号</span>
        <PropertySwitch v-model="defaultCurrentAccount" />
      </div>
      <p class="org-special__tip">开启后，当前登录账号会自动作为默认值，无需用户再次选择。</p>
    </div>
  </div>
</template>

<style scoped lang="scss">
$props-border: #e8ebee;

.org-special {
  width: 100%;
  display: flex;
  flex-direction: column;
  gap: 16px;
  margin-bottom: 4px;
}

.org-special__block {
  width: 100%;
}

.org-special__label {
  margin: 0 0 8px;
  font-size: 13px;
  font-weight: 600;
  color: #303133;
}

.org-special__select {
  width: 100%;

  :deep(.el-select__wrapper) {
    min-height: 36px;
    border-radius: 6px;
    box-shadow: 0 0 0 1px $props-border inset;
  }

  :deep(.el-select__wrapper.is-focused) {
    box-shadow: 0 0 0 1px var(--el-color-primary) inset;
  }
}

.org-special__switch-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  padding: 10px 12px;
  border: 1px solid $props-border;
  border-radius: 8px;
  background: #fff;
}

.org-special__switch-label {
  font-size: 13px;
  font-weight: 600;
  color: #303133;
}

.org-special__setup-btn {
  width: 100%;
  height: 36px;
  border-radius: 6px;
}

.org-special__tip {
  margin: 8px 0 0;
  font-size: 12px;
  line-height: 1.5;
  color: #909399;
}

.org-special__tip--danger {
  color: var(--el-color-danger);
}
</style>
