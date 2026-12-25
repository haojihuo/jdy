<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import { ElAlert, ElButton, ElCheckbox, ElDialog, ElIcon, ElMessage, ElRadio, ElRadioGroup, ElTag, ElUpload } from 'element-plus';
import { Download, UploadFilled } from '@element-plus/icons-vue';
import type { UploadFile } from 'element-plus';
import type { SurveyBrief, SurveyImportInput, SurveyImportIssue, SurveyImportMode, SurveyImportPreview } from '@/service/api/survey';
import { commitSurveyImport, downloadSurveyImportTemplate, previewSurveyImport, surveyErrorInfo } from '@/service/api/survey';
import { downloadWorkbook, safeFileBase } from '@/views/cube/system-manage/pages/data-manage/jdy2-io/xlsx-utils';
import type { ParsedImport } from './import-parse';

/**
 * 从 Excel 导入题目。文件只在浏览器里读，对错由服务器查；有一处错误就整份不导入，导入后只进草稿。
 * 不传 survey = 新建一份问卷；传了 = 导入到这份问卷。
 */
const props = defineProps<{ modelValue: boolean; survey?: SurveyBrief }>();
const emit = defineEmits<{ (e: 'update:modelValue', v: boolean): void; (e: 'imported', id: number): void }>();

interface ReadResult {
  ok: boolean;
  data?: ParsedImport;
  message?: string;
}

const PARSE_TIMEOUT = 20_000;

const fileName = ref('');
const parsed = ref<ParsedImport | null>(null);
const preview = ref<SurveyImportPreview | null>(null);
const mode = ref<SurveyImportMode>('new');
const unsupported = ref<Record<string, 'textarea' | 'skip'>>({});
const renamesOk = ref(false);
const replaceOk = ref(false);
const busy = ref<'' | 'read' | 'check' | 'save'>('');
const failed = ref('');
let token = '';
/** 每次换文件、重新检查都加一；晚到的旧结果对不上就丢掉 */
let seq = 0;
let cancelRead: (() => void) | null = null;

const hasResponses = computed(() => (props.survey?.response_count ?? 0) > 0);
const MODES: { value: SurveyImportMode; label: string; desc: string }[] = [
  { value: 'append', label: '加到末尾', desc: '原来的题不动' },
  { value: 'update', label: '按原题更新', desc: '用「导出题目」的文件改完再导回来。认得的题更新，新题加到末尾，文件里没有的题不动' },
  { value: 'replace', label: '整份覆盖', desc: '原来的题全部换掉' },
];
function modeState(m: SurveyImportMode) {
  const s = preview.value?.allowed_modes[m];
  if (s) return s;
  return m === 'replace' && hasResponses.value ? { ok: false, reason: '已有答卷，不能整份覆盖。可以先复制一份问卷再改' } : { ok: true, reason: '' };
}

function reset() {
  seq += 1;
  cancelRead?.();
  fileName.value = '';
  parsed.value = null;
  preview.value = null;
  unsupported.value = {};
  renamesOk.value = false;
  replaceOk.value = false;
  busy.value = '';
  failed.value = '';
}
watch(
  () => props.modelValue,
  (v) => {
    reset();
    if (v) mode.value = props.survey ? 'append' : 'new';
  },
);
onBeforeUnmount(() => cancelRead?.());

/** 在 Worker 里读文件，超时就停掉 */
function read(buf: ArrayBuffer): Promise<ReadResult> {
  return new Promise((resolve) => {
    const w = new Worker(new URL('./import-parse.worker.ts', import.meta.url), { type: 'module' });
    let timer: ReturnType<typeof setTimeout>;
    const done = (r: ReadResult) => {
      clearTimeout(timer);
      w.terminate();
      cancelRead = null;
      resolve(r);
    };
    timer = setTimeout(() => done({ ok: false, message: '文件太复杂，读了 20 秒还没读完。请把内容复制到新下载的模板里再传' }), PARSE_TIMEOUT);
    cancelRead = () => done({ ok: false });
    w.onmessage = (e: MessageEvent<ReadResult>) => done(e.data);
    w.onerror = () => done({ ok: false, message: '文件读不了，请用下载的模板填写' });
    w.postMessage(buf, [buf]);
  });
}

