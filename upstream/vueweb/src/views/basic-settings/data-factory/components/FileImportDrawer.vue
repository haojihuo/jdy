<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import * as XLSX from 'xlsx';
import { http } from '../api/http';
import { uploadOssFile } from '../api/oss';
import { sheetRangeStart, sheetToFilledMatrix } from '../utils/fileImportParse';
import {
  type FileImportPreviewLayout,
  type FileImportPreviewRow,
  buildExcelImportPreview,
  buildPreviewFromMatrix,
  formatApiErrorMessage,
} from '../utils/fileImportParse';
import { applyExcelSubtableExpand } from '../utils/excelSubtableExpand';
import FlatDataPreviewTable from './data-factory/preview/FlatDataPreviewTable.vue';

/** 浏览器 TextDecoder 支持的 CSV 常见编码（Excel 简体中文 CSV 多为 GBK/ANSI，默认 UTF-8 会乱码） */
const CSV_ENCODING_OPTIONS: ReadonlyArray<{ value: string; label: string }> = [
  { value: 'utf-8', label: 'UTF-8（默认）' },
  { value: 'gbk', label: 'GBK / ANSI（Excel 简体中文 CSV 常见）' },
  { value: 'gb18030', label: 'GB18030' },
  { value: 'big5', label: 'Big5（繁体中文）' },
  { value: 'utf-16le', label: 'UTF-16 LE' },
  { value: 'utf-16be', label: 'UTF-16 BE' },
  { value: 'iso-8859-1', label: 'ISO-8859-1（西欧）' },
];

const props = withDefaults(
  defineProps<{
    visible: boolean;
    /** 与数据源列表、保存接口一致；不传则读 VITE_DF_APP_ID / 默认 1 */
    appId?: number;
  }>(),
  { appId: undefined },
);

const emit = defineEmits<{
  (e: 'close'): void;
  (e: 'imported', payload: { sourceType: 'file'; datasetCode: string; datasetName: string }): void;
}>();

const datasetName = ref('');
const fileType = ref<'xlsx' | 'csv'>('xlsx');
const delimiter = ref(',');
const hasHeader = ref(true);
/** CSV 文件字节解码编码（与预览、提交至后端的 sample 一致） */
const csvEncoding = ref('utf-8');
const selectedFile = ref<File | null>(null);
const fileError = ref('');
const requestError = ref('');
const previewColumns = ref<string[]>([]);
const previewRows = ref<FileImportPreviewRow[]>([]);
const parsedRowsAll = ref<FileImportPreviewRow[]>([]);
/** 未 fill-down 的原始样例，提交后端供输入源按勾选决定是否补全 */
const parsedRowsRaw = ref<FileImportPreviewRow[]>([]);
const parsedTotalRows = ref(0);
const previewLayoutJson = ref<FileImportPreviewLayout | null>(null);
const parsing = ref(false);
const submitting = ref(false);

const OSS_MAX_BYTES = 20 * 1024 * 1024;

const canSubmit = computed(
  () =>
    datasetName.value.trim() !== '' &&
    selectedFile.value !== null &&
    previewColumns.value.length > 0,
);

watch(
  () => props.visible,
  (v) => {
    if (!v) return;
    datasetName.value = '';
    fileType.value = 'xlsx';
    delimiter.value = ',';
    hasHeader.value = true;
    csvEncoding.value = 'utf-8';
    selectedFile.value = null;
    fileError.value = '';
    requestError.value = '';
    previewColumns.value = [];
    previewRows.value = [];
    parsedRowsAll.value = [];
    parsedRowsRaw.value = [];
    parsedTotalRows.value = 0;
    previewLayoutJson.value = null;
    parsing.value = false;
    submitting.value = false;
  },
);

function readAsArrayBuffer(file: File): Promise<ArrayBuffer> {
  return new Promise((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => resolve(reader.result as ArrayBuffer);
    reader.onerror = () => reject(new Error('文件读取失败'));
    reader.readAsArrayBuffer(file);
  });
}

/**
 * 将 CSV 原始字节按所选编码转为字符串。
 * 说明：FileReader.readAsText 默认 UTF-8；国内 Excel「CSV UTF-8」以外常为系统 ANSI（在中文 Windows 上多为 GBK），需显式解码。
 */
