<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCheckbox,
  ElDialog,
  ElMessage,
  ElMessageBox,
  ElProgress,
  ElRadio,
  ElRadioGroup,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import {
  type AiParamSpec,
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
  buildDynamicOutputs,
  collectInputs,
  directoryReady,
  ensureDirectory,
  flattenFields,
  needsDirectory,
  readAiBindings,
} from '../shared/binding';
import {
  type PendingWrite,
  type RecordSnapshot,
  type WriteResult,
  hasLanded,
  isDetailField,
  isNoResult,
  isStale,
  isUntouched,
  planRow,
  writeFailText,
} from './write-back';
import { extName } from '@/utils/ext-name';

/**
 * 数据列表批量跑 AI 小工具：勾选行 → 选挂载 → 估算点数 → 确认开跑 → 轮询进度 → 可选写回非判断类出参。
 * 识别和写回分开记：识别成功不等于写进去了；没写进去的可以只重新写入，不再识别、不再扣点。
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
  /** 取单据最新内容；取不到要报错，不能给空的或旧的 */
  loadDetail: (mongoId: string) => Promise<RecordSnapshot>;
  /** updatedAt：读到内容时的修改时间，写之前单据又变了就不写 */
  patchRow?: (mongoId: string, rootValues: Record<string, unknown>, updatedAt?: string | null) => Promise<void>;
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
  /** 出参；由目标字段决定的工具按挂载的字段算出来 */
  specs: AiParamSpec[];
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
const prepared = ref<Array<{ record_id: string; label: string; inputs: Record<string, unknown>; root: Record<string, unknown> }>>([]);
/** 每条记录写回的结果 */
const writes = ref<Record<string, WriteResult>>({});
const writing = ref(false);
/** 发出去没收到结果的那几行：再写之前要先看单据变了没有 */
const pending = new Map<string, PendingWrite>();
const directoryOk = ref(true);

const selected = computed(() => options.value.find((o) => o.key === selectedKey.value) ?? null);
/** 选中的挂载要不要按姓名找人、找部门 */
const usesDirectory = computed(() => Boolean(selected.value && needsDirectory(selected.value.binding, fieldList.value)));
const progress = computed(() => {
  const b = batch.value;
  if (!b || b.total <= 0) return 0;
  return Math.round((b.done / b.total) * 100);
});
const writeCount = (state: WriteResult['state']) => Object.values(writes.value).filter((w) => w.state === state).length;
const written = computed(() => writeCount('written'));
const unwritten = computed(() => writeCount('failed'));
const unsure = computed(() => writeCount('unsure'));
const toCheck = computed(() => writeCount('check'));
const held = computed(() => writeCount('held'));
const kept = computed(() => writeCount('kept'));
const writeSummary = computed(() => {
  if (!Object.keys(writes.value).length) return '';
  const head = [
    `写回 ${written.value} 行`,
    unwritten.value ? `有 ${unwritten.value} 行没写进去` : '',
    unsure.value ? `有 ${unsure.value} 行没收到结果` : '',
    toCheck.value ? `有 ${toCheck.value} 行要你打开记录核对` : '',
  ].filter(Boolean).join('，');
  const rest = [held.value ? `${held.value} 行识别完了还没写` : '', kept.value ? `${kept.value} 行不用写，见「写回」一栏` : ''].filter(Boolean).join('，');
  return rest ? `${head}；另有 ${rest}` : head;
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
    writes.value = {};
    pending.clear();
    estimatePoints.value = 0;
    await loadOptions();
  },
);

/** 识别结果和写回结果只在这个窗口里有，关掉就看不到了 */
async function canLeave(): Promise<boolean> {
  let text = '';
  if (step.value === 'running') text = '还在识别。现在关掉，识别会继续、照常扣点，但结果不会写进单据，以后也看不到了。';
  else if (writing.value) text = '还在往单据里写。现在关掉，就看不到哪几行没有写进去了。';
  else if (unwritten.value) text = `有 ${unwritten.value} 行没写进去。关掉以后就看不到是哪几行、为什么了；要再写，得重新识别、重新扣点。`;
  else if (unsure.value || toCheck.value) text = `有 ${unsure.value + toCheck.value} 行不知道写进去没有。请先记下是哪几行，关掉以后就看不到了。`;
  else if (held.value) text = `有 ${held.value} 行识别完了还没写。关掉以后就看不到了；要再写，得重新识别、重新扣点。`;
  if (!text) return true;
  return ElMessageBox.confirm(text, '确定关闭吗？', { type: 'warning', confirmButtonText: '仍要关闭', cancelButtonText: '先不关' }).then(
    () => true,
    () => false,
  );
}

