<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { describeApprovalStartResult } from '@/service/api/approval-runtime'; // jdy2-p4: start result import
import { getFormInstanceDetail, updateFormInstance } from '@/service/api/form-designer';
import FormRuntime from '@/views/form-designer/modules/runtime/form-runtime.vue';
import type { FormSchema } from '@/views/form-designer/types/schema';
import {
  cubeModelToRuntimeModel,
  runtimeModelToCubeModel,
} from '@/views/cube/system-manage/runtime/form-runtime-adapter';
import {
  buildInstanceEditPayloadFromSchema,
  buildInstanceSubmitPayloadFromSchema,
  mapDetailToDialogModel,
} from '@/views/cube/system-manage/runtime/instance';
import {
  type EditPayload,
  advanceLoaded,
  keepLoaded,
  pickBaseValues,
  pickChangedPayload,
} from '../utils/changed-payload';
import { getCachedApprovalDefinitionId, loadApprovalFormSchema } from '../utils/form-display';
import { describeKeptFormulas } from '../utils/save-failure';

defineOptions({ name: 'ApprovalFormView' });

const props = withDefaults(
  defineProps<{
    schema: FormSchema | null;
    formData?: Record<string, unknown> | null;
    formInstanceId?: string | null;
    systemId?: number;
    columnId?: number;
    /** 提交时的表单结构版本；缺失时回退栏目最新版 */
    formDefinitionId?: number | null;
    /** 当前审批节点配置为隐藏的字段 id */
    hiddenFieldIds?: Set<string> | null;
    /** 当前审批节点配置为可编辑的字段 id；非空时表单进入编辑态 */
    editableFieldIds?: Set<string> | null;
    /** 整表可改：退回给发起人后由他改完重交，不受节点字段授权限制 */
    editAll?: boolean;
  }>(),
  {
    formData: null,
    formInstanceId: null,
    systemId: 0,
    columnId: 0,
    formDefinitionId: null,
    hiddenFieldIds: null,
    editableFieldIds: null,
    editAll: false,
  },
);

/** 整表可改或有授权字段才进编辑态，否则保持原来的纯查看 */
const editing = computed(() => props.editAll || (props.editableFieldIds?.size || 0) > 0);

/**
 * 按审批节点的字段属性裁剪表单结构。
 *
 * 容器（子表 / 分组）被隐藏时，其下级字段一并隐藏。
 */
const visibleSchema = computed<FormSchema | null>(() => {
  const schema = props.schema;
  if (!schema) return null;

  const hidden = props.hiddenFieldIds;
  if (!hidden || hidden.size === 0) return schema;

  const removed = new Set(hidden);
  let grew = true;
  while (grew) {
    grew = false;
    for (const field of schema.fieldSchema) {
      const parentId = field.parentId ? String(field.parentId) : '';
      if (parentId && removed.has(parentId) && !removed.has(field.id)) {
        removed.add(field.id);
        grew = true;
      }
    }
  }

  return {
    ...schema,
    fieldSchema: schema.fieldSchema.filter((field) => !removed.has(field.id)),
  };
});

/** 子表容器：本身没被授权、但下级有可编辑列时，只能改格子不能增删行 */
function lockRows(field: FormSchema['fieldSchema'][number]) {
  return {
    ...field,
    specialSettings: { ...field.specialSettings, addable: false, deletable: false },
  };
}

/**
 * 该子表对本人有隐藏列时，同样不能增删行。
 *
 * 审批人提交的行里没有他看不到的列，而子表行没有行标识，增删之后按下标也补不回来，
 * 整表重写会把隐藏列的值抹掉。服务端同样会拒掉这种整表替换，这里只是让按钮别出现。
 */
function hasHiddenColumn(subformId: string, hidden: Set<string>, schema: FormSchema): boolean {
  return schema.fieldSchema.some(
    (field) => String(field.parentId || '') === subformId && hidden.has(field.id),
  );
}

/**
 * 编辑态下把没被授权的字段压成只读。
 *
 * 容器（子表 / 分组）只要下级有可编辑字段就不能压成只读——提交载荷会跳过只读字段，
 * 压了的话下级那几列的改动根本发不出去。所以容器改用行操作开关来锁。
 */
const editableSchema = computed<FormSchema | null>(() => {
  const schema = visibleSchema.value;
  if (!schema || !editing.value) return schema;
  // 整表可改就按表单原样渲染，设计器自己设的只读仍然有效
  if (props.editAll) return schema;

  const editable = new Set(props.editableFieldIds);
  const hidden = props.hiddenFieldIds ?? new Set<string>();
  const byId = new Map(schema.fieldSchema.map((field) => [field.id, field]));
  const unlocked = new Set(editable);
  for (const id of editable) {
    let parentId = byId.get(id)?.parentId ? String(byId.get(id)?.parentId) : '';
    while (parentId && !unlocked.has(parentId)) {
      unlocked.add(parentId);
      parentId = byId.get(parentId)?.parentId ? String(byId.get(parentId)?.parentId) : '';
    }
  }

  // 节点上的字段权限压过表单设计器里的只读设置
  const applyPermission = (field: FormSchema['fieldSchema'][number]) => {
    if (!unlocked.has(field.id)) return { ...field, readonly: true };
    if (field.type !== 'subform') {
      return editable.has(field.id) ? { ...field, readonly: false } : field;
    }
    // 原 schema 里可能有被剪掉的隐藏列，判定要看未裁剪的那份
    const rowsLocked =
      !editable.has(field.id) || hasHiddenColumn(field.id, hidden, props.schema ?? schema);
    return rowsLocked ? lockRows({ ...field, readonly: false }) : { ...field, readonly: false };
  };

  return { ...schema, fieldSchema: schema.fieldSchema.map(applyPermission) };
});

