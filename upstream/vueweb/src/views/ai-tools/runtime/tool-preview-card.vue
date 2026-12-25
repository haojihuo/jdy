<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ElButton, ElCheckbox, ElDialog, ElInput, ElInputNumber, ElOption, ElSelect, ElTag, ElTooltip } from 'element-plus';
import type { AiParamType, AiToolCheck, AiToolRunResult } from '@/service/api/ai-tools';
import { type ConvertedTable, displayValue } from '../shared/binding';
import { checkText, checkTone, engineName, looksRight } from '../shared/checks';
import { extName } from '@/utils/ext-name';

/**
 * 识别结果对照卡：左边现在填的、右边 AI 给的，逐项勾选后写入。
 * 判断类（低把握 / 等级 / 类别）默认不勾，逼人看一眼。
 * 第三批：每行可以就地改（改过的会记进 edited_keys，用来算「改后采纳」），并显示 AI 给的依据。
 */

export interface PreviewRow {
  key: string;
  label: string;
  current: unknown;
  /** 换算成目标控件能存的值；null = 不能自动写 */
  value: unknown;
  display: string;
  confidence: number;
  /** 这一项的检查结论（校验通过 / 请核对 / 有疑点 / 没认出）；没有就看把握度 */
  check?: AiToolCheck | null;
  blocked?: string;
  /** 写入模式是「只填空」且当前已有值 → 会被跳过 */
  willSkip?: boolean;
  /** 判断类出参（枚举 / 是否 / 等级）默认不勾 */
  judgement?: boolean;
  /** 出参类型 / 选项，决定行内编辑器 */
  type?: AiParamType;
  enum?: string[];
  /** AI 给出的依据（原文摘录 / 参考资料名）；工作流里按规则算出的值，这里是算法说明 */
  evidence?: string;
  /** 工作流方式：这个值是怎么来的（rule = 按规则算出，不是模型判断的） */
  origin?: 'llm' | 'ocr' | 'rule' | 'input' | 'knowledge';
  /** 明细表写进子表：一行一行列出来，可以挑要哪几行 */
  table?: ConvertedTable;
  /** 明细表是加在已有的行后面（不是换掉） */
  append?: boolean;
}

const props = defineProps<{
  visible: boolean;
  title: string;
  rows: PreviewRow[];
  result: AiToolRunResult | null;
  /** 处理方式：写「平台证照识别」这类说法用 */
  mode?: string;
  applying?: boolean;
}>();

const emit = defineEmits<{
  (e: 'update:visible', v: boolean): void;
  /** keys：要写入的出参；edits：人改过的原始值（key → 新值），由调用方重新换算 */
  (e: 'apply', keys: string[], edits: Record<string, unknown>): void;
  (e: 'discard'): void;
}>();

const checked = ref<Record<string, boolean>>({});
const edits = ref<Record<string, unknown>>({});
const editingKey = ref<string | null>(null);
/** 每个明细表出参里不要的行（工具返回的数组里的下标） */
const dropped = ref<Record<string, number[]>>({});

watch(
  () => [props.visible, props.rows] as const,
  ([visible, rows]) => {
    if (!visible) return;
    const next: Record<string, boolean> = {};
    for (const r of rows) {
      next[r.key] = r.value !== null && r.value !== undefined && !r.blocked && !r.willSkip && !r.judgement && looksRight(r.check, r.confidence);
    }
    checked.value = next;
    edits.value = {};
    editingKey.value = null;
    dropped.value = {};
  },
  { immediate: true },
);

// ---------- 明细表：挑要哪几行 ----------

function rowKept(key: string, index: number): boolean {
  return !(dropped.value[key] ?? []).includes(index);
}

function keptCount(r: PreviewRow): number {
  return (r.table?.rows ?? []).filter((x) => rowKept(r.key, x.index)).length;
}