function decodeCsvBytes(buffer: ArrayBuffer, encoding: string): string {
  const key = (encoding || 'utf-8').trim().toLowerCase();
  const labelMap: Record<string, string> = {
    'utf-8': 'utf-8',
    utf8: 'utf-8',
    gbk: 'gbk',
    gb18030: 'gb18030',
    big5: 'big5',
    'utf-16le': 'utf-16le',
    'utf-16be': 'utf-16be',
    'iso-8859-1': 'iso-8859-1',
  };
  const label = labelMap[key] ?? 'utf-8';
  try {
    const dec = new TextDecoder(label, { fatal: false });
    return dec.decode(new Uint8Array(buffer));
  } catch {
    try {
      return new TextDecoder('utf-8', { fatal: false }).decode(new Uint8Array(buffer));
    } catch {
      throw new Error('当前环境不支持所选编码，请换 UTF-8 或升级浏览器后重试');
    }
  }
}

/** 去掉 UTF-8 BOM（部分工具导出会在首字节带 U+FEFF） */
function stripLeadingBom(text: string): string {
  if (text.length > 0 && text.charCodeAt(0) === 0xfeff) return text.slice(1);
  return text;
}

function applyPreviewResult(
  result: ReturnType<typeof buildPreviewFromMatrix> & {
    previewLayout?: FileImportPreviewLayout | null;
    rowsBeforeExpand?: FileImportPreviewRow[];
  },
): void {
  previewColumns.value = result.columns;
  parsedRowsAll.value = result.rows;
  parsedRowsRaw.value = result.rowsBeforeExpand ?? result.rows;
  parsedTotalRows.value = result.totalRows;
  previewRows.value = result.rows;
  previewLayoutJson.value = result.previewLayout ?? null;
}

const previewColumnLabels = computed(() => {
  const layout = previewLayoutJson.value;
  if (!layout?.column_display_names) return previewColumns.value;
  return previewColumns.value.map((col) => layout.column_display_names?.[col]?.trim() || col);
});

const previewExpandHint = computed(() => {
  const layout = previewLayoutJson.value;
  if (!layout?.expanded) return '';
  const main = layout.main_fields?.length ?? 0;
  const sub = layout.sub_fields?.length ?? 0;
  if (main > 0 && sub > 0) {
    return `已展开子表：主表 ${main} 列，子表 ${sub} 列（主表字段已向下填充）`;
  }
  return '';
});

function parseCsv(text: string): void {
  const normalized = stripLeadingBom(text);
  const rawLines = normalized
    .replace(/\r/g, '')
    .split('\n')
    .filter((x) => x.trim() !== '');
  if (rawLines.length === 0) throw new Error('CSV 内容为空');
  const split = (line: string) => line.split(delimiter.value);
  const matrix = rawLines.map(split);
  const base = buildPreviewFromMatrix(matrix, hasHeader.value);
  const expanded = applyExcelSubtableExpand(base.columns, base.rows, null);
  applyPreviewResult({
    columns: expanded.columns,
    rows: expanded.rows as FileImportPreviewRow[],
    rowsBeforeExpand: base.rows as FileImportPreviewRow[],
    totalRows: expanded.rows.length,
    previewLayout: null,
  });
}

/** 将当前已选 CSV 文件按 csvEncoding 解码并写入预览（供选文件与「编码/分隔符/表头」变更时复用） */
async function runCsvDecodeAndParse(): Promise<void> {
  const file = selectedFile.value;
  if (!file) return;
  const buf = await readAsArrayBuffer(file);
  const text = decodeCsvBytes(buf, csvEncoding.value);
  parseCsv(text);
}

watch([delimiter, hasHeader, csvEncoding], () => {
  if (!props.visible || !selectedFile.value) return;
  parsing.value = true;
  fileError.value = '';
  void (async () => {
    try {
      if (fileType.value === 'csv') {
        await runCsvDecodeAndParse();
      } else {
        const bytes = await readAsArrayBuffer(selectedFile.value!);
        parseExcel(bytes);
      }
    } catch (e: unknown) {
      fileError.value = e instanceof Error ? e.message : '解析失败';
      previewColumns.value = [];
      previewRows.value = [];
      parsedRowsAll.value = [];
      parsedTotalRows.value = 0;
      previewLayoutJson.value = null;
    } finally {
      parsing.value = false;
    }
  })();
});