const mountKey = ref(0);
/** 直接交给表单用，不能另抄一份：公式、联动是写在表单手里那份上的，抄了就存不到 */
const runtimeModel = ref<Record<string, unknown>>({});
const resolving = ref(false);

const scope = computed(() => {
  const systemId = Number(props.systemId || 0);
  const columnId = Number(props.columnId || 0);
  if (systemId <= 0 || columnId <= 0) return undefined;
  return { systemId, columnId };
});

const hasFields = computed(() => (visibleSchema.value?.fieldSchema?.length || 0) > 0);

/** 整表被节点隐藏时给出针对性提示，避免误认为快照丢失 */
const allFieldsHidden = computed(
  () => (props.schema?.fieldSchema?.length || 0) > 0 && !hasFields.value,
);

/**
 * 审批人点进表单之前，页面自己会补东西（空明细补一行、补默认值），这些不算他改的：
 * 第一次点进来时重新记一次底，没点进来过就当没改。不认焦点：富文本打开时会自己抢焦点。
 */
const touched = ref(false);

/** 载入时的模型快照，用来判断审批人到底动过没有 */
const loadedModel = ref('');
/** 载入时的载荷（存成文字，后面改表单不会连它一起改）：保存时和它比，只发改过的字段 */
let loadedPayload = '';
/** 打开时接口给的原样值，不加工：保存时告诉服务端「改之前是什么」 */
let loadedRaw: EditPayload | null = null;
/** 刚才那次保存，哪几个公式没有重新计算；没有就是空 */
const keptTip = ref('');

function buildPayload(fields: FormSchema['fieldSchema']): EditPayload {
  const cubeModel = runtimeModelToCubeModel(runtimeModel.value, fields);
  // jdy2-g6：退回重交（editAll）按本人编辑交：重算过的公式 / 默认值公式只读字段一起交；审批人修改照旧只交授权字段
  const { root_values, subform_values } = props.editAll
    ? buildInstanceEditPayloadFromSchema(fields, cubeModel)
    : buildInstanceSubmitPayloadFromSchema(fields, cubeModel);
  return { root_values, subform_values };
}

function markLoaded(fields: FormSchema['fieldSchema']): void {
  loadedModel.value = JSON.stringify(runtimeModel.value);
  loadedPayload = editing.value ? JSON.stringify(buildPayload(fields)) : '';
}

function applyCubeModel(
  cubeModel: Record<string, unknown>,
  fields: FormSchema['fieldSchema'],
): void {
  runtimeModel.value = cubeModelToRuntimeModel(cubeModel, fields);
  touched.value = false;
  markLoaded(fields);
  mountKey.value += 1;
}

function onFirstTouch(): void {
  const schema = editableSchema.value;
  if (touched.value || props.editAll || resolving.value || !schema) return;
  touched.value = true;
  markLoaded(schema.fieldSchema);
}

const dirty = computed(
  () =>
    editing.value &&
    (props.editAll || touched.value) &&
    JSON.stringify(runtimeModel.value) !== loadedModel.value,
);

/**
 * 把审批人的改动写回源表单。
 *
 * 只发编辑态下的载荷：buildInstanceSubmitPayloadFromSchema 会跳过只读字段，
 * 所以未授权的字段根本不会出现在请求里；forms-service 还会按节点授权再筛一遍。
 * 授权范围内也只发改过的：没发的字段服务端保留现在的值。退回重交是整张单重交，照旧全发。
 *
 * 返回这次真的存了没有。
 */
