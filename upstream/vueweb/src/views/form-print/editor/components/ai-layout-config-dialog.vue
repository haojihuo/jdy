<script setup lang="ts">
import { computed, reactive, watch } from 'vue';
import StandardDialog from '@/components/common/standard-dialog.vue';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import { listSubformContainers } from '../utils/subform-containers';

const NON_BINDABLE_TYPES = new Set([
  'subform',
  'child_table',
  'divider',
  'tabs',
  'query',
  'select_data',
]);

const props = defineProps<{
  modelValue: boolean;
  fields: PersistedFieldSchema[];
  systemId?: number;
  columnId?: number;
  formTitle?: string;
}>();

const emit = defineEmits<{
  'update:modelValue': [val: boolean];
  submit: [body: Record<string, unknown>];
}>();

const visible = computed({
  get: () => props.modelValue,
  set: (v) => emit('update:modelValue', v),
});

const form = reactive({
  templateName: '',
  paperType: 'A4' as 'A4' | 'A3',
  orientation: 'portrait' as 'portrait' | 'landscape',
  selectedMainFields: [] as string[],
  selectedSubforms: [] as string[],
  subformFieldMap: {} as Record<string, string[]>,
  layoutRequirement: '',
  styleRequirement: '',
  signatureRequirement: '',
});

watch(
  () => props.formTitle,
  (v) => {
    if (v && !form.templateName) form.templateName = v;
  },
  { immediate: true },
);

const columnCount = computed(() => {
  if (form.paperType === 'A3') return form.orientation === 'landscape' ? 10 : 8;
  return form.orientation === 'landscape' ? 10 : 8;
});

const subformContainers = computed(() => listSubformContainers(props.fields));

const mainFields = computed(() =>
  props.fields.filter((f) => !f.parentId && !NON_BINDABLE_TYPES.has(f.type) && !f.tabId),
);

function getSubformChildren(parentId: string): PersistedFieldSchema[] {
  return props.fields.filter((f) => f.parentId === parentId && !NON_BINDABLE_TYPES.has(f.type));
}

const allMainSelected = computed({
  get: () =>
    form.selectedMainFields.length === mainFields.value.length && mainFields.value.length > 0,
  set: (v) => {
    form.selectedMainFields = v ? mainFields.value.map((f) => f.id) : [];
  },
});

function onSubformToggle(sfId: string, checked: boolean): void {
  if (checked) {
    if (!form.selectedSubforms.includes(sfId)) form.selectedSubforms.push(sfId);
    if (!form.subformFieldMap[sfId]) {
      form.subformFieldMap[sfId] = getSubformChildren(sfId).map((f) => f.id);
    }
  } else {
    const idx = form.selectedSubforms.indexOf(sfId);
    if (idx >= 0) form.selectedSubforms.splice(idx, 1);
    delete form.subformFieldMap[sfId];
  }
}

function toggleAllSubformFields(sfId: string, checked: boolean): void {
  form.subformFieldMap[sfId] = checked ? getSubformChildren(sfId).map((f) => f.id) : [];
}

function fieldTypeLabel(type: string): string {
  const map: Record<string, string> = {
    input_text: '文本',
    textarea: '多行文本',
    number: '数字',
    date_time: '日期',
    date_range: '日期范围',
    radio: '单选',
    checkbox: '复选框',
    select: '下拉单选',
    multi_select: '下拉多选',
    member_picker: '成员',
    member_multi: '成员多选',
    department_picker: '部门',
    department_multi: '部门多选',
    serial_number: '流水号',
    signature_pad: '签字',
    image_upload: '图片',
    attachment: '附件',
    rich_text: '富文本',
    select_data: '选择数据',
  };
  return map[type] ?? type;
}

function onSubmit(): void {
  if (!form.templateName.trim()) return;

  const selectedMainDefs = mainFields.value.filter((f) => form.selectedMainFields.includes(f.id));
  const mainFieldsPayload = selectedMainDefs.map((f) => ({
    fieldCode: f.code,
    label: f.label,
    type: f.type,
    remark: '',
  }));

  const subformsPayload = form.selectedSubforms.map((sfId) => {
    const sf = subformContainers.value.find((s) => s.id === sfId)!;
    const selIds = form.subformFieldMap[sfId] ?? [];
    const children = getSubformChildren(sfId).filter((c) => selIds.includes(c.id));
    return {
      subformName: sf.label,
      subformId: sf.id,
      subformCode: sf.code,
      fields: children.map((c) => ({
        fieldCode: c.code,
        label: c.label,
        type: c.type,
        remark: '',
      })),
    };
  });

  const body: Record<string, unknown> = {
    templateName: form.templateName.trim(),
    paperType: form.paperType,
    orientation: form.orientation === 'portrait' ? '纵向' : '横向',
    columnCount: columnCount.value,
    systemId: props.systemId ?? 0,
    columnId: props.columnId ?? 0,
    mainFields: mainFieldsPayload,
    subforms: subformsPayload,
    layoutRequirement: form.layoutRequirement.trim() || '',
    styleRequirement: form.styleRequirement.trim() || '',
    signatureRequirement: form.signatureRequirement.trim() || '',
  };

  emit('submit', body);
  visible.value = false;
}

