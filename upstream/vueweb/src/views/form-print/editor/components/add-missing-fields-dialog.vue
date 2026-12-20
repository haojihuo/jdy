<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import StandardDialog from '@/components/common/standard-dialog.vue';
import type { PersistedFieldSchema } from '@/views/form-designer/types/schema';
import { appendSimpleFieldsToDefinition } from '@/views/form-print/service/append-simple-fields';
import {
  isNoFormDefinitionError,
  messageAfterAppendFields,
  messageCannotAppendFields,
} from '@/views/form-print/service/user-facing-messages';
import type { BoundFieldRef } from '../utils/field-mismatch';
import {
  type AddableFieldItem,
  type ManualFieldItem,
  classifyAddableFields,
  collectSubformLabelsFromTemplate,
} from '../utils/classify-addable-fields';
import type { TemplateData } from '../types';

defineOptions({ name: 'AddMissingFieldsDialog' });

const props = defineProps<{
  systemId?: number;
  columnId?: number;
  fields: PersistedFieldSchema[];
  missing: BoundFieldRef[];
  templateData?: TemplateData | null;
  /** 选用的模板名，仅展示 */
  templateName?: string;
}>();

const emit = defineEmits<{
  /** 写入成功，父级应刷新 fields */
  applied: [payload: { fields: PersistedFieldSchema[]; addedCount: number }];
  closed: [];
}>();

const visible = defineModel<boolean>({ required: true });

const addable = ref<AddableFieldItem[]>([]);
const manual = ref<ManualFieldItem[]>([]);
const submitting = ref(false);

const checkedCount = computed(() => addable.value.filter((i) => i.checked).length);
const allChecked = computed(
  () => addable.value.length > 0 && addable.value.every((i) => i.checked),
);

function rebuild(): void {
  const tables = props.templateData?.subformRegions?.flatMap((r) => r.tables) ?? [];
  const labels = collectSubformLabelsFromTemplate(tables);
  const result = classifyAddableFields(props.missing, props.fields, {
    subformLabels: labels,
  });
  addable.value = result.addable.map((i) => ({ ...i, checked: true }));
  manual.value = result.manual;
}

watch(
  () => [visible.value, props.missing, props.fields] as const,
  ([v]) => {
    if (v) rebuild();
  },
);

watch(visible, (v, was) => {
  if (was && !v) emit('closed');
});

function toggleAll(val: boolean): void {
  for (const item of addable.value) item.checked = val;
}

function onSkip(): void {
  visible.value = false;
}

async function onConfirm(): Promise<void> {
  const systemId = props.systemId;
  const columnId = props.columnId;
  if (!systemId || !columnId) {
    ElMessage.error('缺少系统或栏目信息，无法写入表单字段');
    return;
  }
  if (!checkedCount.value) {
    onSkip();
    return;
  }

  // 子表列勾选但父表未勾选且表单也没有 → 提示
  const checkedSf = new Set(
    addable.value.filter((i) => i.kind === 'subform' && i.checked).map((i) => i.fieldCode),
  );
  const orphanChildren = addable.value.filter((i) => {
    if (i.kind !== 'child' || !i.checked || !i.subformFieldId) return false;
    const parentExists = props.fields.some(
      (f) =>
        !f.parentId &&
        f.type === 'subform' &&
        (f.id === i.subformFieldId || f.code === i.subformFieldId),
    );
    return !parentExists && !checkedSf.has(i.subformFieldId);
  });
  if (orphanChildren.length) {
    ElMessage.warning('请同时勾选对应的子表，或先取消勾选其子表字段');
    return;
  }

  submitting.value = true;
  try {
    const res = await appendSimpleFieldsToDefinition({
      system_id: systemId,
      column_id: columnId,
      items: addable.value,
    });
    if (res.addedCount > 0) {
      ElMessage.success(messageAfterAppendFields(res.addedCount));
    } else {
      ElMessage.info(messageAfterAppendFields(0));
    }
    emit('applied', res);
    visible.value = false;
  } catch (e: unknown) {
    if (isNoFormDefinitionError(e)) {
      ElMessage.warning(messageCannotAppendFields(false));
    } else {
      const msg =
        e instanceof Error && e.message.trim() ? e.message : messageCannotAppendFields(true);
      ElMessage.warning(msg);
    }
  } finally {
    submitting.value = false;
  }
}
</script>