async function onFile(f: UploadFile) {
  if (!f.raw) return;
  reset();
  const mine = seq;
  if (!/\.xlsx$/i.test(f.name)) {
    failed.value = '只认 .xlsx 文件，请另存为 .xlsx 再传';
    return;
  }
  if (f.raw.size > 2 * 1024 * 1024) {
    failed.value = '文件不能超过 2MB';
    return;
  }
  busy.value = 'read';
  fileName.value = f.name;
  const buf = await f.raw.arrayBuffer();
  if (mine !== seq) return;
  const r = await read(buf);
  if (mine !== seq) return;
  busy.value = '';
  if (!r.ok || !r.data) {
    failed.value = r.message || '文件读不了';
    return;
  }
  parsed.value = r.data;
  await check();
}

function input(file: ParsedImport): SurveyImportInput {
  return {
    mode: mode.value,
    survey_id: props.survey?.id,
    file_name: fileName.value,
    questions: file.questions,
    info: file.info,
    unsupported: unsupported.value,
  };
}

async function check() {
  if (!parsed.value) return;
  seq += 1;
  const mine = seq;
  busy.value = 'check';
  failed.value = '';
  renamesOk.value = false;
  replaceOk.value = false;
  // 内容或方式变了就是另一次导入，换一个编号；同一次里连点几下编号不变，服务器只导一遍
  token = Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('');
  try {
    const p = await previewSurveyImport(input(parsed.value));
    if (mine === seq) preview.value = p;
  } catch (e) {
    const err = await surveyErrorInfo(e, '检查失败');
    if (mine === seq) {
      preview.value = null;
      failed.value = err.message;
    }
  } finally {
    if (mine === seq) busy.value = '';
  }
}

function choose(issue: SurveyImportIssue, how: 'textarea' | 'skip') {
  unsupported.value = { ...unsupported.value, [issue.row]: how };
  void check();
}

const canCommit = computed(() => {
  const p = preview.value;
  return Boolean(p?.ok && !busy.value && modeState(mode.value).ok && (!p.renames.length || renamesOk.value) && (mode.value !== 'replace' || replaceOk.value));
});

async function commit() {
  if (!canCommit.value || !preview.value || !parsed.value) return;
  busy.value = 'save';
  failed.value = '';
  try {
    const r = await commitSurveyImport({
      ...input(parsed.value),
      client_token: token,
      base_rev: preview.value.rev ?? undefined,
      accept_renames: renamesOk.value,
    });
    ElMessage.success(`已导入 ${r.count} 题，现在是草稿`);
    emit('update:modelValue', false);
    emit('imported', r.survey_id);
  } catch (e) {
    const err = await surveyErrorInfo(e, '导入失败');
    busy.value = '';
    if (err.code === 'SURVEY_IMPORT_INVALID' && err.data) preview.value = { ...preview.value, ...err.data };
    if (err.code === 'SURVEY_EDIT_CONFLICT') await check();
    failed.value = err.message;
  } finally {
    busy.value = '';
  }
}

async function template(sample: boolean) {
  try {
    await downloadSurveyImportTemplate(sample);
  } catch (e) {
    ElMessage.error((await surveyErrorInfo(e, '下载失败')).message);
  }
}

/** 原表加一列「错误原因」，改完可以直接再传（多出来的这一列会被忽略） */
async function downloadErrors() {
  if (!parsed.value || !preview.value) return;
  const by = new Map<number, string[]>();
  preview.value.errors.forEach((x) => by.set(x.row, [...(by.get(x.row) ?? []), `「${x.column}」${x.message}`]));
  const { headers, rows } = parsed.value.questions;
  const known = new Set(rows.map((r) => r.row_no));
  const general = [...by].filter(([row]) => !known.has(row)).flatMap(([, m]) => m);
  await downloadWorkbook(`${safeFileBase(fileName.value.replace(/\.xlsx$/i, ''))}_错误.xlsx`, [
    { name: '题目', rows: [[...headers, '错误原因'], ...rows.map((r) => [...r.cells, (by.get(r.row_no) ?? []).join('\n')])], widths: [...headers.map(() => 16), 60] },
    { name: '问卷信息', rows: [['项目', '内容'], ...parsed.value.info.filter(([k]) => k !== '项目')], widths: [16, 60] },
    { name: '其它错误', rows: [['说明'], ...general.map((m) => [m])], widths: [80] },
  ]);
}