async function close() {
  if (!(await canLeave())) return;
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

/** 成员、部门要按姓名对到通讯录上；没取到要说出来 */
async function loadDirectory() {
  if (!options.value.some((o) => needsDirectory(o.binding, fieldList.value))) return;
  await ensureDirectory().catch(() => undefined);
  directoryOk.value = directoryReady();
}

async function reloadDirectory() {
  loading.value = true;
  try {
    await loadDirectory();
    if (directoryOk.value) ElMessage.success('通讯录加载好了');
    else ElMessage.warning('通讯录还是没有加载出来，请稍后再试');
  } finally {
    loading.value = false;
  }
}

/** 出参由目标字段决定的工具：把要填的字段带上；明细批量时写不了，不带 */
function outputSpecs(binding: AiBinding, definition: AiToolDefinition): AiParamSpec[] {
  if (!definition.dynamic_outputs) return definition.outputs;
  const flat = flattenFields(fieldList.value);
  const outputs = binding.outputs.filter((o) => flat.some((f) => f.id === o.targetFieldId && !isDetailField(f, flat)));
  return buildDynamicOutputs({ ...binding, outputs }, definition, fieldList.value);
}

function dynamicOutputs(opt: BindingOption): AiParamSpec[] | undefined {
  if (!opt.definition.dynamic_outputs) return undefined;
  if (!opt.specs.length) throw new Error(`这个${extName.item}没有批量能填的字段：要填的字段已经不在了，或者只填明细。请在设计器里检查`);
  return opt.specs;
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
      ElMessage.warning(`这张表单还没有挂${extName.one}，请先在设计器里挂上`);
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
        label: `${binding.label || r.tool?.name || extName.run}（${field.label || field.id} · ${triggerLabel(binding)}）`,
        binding,
        field,
        definition: r.definition,
        specs: outputSpecs(binding, r.definition),
        toolName: r.tool?.name || binding.toolName || `${extName.tool} #${binding.toolId}`,
        version: r.version || r.tool?.version || 0,
      });
    }
    options.value = list;
    selectedKey.value = list[0]?.key ?? '';
    await loadDirectory();
    if (!list.length) ElMessage.warning(`挂载的${extName.item}都不可用（未发布 / 已停用）`);
  } catch (error) {
    ElMessage.error(toolErrorMessage(error, `加载${extName.item}失败`));
  } finally {
    loading.value = false;
  }
}

/** 让人认得出是哪一行：勾选的第几行，加第一个有内容的文字字段 */
function rowLabel(index: number, root: Record<string, unknown>): string {
  const texts = ['serial_number', 'input_text', 'textarea', 'phone', 'number'];
  const first = flattenFields(fieldList.value).find((f) => texts.includes(f.type) && ['string', 'number'].includes(typeof root[f.id]) && String(root[f.id]).trim());
  const text = first ? String(root[first.id]).trim() : '';
  return text ? `第 ${index + 1} 行 · ${text.length > 20 ? `${text.slice(0, 20)}…` : text}` : `第 ${index + 1} 行`;
}

async function prepareItems() {
  const opt = selected.value;
  if (!opt) throw new Error(`请选择要跑的${extName.item}`);
  const items: typeof prepared.value = [];
  for (const [index, row] of props.rows.entries()) {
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
      throw new Error(`${rowLabel(index, root)}：缺入参「${collected.missing.join('、')}」，请先补全后再批量`);
    }
    items.push({ record_id: mongo, label: rowLabel(index, root), inputs: collected.inputs, root });
  }
  if (!items.length) throw new Error('选中的行没有可识别的数据 id');
  prepared.value = items;
  return items;
}

