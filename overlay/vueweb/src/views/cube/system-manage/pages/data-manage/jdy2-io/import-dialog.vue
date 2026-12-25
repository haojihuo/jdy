<script setup lang="ts">
/**
 * Excel 导入（低代码第四波 Z1）：选文件 → 字段对应 + 查重设置 → 分批预览 → 分批确认导入 → 结果 + 错误报告。
 * 文件在浏览器里解析；值的转换、校验、查重、权限都在服务端（每批预览 ≤500 行、每批导入 ≤200 行）。
 */
import { computed, ref, watch } from 'vue';
import { ElMessage, ElMessageBox } from 'element-plus';
import {
  type CellValue,
  type CommitRow,
  type DedupeMode,
  type FormsIoField,
  type FormsIoScope,
  type FormsIoSettings,
  FormsIoError,
  type FormsIoJob,
  type ImportRowError,
  type ImportRowInput,
  type PreviewRow,
  commitFormsImport,
  finishFormsImport,
  previewFormsImport,
  startFormsImport,
} from '@/service/api/jdy2-forms-io';
import { billingHandled } from './billing-hint';
import { type ParsedSheet, cellForField, downloadTemplate, downloadWorkbook, parseSheetFile, safeFileBase, timestampForFile } from './xlsx-utils';

const props = defineProps<{ scope: FormsIoScope; settings: FormsIoSettings }>();
const emit = defineEmits<{ (e: 'done'): void }>();
const visible = defineModel<boolean>({ required: true });

type Step = 'file' | 'map' | 'preview' | 'commit' | 'result';
const step = ref<Step>('file');
const fileName = ref('');
const parsing = ref(false);
const sheet = ref<ParsedSheet | null>(null);
/** 表格列下标 → 字段 code（'' = 不导入） */
const mapping = ref<string[]>([]);
const dedupeFields = ref<string[]>([]);
const dedupeMode = ref<DedupeMode>('skip');
const busy = ref(false);
const progress = ref(0);
const previewRows = ref<PreviewRow[]>([]);
const commitRows = ref<CommitRow[]>([]);
const jobId = ref(0);
const aborted = ref(false);
/** 整次导入要说明的事：每一批都可能带，同一句只说一遍 */
const notices = ref<string[]>([]);
function addNotices(job?: FormsIoJob) {
  notices.value = [...new Set([...notices.value, ...(job?.notices ?? [])])];
}

const fields = computed(() => props.settings.fields);
const fieldByCode = computed(() => new Map(fields.value.map((f) => [f.code, f])));
const importableFields = computed(() => fields.value.filter((f) => f.importable));
const limits = computed(() => props.settings.limits);

function reset() {
  step.value = 'file';
  fileName.value = '';
  sheet.value = null;
  mapping.value = [];
  dedupeFields.value = [...props.settings.default_dedupe_fields];
  dedupeMode.value = 'skip';
  busy.value = false;
  progress.value = 0;
  previewRows.value = [];
  commitRows.value = [];
  jobId.value = 0;
  aborted.value = false;
}

watch(visible, (v) => {
  if (v) reset();
});

function norm(s: string): string {
  return s.replace(/\s+/g, '').replace(/[（(].*?[)）]$/, '').toLowerCase();
}

function autoMatch(header: string): string {
  const h = header.trim();
  if (!h) return '';
  const all = fields.value;
  const exact = all.find((f) => f.header === h) ?? all.find((f) => f.label === h) ?? all.find((f) => f.code === h);
  if (exact) return exact.importable ? exact.code : '';
  const loose = all.filter((f) => norm(f.label) === norm(h));
  return loose.length === 1 && loose[0].importable ? loose[0].code : '';
}