const where = (x: SurveyImportIssue) => (x.row >= 2 ? `第 ${x.row} 行「${x.column}」` : x.column ? `「${x.column}」` : '');
</script>

<template>
  <ElDialog
    :model-value="modelValue"
    :title="survey ? '从 Excel 导入题目' : '从 Excel 新建问卷'"
    width="min(1080px, 94vw)"
    top="6vh"
    append-to-body
    destroy-on-close
    :close-on-click-modal="false"
    :close-on-press-escape="busy !== 'save'"
    :show-close="busy !== 'save'"
    @update:model-value="emit('update:modelValue', $event)"
  >
    <div class="im">
      <div class="im__tpl">
        <span>第一次用？先下载模板，按里面的「填写说明」填：</span>
        <ElButton link type="primary" :icon="Download" @click="template(false)">空白模板</ElButton>
        <ElButton link type="primary" :icon="Download" @click="template(true)">带示例的模板</ElButton>
      </div>

      <ElRadioGroup v-if="survey" v-model="mode" :disabled="Boolean(busy)" class="im__modes" @change="check">
        <div v-for="m in MODES" :key="m.value" class="im__mode">
          <ElRadio :value="m.value" :disabled="!modeState(m.value).ok">{{ m.label }}</ElRadio>
          <span class="im__desc">{{ modeState(m.value).reason || m.desc }}</span>
        </div>
      </ElRadioGroup>

      <ElUpload
        drag
        :auto-upload="false"
        :show-file-list="false"
        accept=".xlsx"
        :disabled="Boolean(busy)"
        :on-change="onFile"
        class="im__drop"
        :class="{ 'is-small': fileName }"
      >
        <ElIcon v-if="!fileName" :size="34" class="im__up"><UploadFilled /></ElIcon>
        <div v-if="fileName">{{ fileName }}<em class="ml-8px">换一个文件</em></div>
        <div v-else>把文件拖到这里，或<em>点击选择</em></div>
        <div v-if="!fileName" class="im__desc">.xlsx，最大 2MB，最多 200 题</div>
      </ElUpload>

      <ElAlert v-if="failed" type="error" :closable="false" show-icon :title="failed" />
      <div v-if="busy === 'read' || busy === 'check'" class="im__desc">{{ busy === 'read' ? '正在读文件…' : '正在检查…' }}</div>

      <template v-if="preview && parsed">
        <div class="im__sum">
          <ElTag type="info">共 {{ preview.counts.total }} 题</ElTag>
          <ElTag v-if="preview.counts.error" type="danger">{{ preview.counts.error }} 处错误</ElTag>
          <ElTag v-else type="success">没有错误，可以导入</ElTag>
          <ElTag v-if="preview.counts.warning" type="warning">{{ preview.counts.warning }} 处提醒</ElTag>
          <span v-if="preview.counts.error" class="im__desc">有错误就整份不导入。改好文件再传一次。</span>
          <span class="flex-1" />
          <ElButton v-if="preview.counts.error" size="small" :icon="Download" @click="downloadErrors">下载错误报告</ElButton>
        </div>

        <div class="im__cols" :class="{ 'is-one': !preview.errors.length && !preview.warnings.length && !parsed.formulas }">
          <ol class="im__list">
            <li v-for="q in preview.questions" :key="q.row_no" class="im__q" :class="`is-${q.status}`">
              <div class="im__title">
                <b v-if="q.number">{{ q.number }}.</b>
                <span>{{ q.title || '（没有题目）' }}</span>
                <i v-if="q.required">*</i>
                <ElTag size="small" effect="plain" :type="q.type ? 'info' : 'danger'">{{ q.type_label || '没有题型' }}</ElTag>
                <ElTag v-if="mode === 'update'" size="small" effect="plain" :type="q.matched ? 'primary' : 'success'">{{ q.matched ? '更新原题' : '新题' }}</ElTag>
              </div>
              <div v-if="q.rows.length" class="im__opts">行：{{ q.rows.join(' ／ ') }}</div>
              <div v-if="q.options.length" class="im__opts">{{ q.options.join(' ／ ') }}</div>
              <div v-if="q.show_text" class="im__opts">显示条件：{{ q.show_text }}</div>
              <div v-for="(j, i) in q.jumps_text" :key="i" class="im__opts">跳题：{{ j }}</div>
            </li>
          </ol>
          <div v-if="preview.errors.length || preview.warnings.length || parsed.formulas" class="im__issues">
            <div v-for="(x, i) in preview.errors" :key="`e${i}`" class="im__issue is-error">
              <b>{{ where(x) }}</b>
              {{ x.message }}
              <div v-if="x.actions?.length" class="mt-4px">
                <ElButton size="small" :disabled="Boolean(busy)" @click="choose(x, 'textarea')">改成多行文本</ElButton>
                <ElButton size="small" :disabled="Boolean(busy)" @click="choose(x, 'skip')">跳过这一题</ElButton>
              </div>
            </div>
            <div v-for="(x, i) in preview.warnings" :key="`w${i}`" class="im__issue is-warning">
              <b>{{ where(x) }}</b>
              {{ x.message }}
            </div>
            <div v-if="parsed.formulas" class="im__issue is-warning">有 {{ parsed.formulas }} 个格子是公式，按现在显示的值读取。</div>
          </div>
        </div>

        <div v-if="preview.renames.length" class="im__confirm">
          <div>已有答卷，这次改了这些选项的文字。改名后，新旧答卷会合在一起统计；旧答卷的详情和导出仍显示填写时的文字。如果意思变了，请改成新加选项。</div>
          <div v-for="(r, i) in preview.renames" :key="i" class="im__opts">第 {{ r.row }} 行「{{ r.title }}」：{{ r.from }} → {{ r.to }}</div>
          <ElCheckbox v-model="renamesOk">意思没变，只是改文字</ElCheckbox>
        </div>
        <div v-if="mode === 'replace' && preview.ok" class="im__confirm">
          <ElCheckbox v-model="replaceOk">确认用文件里的题换掉现在的全部题目（导入后可以撤销）</ElCheckbox>
        </div>
      </template>
    </div>
    <template #footer>
      <span class="im__desc mr-12px">导入后是草稿，发布后才对外生效。</span>
      <ElButton :disabled="busy === 'save'" @click="emit('update:modelValue', false)">取消</ElButton>
      <ElButton type="primary" :disabled="!canCommit" :loading="busy === 'save'" @click="commit">
        {{ preview?.ok ? `确认导入 ${preview.counts.total} 题` : '确认导入' }}
      </ElButton>
    </template>
  </ElDialog>