/** 勾掉 / 勾回一行：不要的行从送回去的数组里拿掉（调用方按剩下的重新换算）；一行都不要就等于不采用这一项 */
function toggleTableRow(r: PreviewRow, index: number, keep: boolean) {
  const cur = dropped.value[r.key] ?? [];
  const next = keep ? cur.filter((i) => i !== index) : [...cur, index];
  dropped.value = { ...dropped.value, [r.key]: next };
  const raw = props.result?.outputs?.[r.key];
  const all = Array.isArray(raw) ? raw : [];
  const rest = Object.fromEntries(Object.entries(edits.value).filter(([k]) => k !== r.key));
  const left = keptCount(r);
  if (!next.length) {
    edits.value = rest;
  } else if (left > 0) {
    edits.value = { ...rest, [r.key]: all.filter((_, i) => !next.includes(i)) };
  } else {
    edits.value = rest;
    checked.value = { ...checked.value, [r.key]: false };
    return;
  }
  // 动过这张表，说明人看过了：剩下的行算要采用
  checked.value = { ...checked.value, [r.key]: selectable(r) };
}

/** 「当前值」那一格：明细表说有几行 */
function currentText(r: PreviewRow): string {
  if (!r.table) return displayValue(r.current);
  const n = Array.isArray(r.current) ? r.current.length : 0;
  return n ? `已有 ${n} 行` : '还没有内容';
}

function tableSummary(r: PreviewRow): string {
  const total = r.table?.rows.length ?? 0;
  const left = keptCount(r);
  const what = r.append ? '加到已有的行后面' : '写入';
  return left === total ? `${total} 行，${what}` : `${total} 行里要 ${left} 行，${what}`;
}

function isEdited(key: string): boolean {
  return key in edits.value;
}

/** 改过的行即使原来「不能写 / 没识别出来」也允许勾（调用方会按新值重新换算） */
function selectable(r: PreviewRow): boolean {
  if (isEdited(r.key)) return !r.willSkip;
  return r.value !== null && r.value !== undefined && !r.blocked && !r.willSkip && r.check?.level !== 'missing';
}

const selectedKeys = computed(() => props.rows.filter((r) => checked.value[r.key]).map((r) => r.key));
const selectableCount = computed(() => props.rows.filter(selectable).length);

function toggleAll(on: boolean) {
  const next: Record<string, boolean> = {};
  for (const r of props.rows) next[r.key] = on && selectable(r);
  checked.value = next;
}

function confidenceType(c: number): 'success' | 'warning' | 'danger' | 'info' {
  if (c >= 0.85) return 'success';
  if (c >= 0.6) return 'warning';
  if (c > 0) return 'danger';
  return 'info';
}

function confidenceText(c: number): string {
  if (c <= 0) return '未识别';
  return `${Math.round(c * 100)}%`;
}

// ---------- 行内编辑 ----------

function startEdit(r: PreviewRow) {
  if (!(r.key in edits.value)) {
    edits.value = { ...edits.value, [r.key]: initialEditValue(r) };
  }
  editingKey.value = r.key;
}

function numberOf(raw: unknown): number | undefined {
  if (typeof raw === 'number') return raw;
  const text = String(raw ?? '');
  const n = Number(text.replace(/[^\d.-]/g, ''));
  return text !== '' && Number.isFinite(n) ? n : undefined;
}

function yesNoOf(raw: unknown): string {
  if (raw === true || raw === 'true') return '是';
  if (raw === false || raw === 'false') return '否';
  return '';
}

function listOf(raw: unknown): string[] {
  return Array.isArray(raw) ? raw.map(String) : String(raw ?? '').split(/[,，、;；\n]+/).filter(Boolean);
}

function initialEditValue(r: PreviewRow): unknown {
  const raw = props.result?.outputs?.[r.key];
  if (r.type === 'number') return numberOf(raw);
  if (r.type === 'boolean') return yesNoOf(raw);
  if (r.type === 'multi_enum') return listOf(raw);
  if (raw === null || raw === undefined) return '';
  return Array.isArray(raw) ? raw.map(String).join('、') : String(raw);
}

const numberEdit = (key: string) => edits.value[key] as number | undefined;
const selectEdit = (key: string) => edits.value[key] as string | string[] | undefined;

function setEdit(key: string, v: unknown) {
  edits.value = { ...edits.value, [key]: v };
  checked.value = { ...checked.value, [key]: true };
}

function revertEdit(key: string) {
  edits.value = Object.fromEntries(Object.entries(edits.value).filter(([k]) => k !== key));
  editingKey.value = null;
  const row = props.rows.find((r) => r.key === key);
  if (row && !selectable(row)) checked.value = { ...checked.value, [key]: false };
}

function editedDisplay(r: PreviewRow): string {
  const v = edits.value[r.key];
  if (r.type === 'boolean') return String(v ?? '');
  return displayValue(v);
}