async function onFileChange(ev: Event) {
  const input = ev.target as HTMLInputElement;
  const file = input.files?.[0];
  input.value = '';
  if (!file) return;
  if (!/\.(xlsx|xls|csv)$/i.test(file.name)) {
    ElMessage.warning('只支持 .xlsx、.xls、.csv 文件');
    return;
  }
  if (file.size > 20 * 1024 * 1024) {
    ElMessage.warning('文件不能超过 20MB');
    return;
  }
  parsing.value = true;
  try {
    const parsed = await parseSheetFile(file);
    if (!parsed.headers.length) throw new Error('第一行（表头）是空的');
    if (parsed.headers.length > limits.value.max_import_columns) {
      throw new Error(`表格最多 ${limits.value.max_import_columns} 列，这个文件有 ${parsed.headers.length} 列`);
    }
    if (!parsed.raw.length) throw new Error('表格里没有数据行');
    if (parsed.raw.length > limits.value.max_import_rows) {
      throw new Error(`一次最多导入 ${limits.value.max_import_rows} 行，这个文件有 ${parsed.raw.length} 行，请拆开导入`);
    }
    sheet.value = parsed;
    fileName.value = file.name;
    const used = new Set<string>();
    mapping.value = parsed.headers.map((h) => {
      const code = autoMatch(h);
      if (!code || used.has(code)) return '';
      used.add(code);
      return code;
    });
    const mapped = new Set(mapping.value.filter(Boolean));
    dedupeFields.value = props.settings.default_dedupe_fields.filter((c) => mapped.has(c));
    step.value = 'map';
  } catch (e) {
    ElMessage.error(e instanceof Error ? e.message : '文件读取失败');
  } finally {
    parsing.value = false;
  }
}

const mappedCodes = computed(() => mapping.value.filter(Boolean));
const ignoredHeaders = computed(() => {
  const s = sheet.value;
  if (!s) return [] as Array<{ header: string; reason: string }>;
  return s.headers
    .map((h, i) => {
      if (mapping.value[i]) return null;
      const f = fields.value.find((x) => x.header === h || x.label === h);
      return { header: h || `第 ${i + 1} 列`, reason: f && !f.importable ? (f.reason ?? '不能导入') : '未对应字段' };
    })
    .filter((x): x is { header: string; reason: string } => x !== null);
});
const dedupeCandidates = computed(() => importableFields.value.filter((f) => f.dedupe && mappedCodes.value.includes(f.code)));
const missingRequired = computed(() =>
  importableFields.value.filter((f) => f.required && !mappedCodes.value.includes(f.code)).map((f) => f.label),
);

function optionsFor(col: number): FormsIoField[] {
  const taken = new Set(mapping.value.filter((c, i) => c && i !== col));
  return importableFields.value.filter((f) => !taken.has(f.code));
}

watch(mappedCodes, (codes) => {
  dedupeFields.value = dedupeFields.value.filter((c) => codes.includes(c));
});

function buildRows(): ImportRowInput[] {
  const s = sheet.value;
  if (!s) return [];
  const rows: ImportRowInput[] = [];
  s.raw.forEach((r, idx) => {
    const values: Record<string, CellValue> = {};
    mapping.value.forEach((code, col) => {
      if (!code) return;
      const f = fieldByCode.value.get(code);
      if (!f) return;
      values[code] = cellForField(f, r[col] ?? null, s.text[idx]?.[col] ?? '');
    });
    rows.push({ row_no: s.rowNos[idx], values });
  });
  return rows;
}

/** 本月剩余可导入行数（套餐 form_import_rows）：-1 不限，null 不知道 */
const importRemaining = computed(() => props.settings.billing?.import_remaining ?? null);

function errText(e: unknown): string {
  return e instanceof FormsIoError || e instanceof Error ? e.message : '请求失败';
}

/** 一两句能看完的用提示条；长的（比如为什么不能导入、该怎么办）用弹窗，免得没看完就消失 */
function showFailure(e: unknown) {
  if (billingHandled(e)) return;
  const text = errText(e);
  if (text.length > 40) ElMessageBox.alert(text, '没有导入', { type: 'warning', confirmButtonText: '知道了' }).catch(() => undefined);
  else ElMessage.error(text);
}

async function runPreview() {
  if (!mappedCodes.value.length) {
    ElMessage.warning('至少对应一个字段');
    return;
  }
  if (dedupeFields.value.length > 3) {
    ElMessage.warning('查重字段最多 3 个');
    return;
  }
  step.value = 'preview';
  busy.value = true;
  progress.value = 0;
  previewRows.value = [];
  const rows = buildRows();
  const size = limits.value.preview_batch;
  const seen = new Map<string, number>();
  try {
    for (let i = 0; i < rows.length; i += size) {
      const batch = rows.slice(i, i + size);
      const res = await previewFormsImport(props.scope, {
        rows: batch,
        dedupe_fields: dedupeFields.value,
        dedupe_mode: dedupeMode.value,
      });
      for (const r of res.rows) {
        // 跨批次的文件内重复：服务端只看得到本批，这里补上
        if (r.dedupe_key) {
          const first = seen.get(r.dedupe_key);
          if (first !== undefined && first !== r.row_no && r.status === 'ok') {
            r.status = 'duplicate';
            r.duplicate_of = 'row';
            r.duplicate_row = first;
            r.action = dedupeMode.value;
          } else if (first === undefined) {
            seen.set(r.dedupe_key, r.row_no);
          }
        }
        previewRows.value.push(r);
      }
      progress.value = Math.round(((i + batch.length) / rows.length) * 100);
    }
  } catch (e) {
    showFailure(e);
    step.value = 'map';
  } finally {
    busy.value = false;
  }
}