function onOpen(): void {
  if (!form.templateName && props.formTitle) form.templateName = props.formTitle;
  if (form.selectedMainFields.length === 0) {
    form.selectedMainFields = mainFields.value.map((f) => f.id);
  }
  if (form.selectedSubforms.length === 0) {
    for (const sf of subformContainers.value) {
      form.selectedSubforms.push(sf.id);
      form.subformFieldMap[sf.id] = getSubformChildren(sf.id).map((f) => f.id);
    }
  }
}
</script>

<template>
  <StandardDialog
    v-model="visible"
    title="AI 智能排版"
    width="720px"
    :show-fullscreen="false"
    :close-on-click-modal="false"
    @open="onOpen"
  >
    <ElForm label-width="100px" @submit.prevent="onSubmit">
      <ElFormItem label="模板名称" required>
        <ElInput v-model="form.templateName" placeholder="请输入打印模板名称" />
      </ElFormItem>

      <ElFormItem label="纸张类型">
        <ElRadioGroup v-model="form.paperType">
          <ElRadio value="A4">A4</ElRadio>
          <ElRadio value="A3">A3</ElRadio>
        </ElRadioGroup>
      </ElFormItem>

      <ElFormItem label="方向">
        <ElRadioGroup v-model="form.orientation">
          <ElRadio value="portrait">纵向</ElRadio>
          <ElRadio value="landscape">横向</ElRadio>
        </ElRadioGroup>
      </ElFormItem>

      <ElFormItem label="列数">
        <ElInputNumber :model-value="columnCount" disabled :min="4" :max="12" />
        <span class="text-hint">根据纸张自动计算</span>
      </ElFormItem>

      <ElDivider content-position="left">主表字段</ElDivider>

      <div class="field-select-area">
        <ElCheckbox
          v-model="allMainSelected"
          :indeterminate="
            form.selectedMainFields.length > 0 && form.selectedMainFields.length < mainFields.length
          "
        >
          全选
        </ElCheckbox>
        <ElCheckboxGroup v-model="form.selectedMainFields" class="field-checkbox-grid">
          <ElCheckbox v-for="f in mainFields" :key="f.id" :value="f.id" :label="f.id">
            {{ f.label }}
            <span class="field-type-tag">{{ fieldTypeLabel(f.type) }}</span>
          </ElCheckbox>
        </ElCheckboxGroup>
      </div>

      <template v-if="subformContainers.length > 0">
        <ElDivider content-position="left">子表字段</ElDivider>
        <div v-for="sf in subformContainers" :key="sf.id" class="subform-section">
          <ElCheckbox
            :model-value="form.selectedSubforms.includes(sf.id)"
            class="subform-header-check"
            @update:model-value="(v: boolean) => onSubformToggle(sf.id, v)"
          >
            <strong>{{ sf.label }}</strong>
          </ElCheckbox>
          <div v-if="form.selectedSubforms.includes(sf.id)" class="subform-fields">
            <ElCheckbox
              :model-value="
                (form.subformFieldMap[sf.id]?.length ?? 0) === getSubformChildren(sf.id).length
              "
              :indeterminate="
                (form.subformFieldMap[sf.id]?.length ?? 0) > 0 &&
                (form.subformFieldMap[sf.id]?.length ?? 0) < getSubformChildren(sf.id).length
              "
              @update:model-value="(v: boolean) => toggleAllSubformFields(sf.id, v)"
            >
              全选
            </ElCheckbox>
            <ElCheckboxGroup v-model="form.subformFieldMap[sf.id]" class="field-checkbox-grid">
              <ElCheckbox
                v-for="c in getSubformChildren(sf.id)"
                :key="c.id"
                :value="c.id"
                :label="c.id"
              >
                {{ c.label }}
                <span class="field-type-tag">{{ fieldTypeLabel(c.type) }}</span>
              </ElCheckbox>
            </ElCheckboxGroup>
          </div>
        </div>
      </template>

      <ElDivider content-position="left">可选需求描述</ElDivider>

      <ElFormItem label="布局需求">
        <ElInput
          v-model="form.layoutRequirement"
          type="textarea"
          :rows="2"
          placeholder="例如：标题大字居中，主表每行显示4对字段，子表在中间，底部签字区两行"
        />
      </ElFormItem>

      <ElFormItem label="样式需求">
        <ElInput
          v-model="form.styleRequirement"
          type="textarea"
          :rows="2"
          placeholder="例如：标签蓝色背景，数值字段右对齐，标题字号20"
        />
      </ElFormItem>

      <ElFormItem label="签字区需求">
        <ElInput
          v-model="form.signatureRequirement"
          type="textarea"
          :rows="2"
          placeholder="例如：底部两行签字，每行2个签字位，行高60"
        />
      </ElFormItem>
    </ElForm>

    <template #footer>
      <ElButton @click="visible = false">取消</ElButton>
      <ElButton type="primary" :disabled="!form.templateName.trim()" @click="onSubmit">
        开始生成
      </ElButton>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
.text-hint {
  margin-left: 8px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.field-select-area {
  padding: 0 12px 12px;
}

.field-checkbox-grid {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 0;
  margin-top: 4px;

  :deep(.el-checkbox) {
    width: 200px;
    margin-right: 0;
  }
}

.field-type-tag {
  font-size: 11px;
  color: var(--el-text-color-placeholder);
  margin-left: 2px;
}

.subform-section {
  padding: 0 12px 8px;
}

.subform-header-check {
  margin-bottom: 4px;
}

.subform-fields {
  padding-left: 24px;
}
</style>