/** 行内编辑结束后送回给调用方的原始值：布尔用「是 / 否」转回 true / false */
function editsForApply(): Record<string, unknown> {
  const out: Record<string, unknown> = {};
  for (const [key, v] of Object.entries(edits.value)) {
    const row = props.rows.find((r) => r.key === key);
    if (row?.type === 'boolean') out[key] = v === '是';
    else out[key] = v;
  }
  return out;
}

const editorKind = (r: PreviewRow): 'number' | 'select' | 'multi' | 'boolean' | 'textarea' | 'text' => {
  if (r.type === 'number') return 'number';
  if (r.type === 'boolean') return 'boolean';
  if (r.type === 'multi_enum') return 'multi';
  if (r.type === 'enum' && r.enum?.length) return 'select';
  if (r.type === 'long_text') return 'textarea';
  return 'text';
};

function onClose() {
  emit('update:visible', false);
  emit('discard');
}

function apply() {
  emit('apply', selectedKeys.value, editsForApply());
}
</script>

<template>
  <ElDialog
    :model-value="visible"
    :title="title"
    width="760px"
    append-to-body
    destroy-on-close
    class="ai-tool-preview"
    @update:model-value="(v: boolean) => (v ? emit('update:visible', true) : onClose())"
  >
    <div class="ai-tool-preview__meta" v-if="result">
      <span>{{ extName.enabled ? engineName(mode) : `模型 ${result.model}` }}</span>
      <span>·</span>
      <span>{{ (result.duration_ms / 1000).toFixed(1) }} 秒</span>
      <span>·</span>
      <span>消耗 {{ result.points.toFixed(2) }} 点</span>
      <span v-if="result.notes" class="ai-tool-preview__notes">· {{ result.notes }}</span>
    </div>

    <ul v-if="result?.warnings?.length" class="ai-tool-preview__warnings">
      <li v-for="(w, i) in result.warnings" :key="i">{{ w }}</li>
    </ul>

    <table class="ai-tool-preview__table">
      <thead>
        <tr>
          <th style="width: 36px">
            <ElCheckbox
              :model-value="selectedKeys.length > 0 && selectedKeys.length === selectableCount"
              :indeterminate="selectedKeys.length > 0 && selectedKeys.length < selectableCount"
              @change="(v: unknown) => toggleAll(Boolean(v))"
            />
          </th>
          <th style="width: 150px">字段</th>
          <th style="width: 150px">当前值</th>
          <th>AI 识别结果</th>
          <th :style="{ width: rows.some((r) => r.check) ? '132px' : '80px' }">{{ rows.some((r) => r.check) ? '检查' : '把握' }}</th>
          <th style="width: 56px"></th>
        </tr>
      </thead>
      <tbody v-for="row in rows" :key="row.key">
        <tr :class="{ 'is-blocked': !selectable(row), 'is-edited': isEdited(row.key) && !row.table, 'has-detail': Boolean(row.table?.rows.length) }">
          <td>
            <ElCheckbox v-model="checked[row.key]" :disabled="!selectable(row)" :aria-label="`采用「${row.label}」`" />
          </td>
          <td class="ai-tool-preview__label">
            {{ row.label }}
            <ElTag v-if="row.judgement" size="small" type="warning" effect="plain" class="ml-4px">需确认</ElTag>
          </td>
          <td class="ai-tool-preview__current">{{ currentText(row) }}</td>
          <td class="ai-tool-preview__value">
            <template v-if="row.table">
              <span>{{ tableSummary(row) }}</span>
              <ElTooltip v-if="row.willSkip" content="明细表里已经有内容，绑定设置为「只填空值」" placement="top">
                <ElTag size="small" type="info" effect="plain" class="ml-4px">已有内容，跳过</ElTag>
              </ElTooltip>
            </template>
            <template v-else-if="editingKey === row.key">
              <ElInputNumber
                v-if="editorKind(row) === 'number'"
                :model-value="numberEdit(row.key)"
                size="small"
                controls-position="right"
                class="w-full"
                @update:model-value="(v: number | undefined) => setEdit(row.key, v)"
              />
              <ElSelect
                v-else-if="editorKind(row) === 'boolean'"
                :model-value="selectEdit(row.key)"
                size="small"
                class="w-full"
                @update:model-value="(v: unknown) => setEdit(row.key, v)"
              >
                <ElOption label="是" value="是" />
                <ElOption label="否" value="否" />
              </ElSelect>
              <ElSelect
                v-else-if="editorKind(row) === 'select'"
                :model-value="selectEdit(row.key)"
                size="small"
                class="w-full"
                filterable
                allow-create
                default-first-option
                @update:model-value="(v: unknown) => setEdit(row.key, v)"
              >
                <ElOption v-for="o in row.enum ?? []" :key="o" :label="o" :value="o" />
              </ElSelect>
              <ElSelect
                v-else-if="editorKind(row) === 'multi'"
                :model-value="selectEdit(row.key)"
                size="small"
                class="w-full"
                multiple
                filterable
                allow-create
                default-first-option
                @update:model-value="(v: unknown) => setEdit(row.key, v)"
              >
                <ElOption v-for="o in row.enum ?? []" :key="o" :label="o" :value="o" />
              </ElSelect>
              <ElInput
                v-else
                :model-value="String(edits[row.key] ?? '')"
                size="small"
                :type="editorKind(row) === 'textarea' ? 'textarea' : 'text'"
                :autosize="editorKind(row) === 'textarea' ? { minRows: 2, maxRows: 6 } : undefined"
                @update:model-value="(v: string) => setEdit(row.key, v)"
                @keydown.enter.prevent="editingKey = null"
              />
            </template>
            <template v-else>
              <span v-if="isEdited(row.key)" class="is-edited-value">{{ editedDisplay(row) }}</span>
              <span v-else :class="{ 'is-empty': row.value === null || row.value === undefined }">{{ row.display }}</span>
              <ElTag v-if="isEdited(row.key)" size="small" type="primary" effect="plain" class="ml-4px">已修改</ElTag>
              <template v-else>
                <ElTooltip v-if="row.blocked" :content="row.blocked" placement="top">
                  <ElTag size="small" type="info" effect="plain" class="ml-4px">不能自动写入</ElTag>
                </ElTooltip>
                <ElTooltip v-else-if="row.willSkip" content="该字段已有值，绑定设置为「只填空值」" placement="top">
                  <ElTag size="small" type="info" effect="plain" class="ml-4px">已有值，跳过</ElTag>
                </ElTooltip>
              </template>
            </template>
            <div v-if="row.evidence" class="ai-tool-preview__evidence">{{ row.origin === 'rule' ? '按规则算出' : '依据' }}：{{ row.evidence }}</div>
          </td>
          <td>
            <ElTag v-if="row.check" size="small" :type="checkTone(row.check)" effect="light" class="ai-tool-preview__check">{{ checkText(row.check) }}</ElTag>
            <ElTag v-else size="small" :type="confidenceType(row.confidence)" effect="light">{{ confidenceText(row.confidence) }}</ElTag>
          </td>
          <td class="ai-tool-preview__ops">
            <template v-if="!row.willSkip && !row.table">
              <ElButton v-if="editingKey === row.key" text size="small" type="primary" @click="editingKey = null">完成</ElButton>
              <template v-else>
                <ElButton text size="small" @click="startEdit(row)">改</ElButton>
                <ElButton v-if="isEdited(row.key)" text size="small" @click="revertEdit(row.key)">还原</ElButton>
              </template>
            </template>
          </td>
        </tr>
        <!-- 明细表：一行一行列出来，不要的行勾掉 -->
        <tr v-if="row.table?.rows.length" class="ai-tool-preview__detail">
          <td></td>
          <td colspan="5">
            <div
              v-for="(item, n) in row.table.rows"
              :key="item.index"
              class="ai-tool-preview__item"
              :class="{ 'is-dropped': !rowKept(row.key, item.index) }"
            >
              <ElCheckbox
                :model-value="rowKept(row.key, item.index)"
                :disabled="row.willSkip"
                :aria-label="`要第 ${n + 1} 行`"
                @change="(v: unknown) => toggleTableRow(row, item.index, Boolean(v))"
              />
              <dl class="ai-tool-preview__cells">
                <template v-for="(cell, c) in item.cells" :key="c">
                  <template v-if="cell.text && cell.text !== '—'">
                    <dt>{{ row.table.columns[c]?.label }}</dt>
                    <dd>
                      {{ cell.text }}
                      <ElTooltip v-if="cell.blocked" :content="`${cell.blocked}，这一格留空，写入后请手动选`" placement="top">
                        <ElTag size="small" type="info" effect="plain" class="ml-4px">这一格不填</ElTag>
                      </ElTooltip>
                    </dd>
                  </template>
                </template>
              </dl>
            </div>
            <p class="ai-tool-preview__detail-hint">不要的行把前面的勾去掉；文字写入后可以在表单里直接改。</p>
          </td>
        </tr>
      </tbody>
    </table>

    <div v-if="result?.sources?.length" class="ai-tool-preview__sources">
      参考了企业资料：{{ result.sources.map((s) => s.name).join('、') }}
    </div>

    <template #footer>
      <div class="ai-tool-preview__footer">
        <span class="ai-tool-preview__hint">AI 结果仅供参考，写入前请核对；可以点「改」直接订正，写入后仍可手动修改。</span>
        <div>
          <ElButton @click="onClose">放弃</ElButton>
          <ElButton type="primary" :disabled="!selectedKeys.length" :loading="applying" @click="apply">
            采用选中的 {{ selectedKeys.length }} 项
          </ElButton>
        </div>
      </div>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.ai-tool-preview__check {
  height: auto;
  min-height: 20px;
  line-height: 1.5;
  white-space: normal;
}

