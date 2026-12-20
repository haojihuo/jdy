<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import {
  type FormDesignerDisplayFieldItem,
  getFormDesignerDisplayFields,
} from '@/service/api/form-designer';
import { useFlowDesigner } from '../use-flow-designer';
import { normalizeFieldVisibility } from '../types';
import type { ApprovalNode, FieldVisibility } from '../types';

const props = defineProps<{ node: ApprovalNode }>();

const ctx = useFlowDesigner();
/** computed 别名，避免直接改 prop（满足 vue/no-mutating-props） */
const nodeRef = computed(() => props.node);

const loading = ref(false);
const error = ref('');
const formTitle = ref('');
const fields = ref<FormDesignerDisplayFieldItem[]>([]);

const columnLabel = computed(() => formTitle.value || ctx.flow.columnName || '当前栏目');

/** 三档权限的列定义，表头与每行按同一份顺序渲染 */
const COLUMNS: Array<{ value: FieldVisibility; label: string }> = [
  { value: 'editable', label: '可编辑' },
  { value: 'readonly', label: '只读' },
  { value: 'hidden', label: '隐藏' },
];

/** 从节点已存配置读取字段权限，默认「只读」（保存时只落非默认项） */
function getVisibility(fieldId: string): FieldVisibility {
  return normalizeFieldVisibility(
    nodeRef.value.fields.find((f) => f.fieldId === fieldId)?.visibility,
  );
}

function applyVisibility(item: FormDesignerDisplayFieldItem, vis: FieldVisibility): void {
  const arr = nodeRef.value.fields;
  const idx = arr.findIndex((f) => f.fieldId === item.field_id);
  if (idx >= 0) arr[idx].visibility = vis;
  else arr.push({ fieldId: item.field_id, label: item.display_path, visibility: vis });
}

/** 子表列所属容器的档位；不在子表内返回 null */
function containerVisibility(item: FormDesignerDisplayFieldItem): FieldVisibility | null {
  return item.subform_field_id ? getVisibility(item.subform_field_id) : null;
}

/**
 * 容器的档位罩着它的列：容器隐藏则整表连数据都不下发，容器只读则行和格子都动不了。
 * 所以列不能比容器更宽松，超出的档位在面板上直接禁掉。
 */
function isOptionDisabled(item: FormDesignerDisplayFieldItem, vis: FieldVisibility): boolean {
  if (ctx.readonly.value) return true;
  const container = containerVisibility(item);
  if (container === null) return false;
  if (container === 'hidden') return true;
  return container === 'readonly' && vis === 'editable';
}

function setVisibility(item: FormDesignerDisplayFieldItem, vis: FieldVisibility): void {
  applyVisibility(item, vis);
  if (!item.is_subform_container) return;

  // 容器降档时把下面的列一起降下来，免得留下配了也不生效的组合
  const columns = fields.value.filter((col) => col.subform_field_id === item.field_id);
  for (const col of columns) {
    if (vis === 'hidden') applyVisibility(col, 'hidden');
    else if (vis === 'readonly' && getVisibility(col.field_id) === 'editable') {
      applyVisibility(col, 'readonly');
    }
  }
}

function setAll(vis: FieldVisibility): void {
  fields.value.forEach((item) => applyVisibility(item, vis));
}

/** 表头全选：整列都是该档时勾上，部分是则半选 */
function isAll(vis: FieldVisibility): boolean {
  return fields.value.length > 0 && fields.value.every((f) => getVisibility(f.field_id) === vis);
}

function isSome(vis: FieldVisibility): boolean {
  return fields.value.some((f) => getVisibility(f.field_id) === vis);
}

/** 子表子字段：depth>0 或有 subform_field_id */
function isSubfield(item: FormDesignerDisplayFieldItem): boolean {
  return item.depth > 0 || item.subform_field_id !== null;
}

/** 名称被省略号截断的行才挂 tooltip，短名字不必重复一遍 */
const overflowed = ref<Record<string, boolean>>({});

function markOverflow(fieldId: string, event: MouseEvent): void {
  const el = event.currentTarget as HTMLElement | null;
  if (el) overflowed.value[fieldId] = el.scrollWidth > el.clientWidth;
}

async function load(): Promise<void> {
  const systemId = ctx.flow.systemAppId;
  const columnId = ctx.flow.columnId;
  if (!systemId || !columnId) {
    error.value = '缺少栏目信息，无法加载字段';
    return;
  }
  loading.value = true;
  error.value = '';
  try {
    const res = await getFormDesignerDisplayFields({ system_id: systemId, column_id: columnId });
    formTitle.value = res.form_title ?? '';
    // 子表容器要能单独配档（决定审批人能不能增删行），所以不能只按 selectable 过滤——
    // 那是「能否作为列表显示列」的口径，容器天然为 false。tabs 两者都为 false，仍然排除。
    fields.value = (res.items || []).filter((it) => it.selectable || it.is_subform_container);
  } catch (e) {
    error.value = e instanceof Error ? e.message : '加载字段失败';
    fields.value = [];
  } finally {
    loading.value = false;
  }
}