const previewCounts = computed(() => {
  const c = { ok: 0, error: 0, duplicate: 0 };
  for (const r of previewRows.value) c[r.status] += 1;
  return c;
});
const previewProblems = computed(() => previewRows.value.filter((r) => r.status !== 'ok').slice(0, 500));

function modeText(m: DedupeMode): string {
  return m === 'skip' ? '跳过' : m === 'update' ? '更新已有记录' : '仍然新增';
}

function describeRow(r: PreviewRow): string {
  if (r.errors.length) return r.errors.map(formatErr).join('；');
  if (r.status === 'duplicate') {
    const what = r.duplicate_of === 'row' ? `和文件第 ${r.duplicate_row} 行重复` : `已有 ${r.match_count} 条相同记录`;
    return `${what}，将${modeText(r.action as DedupeMode)}`;
  }
  return '';
}

function formatErr(e: ImportRowError): string {
  return e.label ? `${e.label}：${e.message}` : e.message;
}

async function runCommit() {
  const rows = buildRows();
  const remaining = importRemaining.value;
  if (remaining !== null && remaining >= 0 && rows.length > remaining) {
    try {
      await ElMessageBox.confirm(
        `本月剩余可导入 ${remaining} 行，这个文件有 ${rows.length} 行。超出额度的那一批会被整批拒绝，建议先拆小文件或升级套餐。仍然开始？`,
        '导入额度不足',
        { type: 'warning', confirmButtonText: '仍然开始', cancelButtonText: '取消' },
      );
    } catch {
      return;
    }
  }
  try {
    await ElMessageBox.confirm(
      `共 ${rows.length} 行，有错误的行会被跳过并写进错误报告。重复数据按「${modeText(dedupeMode.value)}」处理。导入后不能撤销，确定导入？`,
      '确认导入',
      { type: 'warning', confirmButtonText: '开始导入', cancelButtonText: '再看看' },
    );
  } catch {
    return;
  }
  step.value = 'commit';
  busy.value = true;
  progress.value = 0;
  commitRows.value = [];
  aborted.value = false;
  notices.value = [];
  try {
    const started = await startFormsImport(props.scope, {
      file_name: fileName.value,
      total_rows: rows.length,
      column_count: sheet.value?.headers.length ?? 0,
      dedupe_fields: dedupeFields.value,
      dedupe_mode: dedupeMode.value,
      mapped_fields: mappedCodes.value,
    });
    jobId.value = started.job_id;
    const size = limits.value.commit_batch;
    let batchNo = 0;
    for (let i = 0; i < rows.length; i += size) {
      if (aborted.value) break;
      batchNo += 1;
      const batch = rows.slice(i, i + size);
      const res = await commitFormsImport(props.scope, { job_id: jobId.value, batch_no: batchNo, rows: batch });
      commitRows.value.push(...res.rows);
      addNotices(res.job);
      progress.value = Math.round(((i + batch.length) / rows.length) * 100);
    }
  } catch (e) {
    showFailure(e);
  } finally {
    if (jobId.value) {
      try {
        addNotices((await finishFormsImport(props.scope, jobId.value, aborted.value || commitRows.value.length < rows.length)).job);
      } catch {
        // 收尾失败不影响结果展示
      }
    }
    busy.value = false;
    step.value = 'result';
    emit('done');
  }
}

const resultCounts = computed(() => {
  const c = { created: 0, updated: 0, skipped: 0, failed: 0 };
  for (const r of commitRows.value) c[r.result] += 1;
  return c;
});
const notProcessed = computed(() => Math.max(0, (sheet.value?.raw.length ?? 0) - commitRows.value.length));