.ai-tool-preview__meta {
  display: flex;
  flex-wrap: wrap;
  gap: 6px;
  margin-bottom: 8px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.ai-tool-preview__notes {
  color: var(--el-color-warning);
}

.ai-tool-preview__warnings {
  margin: 0 0 10px;
  padding: 8px 12px 8px 26px;
  font-size: 12px;
  line-height: 1.7;
  color: var(--el-color-warning-dark-2);
  background: var(--el-color-warning-light-9);
  border-radius: 6px;
}

.ai-tool-preview__table {
  width: 100%;
  font-size: 13px;
  border-collapse: collapse;

  th,
  td {
    padding: 8px 10px;
    text-align: left;
    vertical-align: top;
    border-bottom: 1px solid var(--el-border-color-lighter);
  }

  th {
    font-weight: 500;
    color: var(--el-text-color-secondary);
    background: var(--el-fill-color-lighter);
  }

  tr.is-blocked td {
    color: var(--el-text-color-placeholder);
  }

  tr.is-edited td {
    color: var(--el-text-color-primary);
  }

  /* 下面跟着明细的那一行不画底线，和明细连成一块 */
  tr.has-detail td {
    border-bottom: 0;
  }

  tr.ai-tool-preview__detail td {
    padding-top: 0;
  }
}

.ai-tool-preview__item {
  display: flex;
  gap: 10px;
  align-items: flex-start;
  padding: 10px 12px;
  margin-bottom: 8px;
  background: var(--el-fill-color-lighter);
  border-radius: 6px;

  &.is-dropped .ai-tool-preview__cells {
    color: var(--el-text-color-placeholder);
    text-decoration: line-through;
  }

  :deep(.el-checkbox) {
    height: 22px;
  }
}

.ai-tool-preview__cells {
  display: grid;
  flex: 1;
  grid-template-columns: 76px minmax(0, 1fr);
  gap: 4px 10px;
  min-width: 0;
  margin: 0;
  line-height: 22px;

  dt {
    color: var(--el-text-color-secondary);
  }

  dd {
    max-height: 132px;
    margin: 0;
    overflow-y: auto;
    word-break: break-all;
    white-space: pre-wrap;
  }
}

.ai-tool-preview__detail-hint {
  margin: 0 0 4px;
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}

.ai-tool-preview__label {
  font-weight: 500;
}

.ai-tool-preview__current {
  color: var(--el-text-color-secondary);
  word-break: break-all;
}

.ai-tool-preview__value {
  word-break: break-all;
  white-space: pre-wrap;

  .is-empty {
    color: var(--el-text-color-placeholder);
  }

  .is-edited-value {
    color: var(--el-color-primary);
  }
}

.ai-tool-preview__evidence {
  margin-top: 3px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.ai-tool-preview__ops {
  white-space: nowrap;
}

.ai-tool-preview__sources {
  margin-top: 10px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.ai-tool-preview__footer {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
}

.ai-tool-preview__hint {
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}
</style>