onMounted(load);
</script>

<template>
  <div class="field-settings">
    <div class="field-settings__col">
      <span class="field-settings__col-label">栏目页</span>
      <ElTag type="primary" effect="light" size="large">{{ columnLabel }}</ElTag>
    </div>

    <p class="field-settings__hint">
      这里展示的是「{{ columnLabel }}」中的字段。可编辑表示审批人可在审批页直接改这个字段的值，
      改动会写回表单数据；只读表示能看不能改；隐藏表示该字段在当前节点不下发，接口里也拿不到值。
      默认只读，表头支持整列全选。带「整表」标记的一行控制整张明细表：设为可编辑后审批人才能增删行，
      缩进的各列还可以单独设档；该子表若有列被隐藏，则只能改格子、不能增删行。
    </p>

    <ElSkeleton v-if="loading" :rows="5" animated />
    <ElAlert v-else-if="error" type="error" :closable="false" :title="error" />
    <ElEmpty v-else-if="!fields.length" description="该栏目暂无可配置字段" :image-size="80" />

    <div v-else class="field-table">
      <div class="field-table__head">
        <span class="field-table__field">组件名称</span>
        <label v-for="col in COLUMNS" :key="col.value" class="field-table__check">
          <ElCheckbox
            :model-value="isAll(col.value)"
            :indeterminate="isSome(col.value) && !isAll(col.value)"
            @change="() => setAll(col.value)"
          />
          {{ col.label }}
        </label>
      </div>

      <div v-for="item in fields" :key="item.field_id" class="field-table__row" :data-ai-field="item.field_id" :data-ai-whole="item.is_subform_container || undefined">
        <span
          class="field-table__field"
          :class="{ 'field-table__field--sub': isSubfield(item) && !item.is_subform_container }"
        >
          <ElTooltip
            :content="item.display_path"
            :disabled="!overflowed[item.field_id]"
            :show-after="150"
            placement="top"
          >
            <span class="field-table__name" @mouseenter="markOverflow(item.field_id, $event)">
              {{ item.display_path }}
            </span>
          </ElTooltip>
          <ElTag
            v-if="item.is_subform_container"
            class="field-table__badge"
            size="small"
            type="warning"
            effect="plain"
          >
            整表
          </ElTag>
        </span>
        <span v-for="col in COLUMNS" :key="col.value" class="field-table__check">
          <ElRadio
            :model-value="getVisibility(item.field_id)"
            :data-ai="`approval.field.${col.value}`"
            :value="col.value"
            :disabled="isOptionDisabled(item, col.value)"
            @change="() => setVisibility(item, col.value)"
          >
            <span class="sr-only">{{ col.label }}</span>
          </ElRadio>
        </span>
      </div>
    </div>
  </div>
</template>

<style scoped lang="scss">
.field-settings {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.field-settings__col {
  display: flex;
  align-items: center;
  gap: 12px;

  &-label {
    font-size: 13px;
    font-weight: 600;
    color: var(--el-text-color-primary);
  }
}

.field-settings__hint {
  margin: 0;
  padding: 10px 12px;
  font-size: 12px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
  background: var(--el-fill-color-light);
  border-radius: 6px;
}

.field-table {
  display: flex;
  flex-direction: column;

  &__head {
    display: flex;
    align-items: center;
    padding-bottom: 10px;
    font-size: 13px;
    font-weight: 600;
    color: var(--el-text-color-primary);
  }

  &__row {
    display: flex;
    align-items: center;
    padding: 12px 0;
    border-top: 1px solid var(--el-border-color-lighter);
  }

  &__field {
    flex: 1;
    min-width: 0;
    display: flex;
    align-items: center;
    gap: 6px;
    font-size: 14px;

    // 子表列缩进一格，去掉每行的「子表」标签后靠它体现层级
    &--sub {
      padding-left: 10px;
    }
  }

  &__name {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  // 面板窄，标识压到最小，把宽度留给字段名
  &__badge {
    flex: none;
    height: 18px;
    padding: 0 4px;
    font-size: 11px;
    line-height: 16px;
  }

  &__check {
    width: 66px;
    flex: none;
    display: flex;
    align-items: center;
    gap: 6px;
    justify-content: flex-start;
    white-space: nowrap;

    // 单选列只留圆点，档位名在表头，行内不再重复
    :deep(.el-radio__label) {
      padding-left: 0;
    }
  }
}

// 档位名保留给读屏，视觉上不占位
.sr-only {
  position: absolute;
  width: 1px;
  height: 1px;
  overflow: hidden;
  clip: rect(0 0 0 0);
  white-space: nowrap;
}
</style>