function parseExcel(bytes: ArrayBuffer): void {
  const wb = XLSX.read(bytes, { type: 'array' });
  const sheetName = wb.SheetNames[0];
  if (!sheetName) throw new Error('Excel 中未找到工作表');
  const sheet = wb.Sheets[sheetName];
  const matrix = sheetToFilledMatrix(sheet, XLSX);
  const rangeStart = sheetRangeStart(sheet, XLSX);
  const result = buildExcelImportPreview(
    matrix,
    hasHeader.value,
    sheet['!merges'],
    rangeStart.row,
    rangeStart.col,
  );
  applyPreviewResult(result);
}

async function onSelectFile(event: Event): Promise<void> {
  const input = event.target as HTMLInputElement;
  const file = input.files?.[0] ?? null;
  fileError.value = '';
  requestError.value = '';
  previewColumns.value = [];
  previewRows.value = [];
  parsedRowsAll.value = [];
  parsedTotalRows.value = 0;
  previewLayoutJson.value = null;
  if (!file) return;
  const lowerName = file.name.toLowerCase();
  if (fileType.value === 'csv' && !lowerName.endsWith('.csv')) {
    fileError.value = '当前文件类型为 CSV，请选择 .csv 文件';
    return;
  }
  if (fileType.value === 'xlsx' && !(lowerName.endsWith('.xlsx') || lowerName.endsWith('.xls'))) {
    fileError.value = '当前文件类型为 Excel，请选择 .xlsx / .xls 文件';
    return;
  }
  if (file.size > OSS_MAX_BYTES) {
    fileError.value = '文件过大，OSS 上传最大支持 20MB';
    return;
  }

  selectedFile.value = file;
  parsing.value = true;
  try {
    if (fileType.value === 'csv') {
      await runCsvDecodeAndParse();
    } else {
      const bytes = await readAsArrayBuffer(file);
      parseExcel(bytes);
    }
  } catch (e: unknown) {
    fileError.value = e instanceof Error ? e.message : '解析失败';
  } finally {
    parsing.value = false;
  }
}

function onConfirm(): void {
  if (!canSubmit.value || !selectedFile.value) return;
  void submitToBackend();
}

function inferTypeFromValues(values: Array<string | number | boolean | null>): string {
  const filtered = values.filter((v) => v !== null && String(v).trim() !== '');
  if (!filtered.length) return 'string';
  const isBool = filtered.every((v) =>
    ['true', 'false', '0', '1'].includes(String(v).toLowerCase()),
  );
  if (isBool) return 'bool';
  const isInt = filtered.every((v) => /^-?\d+$/.test(String(v)));
  if (isInt) return 'int';
  const isDecimal = filtered.every((v) => /^-?\d+(\.\d+)?$/.test(String(v)));
  if (isDecimal) return 'decimal';
  const isDateTime = filtered.every((v) => !Number.isNaN(Date.parse(String(v))));
  if (isDateTime) return 'datetime';
  return 'string';
}

function buildColumnsPayload() {
  const layout = previewLayoutJson.value;
  return previewColumns.value.map((col) => {
    const colValues = parsedRowsAll.value.map((row) => row[col] ?? null);
    const displayName = layout?.column_display_names?.[col]?.trim() || col;
    const tableType = layout?.sub_fields?.includes(col)
      ? 'sub'
      : layout?.main_fields?.includes(col)
        ? 'main'
        : undefined;
    return {
      column_name: col,
      original_name: displayName,
      inferred_type: inferTypeFromValues(colValues),
      is_nullable: 1,
      sample_values_json: colValues.slice(0, 10),
      stats_json: {
        sample_non_empty: colValues.filter((x) => x !== null && String(x).trim() !== '').length,
        ...(tableType ? { table_type: tableType } : {}),
      },
    };
  });
}

function resolveAppId(): number {
  if (typeof props.appId === 'number' && Number.isInteger(props.appId) && props.appId > 0) {
    return props.appId;
  }
  const raw = import.meta.env.VITE_DF_APP_ID;
  const parsed = Number(raw);
  if (Number.isInteger(parsed) && parsed > 0) return parsed;
  return 1;
}