</template>

<style scoped lang="scss">
.im {
  display: flex;
  flex-direction: column;
  gap: 12px;
}
.im__tpl,
.im__sum,
.im__mode {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 8px;
}
.im__modes {
  display: flex;
  flex-direction: column;
  align-items: flex-start;

  :deep(.el-radio) {
    margin-right: 0;
  }
}
.im__desc {
  font-size: 12.5px;
  color: var(--el-text-color-secondary);
}
.im__up {
  color: var(--el-text-color-placeholder);
}
.im__drop {
  :deep(.el-upload-dragger) {
    padding: 18px;
  }
  &.is-small :deep(.el-upload-dragger) {
    padding: 8px 12px;
  }
  em {
    color: var(--el-color-primary);
    font-style: normal;
  }
}
.im__cols {
  display: grid;
  grid-template-columns: minmax(0, 1fr) minmax(0, 1fr);
  gap: 12px;

  &.is-one {
    grid-template-columns: minmax(0, 1fr);
  }
  @media (max-width: 760px) {
    grid-template-columns: minmax(0, 1fr);
  }
}
.im__list,
.im__issues {
  max-height: 42vh;
  margin: 0;
  padding: 0;
  overflow: auto;
  list-style: none;
}
.im__q,
.im__issue {
  margin-bottom: 8px;
  padding: 8px 10px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  font-size: 13px;
  line-height: 1.6;
  word-break: break-word;

  &.is-error {
    border-color: var(--el-color-danger-light-5);
    background: var(--el-color-danger-light-9);
  }
  &.is-warning {
    border-color: var(--el-color-warning-light-5);
    background: var(--el-color-warning-light-9);
  }
}
.im__title {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 6px;

  i {
    color: var(--el-color-danger);
  }
}
.im__opts {
  font-size: 12.5px;
  color: var(--el-text-color-secondary);
}
.im__confirm {
  padding: 10px 12px;
  border-radius: 8px;
  background: var(--el-color-warning-light-9);
  font-size: 13px;
  line-height: 1.6;
}
</style>