async function doEstimate() {
  loading.value = true;
  try {
    const opt = selected.value!;
    const dynamic_outputs = dynamicOutputs(opt);
    const items = await prepareItems();
    const est = await estimateAiToolBatch(opt.binding.toolId, {
      items: items.map((i) => ({ record_id: i.record_id, inputs: i.inputs })),
      version: opt.binding.toolVersion ?? opt.version,
      dynamic_outputs,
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
      dynamic_outputs: dynamicOutputs(opt),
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
  let asking = false;
  const timer = setInterval(async () => {
    // 上一次还没回来就不再问；等的时候停掉了（取消、关窗口）就不管它的结果。不然服务器慢时会写两遍
    if (asking) return;
    asking = true;
    try {
      const b = await fetchAiToolBatch(id);
      if (pollTimer.value !== timer) return;
      batch.value = b;
      if (b.status === 'succeeded' || b.status === 'failed' || b.status === 'cancelled') {
        stopPoll();
        await finish(b);
      }
    } catch {
      /* ignore transient poll errors */
    } finally {
      asking = false;
    }
  }, 1500);
  pollTimer.value = timer;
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
  await writeRows(b.items.filter((i) => i.status === 'succeeded'));
}

async function writeOne(item: AiToolBatch['items'][number]): Promise<WriteResult> {
  const opt = selected.value!;
  const id = item.record_id;
  if (item.must_confirm) return { state: 'kept', note: '含判断项，需要你打开记录确认' };
  if (usesDirectory.value && !directoryOk.value) return { state: 'held', note: '通讯录没有加载出来，先没有写。请稍后点「写入这几行」' };
  const last = pending.get(id);
  let now: RecordSnapshot;
  try {
    now = await props.loadDetail(id);
  } catch (error) {
    if (last) return { state: 'unsure', note: '还是取不到这张单据的最新内容，没有再写。请打开记录核对，或稍后再点「重新写入」' };
    return { state: 'failed', note: isNoResult(error) ? '没有取到单据的最新内容，没有写。请稍后点「重新写入」' : writeFailText(error, flattenFields(fieldList.value)) };
  }
  if (last && !isUntouched(last, now)) {
    if (!hasLanded(last, now)) return { state: 'check', note: '上次没收到结果，后来单据又有变化，看不出写进去没有。为免写重复，没有再写，请打开记录核对' };
    pending.delete(id);
    return { state: 'written', note: '上次已经写进去了，没有重复写' };
  }
  const { root, notes } = planRow(item.outputs, now.root_values, { binding: opt.binding, specs: opt.specs, fields: flattenFields(fieldList.value), checks: item.checks });
  if (!Object.keys(root).length) return { state: 'kept', note: notes.join('；') || '没有要写的内容' };
  try {
    await props.patchRow!(id, root, now.updated_at);
    pending.delete(id);
    return { state: 'written', note: notes.join('；') };
  } catch (error) {
    if (isStale(error)) return { state: 'check', note: '这张单据刚刚被改过，这次没有写，免得盖掉别人的内容。请打开记录核对' };
    if (!isNoResult(error)) return { state: 'failed', note: writeFailText(error, flattenFields(fieldList.value)) };
    pending.set(id, { before: now, sent: root });
    return { state: 'unsure', note: writeFailText(error, flattenFields(fieldList.value)) };
  }
}

async function writeRows(items: AiToolBatch['items']) {
  writing.value = true;
  try {
    if (usesDirectory.value) await loadDirectory();
    for (const item of items) {
      // 一行一行写：同时写几十行容易被限流
      // eslint-disable-next-line no-await-in-loop
      writes.value = { ...writes.value, [item.record_id]: await writeOne(item) };
    }
  } finally {
    writing.value = false;
  }
  const message = `批量完成：${writeSummary.value || '没有识别成功的行'}`;
  if (unwritten.value || unsure.value || toCheck.value || held.value || !written.value) ElMessage.warning(message);
  else ElMessage.success(message);
  emit('done');
}

/** 只写还没写进去的那几行，用已经识别出来的结果，不再识别；没收到结果的先看单据，写进去了就不再写 */
function rewrite() {
  if (writing.value || !batch.value) return;
  writeRows(batch.value.items.filter((i) => ['failed', 'unsure', 'held'].includes(writes.value[i.record_id]?.state)));
}

async function doCancel() {
  if (!batch.value) return;
  try {
    batch.value = await cancelAiToolBatch(batch.value.id);
    stopPoll();
    step.value = 'done';
    if (writeBack.value && props.patchRow) {
      const done = batch.value.items.filter((i) => i.status === 'succeeded');
      writes.value = Object.fromEntries(done.map((i) => [i.record_id, { state: 'held', note: '已取消，还没有写' }]));
    }
    ElMessage.info(held.value ? '已取消。识别完的还没有写进单据，要写请点「写入这几行」' : '已取消');
  } catch (error) {
    ElMessage.error(toolErrorMessage(error, '取消失败'));
  }
}

const BATCH_TEXT: Record<AiToolBatch['status'], string> = { queued: '排队中', running: '识别中', succeeded: '识别完成', failed: '识别失败', cancelled: '已取消' };
const ITEM_TEXT: Record<string, string> = { queued: '排队中', running: '识别中', succeeded: '识别成功', failed: '识别失败', skipped: '没有识别' };
const WRITE_TEXT: Record<WriteResult['state'], string> = { written: '已写回', failed: '没有写进去', unsure: '没收到结果', check: '请核对', held: '还没有写', kept: '不用写' };
const WRITE_TONE = { written: 'success', failed: 'danger', unsure: 'warning', check: 'warning', held: 'warning', kept: 'info' } as const;

const labelOf = (id: string) => prepared.value.find((p) => p.record_id === id)?.label || id;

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
    :title="`批量运行${extName.one}`"
    width="min(760px, 94vw)"
    destroy-on-close
    :before-close="close"
  >
    <div v-loading="loading" class="ai-batch">
      <p v-if="step === 'pick' || step === 'estimate'" class="ai-batch__hint">已选 {{ rows.length }} 行。先估算点数，确认后再跑；含判断类出参的行不会自动写入。</p>

      <template v-if="step === 'pick' || step === 'estimate'">
        <div class="ai-batch__label">用哪个挂载</div>
        <ElRadioGroup v-if="options.length" v-model="selectedKey" class="ai-batch__opts">
          <ElRadio v-for="o in options" :key="o.key" :value="o.key" class="ai-batch__opt">{{ o.label }}</ElRadio>
        </ElRadioGroup>
        <div v-else class="ai-batch__empty">这张表还没挂可用的{{ extName.item }}</div>

        <ElCheckbox v-model="writeBack" class="ai-batch__check">跑完后自动写入非判断类字段（按挂载的写入规则）</ElCheckbox>

        <ElAlert v-if="usesDirectory && !directoryOk" type="warning" :closable="false" show-icon class="ai-batch__check" title="通讯录没有加载出来">
          识别出来的成员、部门要按通讯录对应。没加载出来就继续的话，结果会先留着不写进单据。
          <ElButton link type="primary" @click="reloadDirectory">重新加载</ElButton>
        </ElAlert>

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
            · 识别成功 {{ batch?.succeeded_count ?? 0 }}
            · 识别失败 {{ batch?.failed_count ?? 0 }}
            · 已耗 {{ batch?.points ?? 0 }} 点
            <ElTag v-if="batch" size="small" class="ml-8px">{{ BATCH_TEXT[batch.status] }}</ElTag>
          </div>
        </div>
        <p v-if="writeSummary" class="ai-batch__sum" :class="{ 'is-warn': unwritten || unsure || toCheck }">{{ writing ? '正在写入单据：' : '' }}{{ writeSummary }}</p>
        <ElTable v-if="batch?.items?.length" :data="batch.items" size="small" max-height="280" class="ai-batch__table">
          <ElTableColumn label="记录" min-width="130" show-overflow-tooltip>
            <template #default="{ row }">{{ labelOf(row.record_id) }}</template>
          </ElTableColumn>
          <ElTableColumn label="识别" width="84">
            <template #default="{ row }">{{ ITEM_TEXT[row.status] }}</template>
          </ElTableColumn>
          <ElTableColumn v-if="writeSummary" label="写回" min-width="210">
            <template #default="{ row }">
              <template v-if="writes[row.record_id]">
                <ElTag size="small" :type="WRITE_TONE[writes[row.record_id].state]">{{ WRITE_TEXT[writes[row.record_id].state] }}</ElTag>
                <div v-if="writes[row.record_id].note" class="ai-batch__note">{{ writes[row.record_id].note }}</div>
              </template>
              <template v-else>—</template>
            </template>
          </ElTableColumn>
          <ElTableColumn label="识别内容" min-width="130" show-overflow-tooltip>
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
      <ElButton v-if="step === 'done' && (unwritten || unsure || held)" type="primary" :loading="writing" @click="rewrite">{{ held && !unwritten && !unsure ? '写入这几行' : '重新写入' }}（不扣点）</ElButton>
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
.ai-batch__sum {
  margin: 0 0 12px;
  font-weight: 600;
}
.ai-batch__sum.is-warn {
  color: var(--el-color-warning-dark-2);
}
.ai-batch__note {
  color: var(--el-text-color-regular);
  font-size: 12px;
  line-height: 1.5;
  word-break: break-word;
}
.ai-batch__table {
  width: 100%;
}
.ml-8px {
  margin-left: 8px;
}
</style>