async function submitToBackend(): Promise<void> {
  if (!selectedFile.value) return;
  submitting.value = true;
  requestError.value = '';
  try {
    const appId = resolveAppId();

    const ossRecord = await uploadOssFile(selectedFile.value);

    const uploadResp = await http.post('/api/v1/file-import/upload', {
      app_id: appId,
      source_name: datasetName.value.trim(),
      import_type: fileType.value === 'csv' ? 'csv' : 'excel',
      header_mode: hasHeader.value ? 1 : 0,
      ...(fileType.value === 'csv' ? { delimiter: delimiter.value } : {}),
      oss_file_id: ossRecord.id,
    });
    const jobId = uploadResp?.data?.data?.job_id;
    if (!jobId) throw new Error('上传成功但未返回 job_id');

    await http.post(`/api/v1/file-import/${jobId}/parse`, {
      parsed_rows: parsedTotalRows.value,
      encoding: csvEncoding.value,
      sample_rows_json: parsedRowsRaw.value.length > 0 ? parsedRowsRaw.value : parsedRowsAll.value,
      columns: buildColumnsPayload(),
      ...(previewLayoutJson.value ? { preview_layout_json: previewLayoutJson.value } : {}),
    });

    const confirmResp = await http.post(`/api/v1/file-import/${jobId}/confirm`);
    const sourceCode = confirmResp?.data?.data?.source_code;
    const sourceName = confirmResp?.data?.data?.source_name;
    emit('imported', {
      sourceType: 'file',
      datasetCode: sourceCode || `file_${Date.now()}`,
      datasetName: sourceName || datasetName.value.trim(),
    });
  } catch (e: unknown) {
    requestError.value = formatApiErrorMessage(e, '导入失败，请重试');
  } finally {
    submitting.value = false;
  }
}
</script>

<template>
  <Teleport to="body">
    <div v-if="visible" class="drawer-mask" @click.self="emit('close')">
      <aside class="drawer">
        <header class="drawer__header">
          <div>
            <p class="drawer__eyebrow">文件导入</p>
            <h3 class="drawer__title">新建数据集（文件类型）</h3>
          </div>
          <button type="button" class="drawer__close" @click="emit('close')">×</button>
        </header>

        <div class="drawer__steps">
          <span class="step step--active">1 上传文件</span>
          <span class="step">2 字段设置</span>
          <span class="step">3 预览数据</span>
        </div>

        <section class="drawer__body">
          <div class="form-row">
            <label>数据集名称</label>
            <input v-model.trim="datasetName" type="text" placeholder="请输入数据集名称" />
          </div>

          <div class="form-row">
            <label>文件类型</label>
            <div class="type-switch">
              <button
                type="button"
                :class="{ active: fileType === 'xlsx' }"
                @click="fileType = 'xlsx'"
              >
                xlsx
              </button>
              <button
                type="button"
                :class="{ active: fileType === 'csv' }"
                @click="fileType = 'csv'"
              >
                csv
              </button>
            </div>
          </div>

          <div v-if="fileType === 'csv'" class="form-row">
            <label>分隔符</label>
            <select v-model="delimiter">
              <option value=",">逗号 (,)</option>
              <option value=";">分号 (;)</option>
              <option value="\t">Tab</option>
              <option value="|">竖线 (|)</option>
            </select>
          </div>

          <!-- 字符编码：与 Excel 导出 CSV 实际编码一致，否则中文列名与内容会显示为乱码 -->
          <div v-if="fileType === 'csv'" class="form-row">
            <label>字符编码</label>
            <select v-model="csvEncoding">
              <option v-for="opt in CSV_ENCODING_OPTIONS" :key="opt.value" :value="opt.value">
                {{ opt.label }}
              </option>
            </select>
          </div>

          <div class="form-row">
            <label>表头</label>
            <div class="type-switch">
              <button type="button" :class="{ active: hasHeader }" @click="hasHeader = true">
                有表头
              </button>
              <button type="button" :class="{ active: !hasHeader }" @click="hasHeader = false">
                无表头
              </button>
            </div>
          </div>

          <label class="upload-box">
            <input
              type="file"
              :accept="fileType === 'csv' ? '.csv' : '.xlsx,.xls'"
              @change="onSelectFile"
            />
            <span v-if="selectedFile">已选择：{{ selectedFile.name }}</span>
            <span v-else>点击或拖拽文件到此处上传</span>
          </label>
          <p v-if="fileError" class="err">{{ fileError }}</p>
          <p v-if="requestError" class="err">{{ requestError }}</p>
          <p v-if="parsing" class="tip">正在解析文件，请稍候...</p>

          <div v-if="previewColumns.length > 0" class="preview">
            <h4>上传预览（扁平化结果，每页 100 条）</h4>
            <p v-if="previewExpandHint" class="preview-hint">{{ previewExpandHint }}</p>
            <FlatDataPreviewTable
              :columns="previewColumns"
              :column-labels="previewColumnLabels"
              :rows="previewRows"
              :page-size="100"
            />
          </div>
        </section>

        <footer class="drawer__footer">
          <button type="button" class="btn ghost" @click="emit('close')">取消</button>
          <button
            type="button"
            class="btn primary"
            :disabled="!canSubmit || submitting"
            @click="onConfirm"
          >
            {{ submitting ? '导入中...' : '确认导入' }}
          </button>
        </footer>
      </aside>
    </div>
  </Teleport>