async function downloadErrorReport() {
  const s = sheet.value;
  if (!s) return;
  const failed = new Map(commitRows.value.filter((r) => r.result === 'failed').map((r) => [r.row_no, r]));
  const done = new Set(commitRows.value.map((r) => r.row_no));
  const out: Array<Array<string | number | null>> = [[...s.headers, '原行号', '错误原因']];
  s.raw.forEach((r, idx) => {
    const rowNo = s.rowNos[idx];
    const f = failed.get(rowNo);
    let reason = '';
    if (f) reason = (f.errors ?? []).map(formatErr).join('；') || '导入失败';
    else if (!done.has(rowNo)) reason = '未处理（导入中断）';
    if (!reason) return;
    out.push([...r.map((v) => (typeof v === 'boolean' ? String(v) : v)), rowNo, reason]);
  });
  if (out.length === 1) {
    ElMessage.info('没有失败的行');
    return;
  }
  await downloadWorkbook(`${safeFileBase(fileName.value.replace(/\.[^.]+$/, ''))}_错误报告_${timestampForFile()}.xlsx`, [
    { name: '错误报告', rows: out },
  ]);
}

async function onClose(done: () => void) {
  if (step.value === 'commit' && busy.value) {
    try {
      await ElMessageBox.confirm('正在导入，关闭会在当前这一批完成后停止，已导入的数据不会撤销。确定停止？', '停止导入', {
        type: 'warning',
      });
      aborted.value = true;
    } catch {
      return;
    }
    return;
  }
  done();
}

function templateDownload() {
  downloadTemplate(props.settings.file_base, fields.value).catch((e) => ElMessage.error(errText(e)));
}
</script>