<template>
  <StandardDialog
    v-model="visible"
    title="补齐表单字段"
    width="640px"
    :show-fullscreen="false"
    footer-align="space-between"
  >
    <div class="amf">
      <p class="amf__hint">
        选用「{{
          templateName || '平台模板'
        }}」后，当前栏目缺少部分绑定字段。简单字段可一键写入表单定义（默认配置）；复杂字段请到表单设计器手动处理。
      </p>

      <section v-if="addable.length" class="amf__section">
        <div class="amf__section-head">
          <span class="amf__section-title">可自动添加（{{ addable.length }}）</span>
          <ElCheckbox
            :model-value="allChecked"
            :indeterminate="checkedCount > 0 && !allChecked"
            @change="(v: boolean | string | number) => toggleAll(v === true)"
          >
            全选
          </ElCheckbox>
        </div>
        <ul class="amf__list">
          <li v-for="item in addable" :key="item.key" class="amf__row">
            <ElCheckbox v-model="item.checked">
              <span class="amf__name">{{ item.display }}</span>
              <span class="amf__meta">{{ item.typeLabel }} · {{ item.fieldCode }}</span>
            </ElCheckbox>
          </li>
        </ul>
      </section>

      <section v-if="manual.length" class="amf__section amf__section--manual">
        <div class="amf__section-head">
          <span class="amf__section-title">需手动处理（{{ manual.length }}）</span>
        </div>
        <ul class="amf__list">
          <li v-for="item in manual" :key="item.key" class="amf__row amf__row--manual">
            <div class="amf__name">{{ item.display }}</div>
            <div class="amf__reason">{{ item.reason }}</div>
          </li>
        </ul>
      </section>

      <p v-if="!addable.length && !manual.length" class="amf__empty">没有需要处理的字段。</p>
    </div>

    <template #footer>
      <ElButton :disabled="submitting" @click="onSkip">暂不添加</ElButton>
      <div class="amf__footer-right">
        <ElButton
          type="primary"
          :loading="submitting"
          :disabled="!addable.length || checkedCount === 0"
          @click="onConfirm"
        >
          添加选中字段{{ checkedCount ? `（${checkedCount}）` : '' }}
        </ElButton>
      </div>
    </template>
  </StandardDialog>
</template>

<style scoped lang="scss">
.amf {
  display: flex;
  flex-direction: column;
  gap: 16px;
  max-height: min(60vh, 480px);
  overflow: auto;
}

.amf__hint {
  margin: 0;
  font-size: 13px;
  line-height: 1.5;
  color: var(--el-text-color-secondary);
}

.amf__section {
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  padding: 10px 12px;
}

.amf__section--manual {
  background: var(--el-fill-color-blank);
}

.amf__section-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  margin-bottom: 8px;
}

.amf__section-title {
  font-size: 13px;
  font-weight: 600;
  color: var(--el-text-color-primary);
}

.amf__list {
  list-style: none;
  margin: 0;
  padding: 0;
  display: flex;
  flex-direction: column;
  gap: 6px;
}

.amf__row {
  :deep(.el-checkbox) {
    align-items: flex-start;
    height: auto;
  }

  :deep(.el-checkbox__label) {
    display: flex;
    flex-direction: column;
    gap: 2px;
    white-space: normal;
    line-height: 1.4;
  }
}

.amf__row--manual {
  padding: 6px 4px;
  border-bottom: 1px dashed var(--el-border-color-extra-light);

  &:last-child {
    border-bottom: none;
  }
}

.amf__name {
  font-size: 13px;
  color: var(--el-text-color-primary);
}

.amf__meta {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.amf__reason {
  margin-top: 2px;
  font-size: 12px;
  color: var(--el-color-warning);
  line-height: 1.4;
}

.amf__empty {
  margin: 0;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}

.amf__footer-right {
  display: flex;
  gap: 8px;
}
</style>