</template>

<style scoped>
.drawer-mask {
  position: fixed;
  inset: 0;
  background: rgba(15, 23, 42, 0.35);
  z-index: 60;
  display: flex;
  justify-content: flex-end;
}
.drawer {
  width: min(780px, 92vw);
  background: #fff;
  height: 100%;
  display: flex;
  flex-direction: column;
  box-shadow: -10px 0 30px rgba(15, 23, 42, 0.16);
}
.drawer__header {
  padding: 18px 20px;
  border-bottom: 1px solid #e5e7eb;
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
}
.drawer__eyebrow {
  margin: 0;
  font-size: 12px;
  color: #1677ff;
  font-weight: 600;
}
.drawer__title {
  margin: 4px 0 0;
  font-size: 24px;
}
.drawer__close {
  width: 36px;
  height: 36px;
  border: 1px solid #d1d5db;
  border-radius: 10px;
  background: #fff;
  cursor: pointer;
  font-size: 22px;
  color: #64748b;
}
.drawer__steps {
  display: flex;
  gap: 8px;
  padding: 10px 20px;
  border-bottom: 1px solid #eef1f5;
}
.step {
  font-size: 12px;
  color: #94a3b8;
}
.step--active {
  color: #1677ff;
  font-weight: 600;
}
.drawer__body {
  padding: 16px 20px;
  overflow: auto;
  flex: 1;
}
.form-row {
  margin-bottom: 12px;
}
.form-row label {
  display: block;
  margin-bottom: 6px;
  font-size: 12px;
  color: #64748b;
  font-weight: 600;
}
.form-row input,
.form-row select {
  width: 100%;
  height: 36px;
  border: 1px solid #dbe2ea;
  border-radius: 8px;
  padding: 0 10px;
}
.type-switch {
  display: flex;
  gap: 6px;
}
.type-switch button {
  height: 32px;
  border: 1px solid #dbe2ea;
  background: #fff;
  border-radius: 8px;
  padding: 0 12px;
  cursor: pointer;
}
.type-switch button.active {
  border-color: #1677ff;
  background: #eff6ff;
  color: #1677ff;
}
.upload-box {
  margin-top: 6px;
  display: flex;
  align-items: center;
  justify-content: center;
  height: 120px;
  border: 1px dashed #cbd5e1;
  border-radius: 10px;
  background: #f8fafc;
  color: #475569;
  cursor: pointer;
}
.upload-box input {
  display: none;
}
.err {
  color: #dc2626;
  margin: 8px 0 0;
  font-size: 12px;
}
.tip {
  color: #1677ff;
  margin: 8px 0 0;
  font-size: 12px;
}
.preview {
  margin-top: 14px;
}
.preview h4 {
  margin: 0 0 8px;
  font-size: 13px;
  color: #334155;
}
.preview-hint {
  margin: 0 0 8px;
  font-size: 12px;
  color: #1677ff;
}
.preview__table-wrap {
  border: 1px solid #e5e7eb;
  border-radius: 8px;
  max-height: 240px;
  overflow: auto;
}
table {
  width: 100%;
  border-collapse: collapse;
  font-size: 12px;
}
th,
td {
  border-bottom: 1px solid #eef1f5;
  padding: 6px 8px;
  text-align: left;
  white-space: nowrap;
}
thead th {
  position: sticky;
  top: 0;
  background: #f8fafc;
}
.drawer__footer {
  padding: 14px 20px;
  border-top: 1px solid #e5e7eb;
  display: flex;
  justify-content: flex-end;
  gap: 10px;
}
.btn {
  height: 36px;
  border-radius: 10px;
  padding: 0 16px;
  border: 1px solid #d1d5db;
  background: #fff;
  cursor: pointer;
}
.btn.primary {
  border-color: #1677ff;
  background: #1677ff;
  color: #fff;
}
.btn.primary:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}
</style>