async function saveEdits(submitMode?: 'draft' | 'submit'): Promise<boolean> {
  const schema = editableSchema.value;
  const formInstanceId = String(props.formInstanceId || '').trim();
  if (!schema || formInstanceId.length !== 24) return false;
  // 重新提交要带 submit_mode 推进流程，哪怕一个字都没改也得发出去
  if (!dirty.value && !submitMode) return false;

  keptTip.value = '';
  // 以点保存这一刻为准：请求没回来时又改的，下次照样算改动
  const sentModel = JSON.stringify(runtimeModel.value);
  const full = buildPayload(schema.fieldSchema);
  const before = loadedPayload ? (JSON.parse(loadedPayload) as EditPayload) : null;
  const whole = props.editAll || Boolean(submitMode);
  const payload = whole ? full : pickChangedPayload(before, full);
  if (!payload) return false;

  const systemId = Number(props.systemId || 0);
  const columnId = Number(props.columnId || 0);
  let definitionId = Number(props.formDefinitionId || 0);
  if (definitionId <= 0) {
    await loadApprovalFormSchema(systemId, columnId);
    definitionId = getCachedApprovalDefinitionId(systemId, columnId);
  }
  if (definitionId <= 0) throw new Error('未找到该数据对应的表单结构版本，无法保存');

  const saved = await updateFormInstance({
    definition_id: definitionId,
    mongo_instance_id: formInstanceId,
    system_id: systemId,
    column_id: columnId,
    root_values: payload.root_values,
    subform_values: payload.subform_values,
    ...(whole ? {} : pickBaseValues(loadedRaw, payload)),
    ...(submitMode ? { submit_mode: submitMode } : {}),
  });

  loadedModel.value = sentModel;
  loadedPayload = JSON.stringify(full);
  loadedRaw = advanceLoaded(loadedRaw, payload, saved);
  keptTip.value = describeKeptFormulas(saved);
  // jdy2-p4: start result
  const problem = submitMode === 'submit' ? describeApprovalStartResult(saved?.approval) : null;
  if (problem) throw new Error(problem);
  return true;
}

defineExpose({ dirty, saveEdits, keptTip });

async function resolveCubeModel(
  fields: FormSchema['fieldSchema'],
): Promise<Record<string, unknown>> {
  const snapshot = { ...(props.formData || {}) };
  const subformsKey = '_subforms';
  loadedRaw = keepLoaded(snapshot, snapshot[subformsKey]);
  if (Object.hasOwn(snapshot, subformsKey)) {
    Reflect.deleteProperty(snapshot, subformsKey);
  }

  // 节点隐藏了字段时只用审批快照：它已由后端按字段权限剪裁过，
  // 回源表单详情会把隐藏字段的值重新带回来。
  if ((props.hiddenFieldIds?.size || 0) > 0) {
    return snapshot;
  }

  const systemId = Number(props.systemId || 0);
  const columnId = Number(props.columnId || 0);
  const formInstanceId = String(props.formInstanceId || '').trim();
  if (formInstanceId.length === 24 && systemId > 0 && columnId > 0) {
    try {
      let definitionId = Number(props.formDefinitionId || 0);
      if (definitionId <= 0) {
        await loadApprovalFormSchema(systemId, columnId);
        definitionId = getCachedApprovalDefinitionId(systemId, columnId);
      }
      if (definitionId > 0) {
        const detail = await getFormInstanceDetail({
          definition_id: definitionId,
          mongo_instance_id: formInstanceId,
          system_id: systemId,
          column_id: columnId,
        });
        loadedRaw = keepLoaded(detail.root_values, detail.subform_values);
        return mapDetailToDialogModel(detail, fields);
      }
    } catch {
      // 详情拉取失败时回退审批快照
    }
  }

  return snapshot;
}

watch(
  () =>
    [
      editableSchema.value,
      props.formData,
      props.formInstanceId,
      props.systemId,
      props.columnId,
      props.formDefinitionId,
      props.hiddenFieldIds,
    ] as const,
  async () => {
    const fields = editableSchema.value?.fieldSchema;
    if (!fields?.length) {
      runtimeModel.value = {};
      return;
    }
    resolving.value = true;
    try {
      const cubeModel = await resolveCubeModel(fields);
      applyCubeModel(cubeModel, fields);
    } finally {
      resolving.value = false;
    }
  },
  { immediate: true, deep: true },
);
</script>

<template>
  <div v-if="hasFields && editableSchema" v-loading="resolving" class="approval-form-view">
    <p class="cube-form-preview-notice">
      {{
        editAll
          ? '该数据已被退回，可直接修改后重新提交。'
          : editing
            ? '本节点允许修改部分字段，改完后提交审批意见即会保存；其余字段仅展示不可修改。'
            : '当前为查看模式，字段内容仅展示不可修改。'
      }}
    </p>
    <div
      class="cube-form-preview-canvas"
      @pointerdown.capture="onFirstTouch"
      @keydown.capture="onFirstTouch"
      @click.capture="onFirstTouch"
      @input.capture="onFirstTouch"
      @change.capture="onFirstTouch"
      @drop.capture="onFirstTouch"
    >
      <FormRuntime
        :key="mountKey"
        v-model="runtimeModel"
        :schema="editableSchema"
        :mode="editing ? 'edit' : 'view'"
        :edit-formula-mode="editAll ? 'edit' : 'approval'"
        :scope="scope"
      />
    </div>
  </div>
  <ElEmpty
    v-else
    :description="allFieldsHidden ? '当前节点已隐藏全部字段' : '暂无表单字段快照'"
    :image-size="72"
  />
</template>

<style scoped lang="scss">
.approval-form-view {
  width: 100%;
  min-width: 0;
}

.cube-form-preview-notice {
  margin: 0 0 14px;
}
</style>