<template>
  <ElDialog
    v-model="visible"
    title="导入数据"
    width="880px"
    append-to-body
    destroy-on-close
    :close-on-click-modal="false"
    :before-close="onClose"
  >
    <div v-if="step === 'file'" class="jdy2-io-import">
      <p v-if="importRemaining !== null && importRemaining >= 0" class="jdy2-io-tip">
        本月剩余可导入 <b>{{ importRemaining }}</b> 行（按新增 + 更新的行数计）。
      </p>
      <p class="jdy2-io-tip">
        支持 .xlsx、.xls、.csv。读取第一个工作表，第一行是表头（填字段标题），最多 {{ limits.max_import_rows }} 行、{{
          limits.max_import_columns
        }} 列。子表单、公式、流水号、附件等字段不能导入。
      </p>
      <div class="jdy2-io-actions">
        <label class="jdy2-io-file">
          <input type="file" accept=".xlsx,.xls,.csv" :disabled="parsing" @change="onFileChange" />
          <span>{{ parsing ? '正在读取…' : '选择文件' }}</span>
        </label>
        <ElButton link type="primary" @click="templateDownload">下载导入模板</ElButton>
      </div>
    </div>

    <div v-else-if="step === 'map'" class="jdy2-io-import">
      <p class="jdy2-io-tip">
        文件：{{ fileName }}，共 {{ sheet?.raw.length }} 行。请核对每一列对应的字段。
        <template v-if="importRemaining !== null && importRemaining >= 0">本月剩余可导入 {{ importRemaining }} 行。</template>
      </p>
      <ElTable :data="sheet?.headers.map((h, i) => ({ h, i })) ?? []" max-height="300" size="small" border>
        <ElTableColumn label="表格列" min-width="180">
          <template #default="{ row }">{{ row.h || `第 ${row.i + 1} 列` }}</template>
        </ElTableColumn>
        <ElTableColumn label="导入到字段" min-width="240">
          <template #default="{ row }">
            <ElSelect v-model="mapping[row.i]" clearable placeholder="不导入" size="small" style="width: 100%">
              <ElOption v-for="f in optionsFor(row.i)" :key="f.code" :label="f.header" :value="f.code" />
            </ElSelect>
          </template>
        </ElTableColumn>
      </ElTable>
      <p v-if="ignoredHeaders.length" class="jdy2-io-warn">
        不导入的列：{{ ignoredHeaders.map((x) => `${x.header}（${x.reason}）`).join('、') }}
      </p>
      <p v-if="missingRequired.length" class="jdy2-io-warn">
        必填字段没有对应：{{ missingRequired.join('、') }}（新增的行会报错；没有默认值时只能用「更新已有记录」）
      </p>
      <div class="jdy2-io-dedupe">
        <div class="jdy2-io-row">
          <span class="jdy2-io-label">查重字段</span>
          <ElSelect v-model="dedupeFields" multiple :multiple-limit="3" clearable placeholder="不查重" size="small" style="width: 360px">
            <ElOption v-for="f in dedupeCandidates" :key="f.code" :label="f.header" :value="f.code" />
          </ElSelect>
        </div>
        <div v-if="dedupeFields.length" class="jdy2-io-row">
          <span class="jdy2-io-label">遇到重复</span>
          <ElRadioGroup v-model="dedupeMode" size="small">
            <ElRadio value="skip">跳过</ElRadio>
            <ElRadio value="update">更新已有记录（只覆盖表格里有值的字段）</ElRadio>
            <ElRadio value="create">仍然新增</ElRadio>
          </ElRadioGroup>
        </div>
      </div>
    </div>

    <div v-else-if="step === 'preview'" class="jdy2-io-import">
      <ElProgress v-if="busy" :percentage="progress" />
      <template v-else>
        <p class="jdy2-io-tip">
          可导入 {{ previewCounts.ok }} 行，重复 {{ previewCounts.duplicate }} 行，有错误 {{ previewCounts.error }} 行。
        </p>
        <ElTable v-if="previewProblems.length" :data="previewProblems" max-height="320" size="small" border>
          <ElTableColumn prop="row_no" label="行号" width="80" />
          <ElTableColumn label="状态" width="90">
            <template #default="{ row }">
              <ElTag :type="row.status === 'error' ? 'danger' : 'warning'" size="small">
                {{ row.status === 'error' ? '错误' : '重复' }}
              </ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="说明" min-width="400">
            <template #default="{ row }">{{ describeRow(row) }}</template>
          </ElTableColumn>
        </ElTable>
      </template>
    </div>

    <div v-else-if="step === 'commit'" class="jdy2-io-import">
      <p class="jdy2-io-tip">正在导入，请不要关闭页面…</p>
      <ElProgress :percentage="progress" />
    </div>

    <div v-else class="jdy2-io-import">
      <p class="jdy2-io-tip">
        新增 {{ resultCounts.created }} 条，更新 {{ resultCounts.updated }} 条，跳过 {{ resultCounts.skipped }} 条，失败
        {{ resultCounts.failed }} 条<template v-if="notProcessed">，未处理 {{ notProcessed }} 行</template>。
      </p>
      <p v-for="n in notices" :key="n" class="jdy2-io-warn">{{ n }}</p>
      <ElButton v-if="resultCounts.failed || notProcessed" type="primary" link @click="downloadErrorReport">
        下载错误报告
      </ElButton>
    </div>

    <template #footer>
      <template v-if="step === 'map'">
        <ElButton @click="step = 'file'">重新选择文件</ElButton>
        <ElButton type="primary" @click="runPreview">下一步：预览</ElButton>
      </template>
      <template v-else-if="step === 'preview' && !busy">
        <ElButton @click="step = 'map'">返回修改</ElButton>
        <ElButton type="primary" :disabled="!previewCounts.ok && !previewCounts.duplicate" @click="runCommit">
          确认导入
        </ElButton>
      </template>
      <template v-else-if="step === 'result'">
        <ElButton type="primary" @click="visible = false">完成</ElButton>
      </template>
    </template>
  </ElDialog>
</template>

<style scoped>
.jdy2-io-import {
  min-height: 160px;
}
.jdy2-io-tip {
  margin: 0 0 12px;
  color: var(--el-text-color-regular);
  line-height: 1.6;
}
.jdy2-io-warn {
  margin: 8px 0 0;
  color: var(--el-color-warning);
  font-size: 13px;
}
.jdy2-io-actions {
  display: flex;
  align-items: center;
  gap: 16px;
}
.jdy2-io-file {
  position: relative;
  display: inline-flex;
  align-items: center;
  padding: 6px 16px;
  border: 1px dashed var(--el-border-color);
  border-radius: 4px;
  cursor: pointer;
}
.jdy2-io-file input {
  position: absolute;
  inset: 0;
  opacity: 0;
  cursor: pointer;
}
.jdy2-io-dedupe {
  margin-top: 16px;
}
.jdy2-io-row {
  display: flex;
  align-items: center;
  gap: 12px;
  margin-bottom: 8px;
}
.jdy2-io-label {
  width: 70px;
  color: var(--el-text-color-secondary);
}
</style>
