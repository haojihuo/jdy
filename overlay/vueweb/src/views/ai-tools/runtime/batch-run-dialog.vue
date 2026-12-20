<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import {
  ElButton,
  ElCheckbox,
  ElDialog,
  ElMessage,
  ElProgress,
  ElRadio,
  ElRadioGroup,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import {
  type AiToolBatch,
  type AiToolDefinition,
  cancelAiToolBatch,
  estimateAiToolBatch,
  fetchAiToolBatch,
  resolveAiTools,
  startAiToolBatch,
  toolErrorMessage,
} from '@/service/api/ai-tools';
import type { FieldSchema, PersistedFieldSchema } from '@/views/form-designer/types/schema';
import {
  type AiBinding,
  collectInputs,
  convertOutputForField,
  flattenFields,
  readAiBindings,
} from '../shared/binding';

/**
 * 数据列表批量跑 AI 小工具：勾选行 → 选挂载 → 估算点数 → 确认开跑 → 轮询进度 → 可选写回非判断类出参。
 */

defineOptions({ name: 'AiToolBatchRunDialog' });

const props = defineProps<{
  visible: boolean;
  rows: Array<Record<string, unknown> & { id: number }>;
  /** CUBE 列表给 PersistedFieldSchema；设计器侧给 FieldSchema */
  fields: FieldSchema[] | PersistedFieldSchema[];
  formName?: string;
  systemKey?: string;
  columnKey?: string;
  systemName?: string;
  columnName?: string;
  getMongoId: (row: Record<string, unknown>) => string | null;
  loadDetail: (mongoId: string) => Promise<{ root_values: Record<string, unknown> }>;
  patchRow?: (mongoId: string, rootValues: Record<string, unknown>) => Promise<void>;
}>();

function asFields(): FieldSchema[] {
  return props.fields as FieldSchema[];
}

const emit = defineEmits<{
  (e: 'update:visible', v: boolean): void;
  (e: 'done'): void;
}>();

type BindingOption = {
  key: string;
  label: string;
  binding: AiBinding;
  field: FieldSchema;
  definition: AiToolDefinition;
  toolName: string;
  version: number;
};

const fieldList = computed(() => asFields());

const step = ref<'pick' | 'estimate' | 'running' | 'done'>('pick');
const loading = ref(false);
const options = ref<BindingOption[]>([]);
const selectedKey = ref('');
const estimatePoints = ref(0);
const estimateCount = ref(0);
const batch = ref<AiToolBatch | null>(null);
const writeBack = ref(true);
const pollTimer = ref<ReturnType<typeof setInterval> | null>(null);
const prepared = ref<Array<{ record_id: string; inputs: Record<string, unknown>; root: Record<string, unknown> }>>([]);

const selected = computed(() => options.value.find((o) => o.key === selectedKey.value) ?? null);
const progress = computed(() => {
  const b = batch.value;
  if (!b || b.total <= 0) return 0;
  return Math.round((b.done / b.total) * 100);
});

watch(
  () => props.visible,
  async (v) => {
    if (!v) {
      stopPoll();
      return;
    }
    step.value = 'pick';
    batch.value = null;
    estimatePoints.value = 0;
    await loadOptions();
  },
);

function close() {
  stopPoll();
  emit('update:visible', false);
}

function stopPoll() {
  if (pollTimer.value) {
    clearInterval(pollTimer.value);
    pollTimer.value = null;
  }
}

function triggerLabel(b: AiBinding): string {
  switch (b.trigger) {
    case 'auto_on_upload':
      return '上传完自动';
    case 'on_blur':
      return '离开时';
    case 'before_submit':
      return '提交前';
    default:
      return '按钮';
  }
}

async function loadOptions() {
  loading.value = true;
  try {
    const flat = flattenFields(fieldList.value);
    const bindings: Array<{ field: FieldSchema; binding: AiBinding }> = [];
    for (const f of flat) {
      for (const b of readAiBindings(f)) {
        if (b.toolId) bindings.push({ field: f, binding: b });
      }
    }
    if (!bindings.length) {
      options.value = [];
      selectedKey.value = '';
      ElMessage.warning('这张表单还没有挂 AI 小工具，请先在设计器里挂上');
      return;
    }
    const refs = bindings.map((x) => ({ tool_id: x.binding.toolId, version: x.binding.toolVersion }));
    const { resolved } = await resolveAiTools(refs);
    const byId = new Map(resolved.map((r) => [r.tool_id, r]));
    const list: BindingOption[] = [];
    for (const { field, binding } of bindings) {
      const r = byId.get(binding.toolId);
      if (!r?.available || !r.definition) continue;
      list.push({
        key: `${field.id}:${binding.id}`,
        label: `${binding.label || r.tool?.name || 'AI 识别'}（${field.label || field.id} · ${triggerLabel(binding)}）`,
        binding,
        field,
        definition: r.definition,
        toolName: r.tool?.name || binding.toolName || `工具 #${binding.toolId}`,
        version: r.version || r.tool?.version || 0,
      });
    }
    options.value = list;
    selectedKey.value = list[0]?.key ?? '';
    if (!list.length) ElMessage.warning('挂载的小工具都不可用（未发布 / 已停用）');
  } catch (error) {
    ElMessage.error(toolErrorMessage(error, '加载小工具失败'));
  } finally {
    loading.value = false;
  }
}

async function prepareItems() {
  const opt = selected.value;
  if (!opt) throw new Error('请选择要跑的小工具');
  const items: typeof prepared.value = [];
  for (const row of props.rows) {
    const mongo = props.getMongoId(row);
    if (!mongo) continue;
    const detail = await props.loadDetail(mongo);
    const root = detail.root_values || {};
    const selfValue = root[opt.field.id];
    const collected = collectInputs(opt.binding, opt.definition, {
      selfValue,
      currentModel: root,
      rootModel: root,
      fields: fieldList.value,
      context: { form_name: props.formName },
    });
    if (collected.missing.length) {
      throw new Error(`记录缺入参「${collected.missing.join('、')}」，请先补全后再批量`);
    }
    items.push({ record_id: mongo, inputs: collected.inputs, root });
  }
  if (!items.length) throw new Error('选中的行没有可识别的数据 id');
  prepared.value = items;
  return items;
}

async function doEstimate() {
  loading.value = true;
  try {
    const items = await prepareItems();
    const opt = selected.value!;
    const est = await estimateAiToolBatch(opt.binding.toolId, {
      items: items.map((i) => ({ record_id: i.record_id, inputs: i.inputs })),
      version: opt.binding.toolVersion ?? opt.version,
    });
    estimatePoints.value = est.total_points;
    estimateCount.value = est.count;
    step.value = 'estimate';
  } catch (error) {
    ElMessage.error(toolErrorMessage(error, '估算失败'));
  } finally {
    loading.value = false;
  }
}

async function doStart() {
  loading.value = true;
  try {
    const opt = selected.value!;
    const started = await startAiToolBatch(opt.binding.toolId, {
      items: prepared.value.map((i) => ({ record_id: i.record_id, inputs: i.inputs })),
      version: opt.binding.toolVersion ?? opt.version,
      context: {
        system_key: props.systemKey,
        system_name: props.systemName,
        column_key: props.columnKey,
        column_name: props.columnName,
        form_name: props.formName,
        trigger: 'batch',
        extra_rules: opt.binding.extraRules,
      },
    });
    batch.value = started;
    step.value = 'running';
    startPoll(started.id);
  } catch (error) {
    ElMessage.error(toolErrorMessage(error, '启动批量失败'));
  } finally {
    loading.value = false;
  }
}

function startPoll(id: number) {
  stopPoll();
  pollTimer.value = setInterval(async () => {
    try {
      const b = await fetchAiToolBatch(id);
      batch.value = b;
      if (b.status === 'succeeded' || b.status === 'failed' || b.status === 'cancelled') {
        stopPoll();
        await finish(b);
      }
    } catch {
      /* ignore transient poll errors */
    }
  }, 1500);
}

async function finish(b: AiToolBatch) {
  step.value = 'done';
  if (!writeBack.value || !props.patchRow) {
    ElMessage.success(`批量完成：成功 ${b.succeeded_count} / 失败 ${b.failed_count}`);
    emit('done');
    return;
  }
  const opt = selected.value;
  if (!opt) {
    emit('done');
    return;
  }
  let written = 0;
  const flat = flattenFields(fieldList.value);
  for (const item of b.items) {
    if (item.status !== 'succeeded' || !item.outputs) continue;
    if (item.must_confirm) continue;
    const root: Record<string, unknown> = {};
    for (const out of opt.binding.outputs) {
      const field = flat.find((f) => f.id === out.targetFieldId);
      const spec = opt.definition.outputs.find((o) => o.key === out.paramKey);
      if (!field || !spec) continue;
      const conv = convertOutputForField(item.outputs[out.paramKey], spec, field);
      if (conv.blocked || conv.value === null || conv.value === undefined) continue;
      const prep = prepared.value.find((p) => p.record_id === item.record_id);
      const cur = prep?.root?.[field.id];
      const empty = cur === null || cur === undefined || cur === '' || (Array.isArray(cur) && cur.length === 0);
      if (out.mode === 'fill_empty' && !empty) continue;
      root[field.id] = conv.value;
    }
    if (!Object.keys(root).length) continue;
    try {
      await props.patchRow(item.record_id, root);
      written += 1;
    } catch (error) {
      ElMessage.warning(toolErrorMessage(error, '写回失败'));
    }
  }
  const needConfirm = b.items.some((i) => i.must_confirm && i.status === 'succeeded');
  ElMessage.success(
    `批量完成：成功 ${b.succeeded_count}，已写回 ${written} 行${needConfirm ? '（含判断项的行需人工确认，未自动写入）' : ''}`,
  );
  emit('done');
}

async function doCancel() {
  if (!batch.value) return;
  try {
    batch.value = await cancelAiToolBatch(batch.value.id);
    stopPoll();
    step.value = 'done';
    ElMessage.info('已取消，已跑完的行保留结果');
  } catch (error) {
    ElMessage.error(toolErrorMessage(error, '取消失败'));
  }
}

function previewText(row: AiToolBatch['items'][number]): string {
  if (row.error) return row.error;
  const vals = Object.values(row.outputs || {})
    .filter((v) => v !== null && v !== undefined && v !== '')
    .slice(0, 2)
    .map(String);
  const head = vals.join(' / ');
  if (row.must_confirm) return head ? `需确认 · ${head}` : '需确认';
  return head;
}
</script>

<template>
  <ElDialog
    :model-value="visible"
    title="批量运行 AI 小工具"
    width="640px"
    destroy-on-close
    @update:model-value="emit('update:visible', $event)"
  >
    <div v-loading="loading" class="ai-batch">
      <p class="ai-batch__hint">已选 {{ rows.length }} 行。先估算点数，确认后再跑；含判断类出参的行不会自动写入。</p>

      <template v-if="step === 'pick' || step === 'estimate'">
        <div class="ai-batch__label">用哪个挂载</div>
        <ElRadioGroup v-if="options.length" v-model="selectedKey" class="ai-batch__opts">
          <ElRadio v-for="o in options" :key="o.key" :value="o.key" class="ai-batch__opt">{{ o.label }}</ElRadio>
        </ElRadioGroup>
        <div v-else class="ai-batch__empty">这张表还没挂可用的小工具</div>

        <ElCheckbox v-model="writeBack" class="ai-batch__check">跑完后自动写入非判断类字段（按挂载的写入规则）</ElCheckbox>

        <div v-if="step === 'estimate'" class="ai-batch__est">
          大约消耗 <b>{{ estimatePoints }}</b> 点 · {{ estimateCount }} 条
        </div>
      </template>

      <template v-else-if="step === 'running' || step === 'done'">
        <div class="ai-batch__prog">
          <ElProgress
            :percentage="progress"
            :status="batch?.status === 'failed' ? 'exception' : batch?.status === 'succeeded' ? 'success' : undefined"
          />
          <div class="ai-batch__prog-text">
            {{ batch?.done ?? 0 }} / {{ batch?.total ?? 0 }}
            · 成功 {{ batch?.succeeded_count ?? 0 }}
            · 失败 {{ batch?.failed_count ?? 0 }}
            · 已耗 {{ batch?.points ?? 0 }} 点
            <ElTag v-if="batch" size="small" class="ml-8px">{{ batch.status }}</ElTag>
          </div>
        </div>
        <ElTable v-if="batch?.items?.length" :data="batch.items" size="small" max-height="280" class="ai-batch__table">
          <ElTableColumn prop="record_id" label="记录" min-width="120" show-overflow-tooltip />
          <ElTableColumn prop="status" label="状态" width="90" />
          <ElTableColumn label="结果" min-width="160" show-overflow-tooltip>
            <template #default="{ row }">{{ previewText(row) }}</template>
          </ElTableColumn>
          <ElTableColumn prop="points" label="点" width="60" />
        </ElTable>
      </template>
    </div>

    <template #footer>
      <ElButton @click="close">关闭</ElButton>
      <ElButton v-if="step === 'pick'" type="primary" :disabled="!selectedKey" :loading="loading" @click="doEstimate">估算点数</ElButton>
      <ElButton v-if="step === 'estimate'" @click="step = 'pick'">上一步</ElButton>
      <ElButton v-if="step === 'estimate'" type="primary" :loading="loading" @click="doStart">确认运行（约 {{ estimatePoints }} 点）</ElButton>
      <ElButton v-if="step === 'running'" type="danger" plain @click="doCancel">取消剩余</ElButton>
    </template>
  </ElDialog>
</template>

<style scoped>
.ai-batch__hint {
  margin: 0 0 12px;
  color: var(--el-text-color-secondary);
  font-size: 13px;
}
.ai-batch__label {
  font-weight: 600;
  margin-bottom: 8px;
}
.ai-batch__opts {
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 6px;
  margin-bottom: 12px;
}
.ai-batch__opt {
  margin-right: 0;
  height: auto;
  white-space: normal;
}
.ai-batch__empty {
  color: var(--el-text-color-secondary);
  margin-bottom: 12px;
}
.ai-batch__check {
  display: flex;
  margin: 8px 0 12px;
}
.ai-batch__est {
  padding: 10px 12px;
  background: var(--el-fill-color-light);
  border-radius: 6px;
}
.ai-batch__prog {
  margin-bottom: 12px;
}
.ai-batch__prog-text {
  margin-top: 8px;
  font-size: 13px;
  color: var(--el-text-color-regular);
}
.ai-batch__table {
  width: 100%;
}
.ml-8px {
  margin-left: 8px;
}
</style>
