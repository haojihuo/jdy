<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import {
  ElButton,
  ElDrawer,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElIcon,
  ElInput,
  ElLoading,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElSelect,
  ElTag,
  ElTooltip,
} from 'element-plus';
import { Delete, Document, Download, Edit, Loading, Plus, Refresh, View } from '@element-plus/icons-vue';
import { useRouter } from 'vue-router';
import {
  type AiInsightReport,
  createInsightReport,
  deleteInsightReport,
  downloadInsightReport,
  fetchInsightReport,
  fetchInsightReportDocx,
  fetchInsightReports,
  regenerateInsightReport,
} from '@/service/api/ai-insight';
import { createWebOfficeDocument, fetchWebOfficeConfig } from '@/service/api/weboffice';

/**
 * 报告管理：AI 系统设置右上角那个抽屉。
 *
 * 一张报告 = 一段「报告要求」提示词 + 一次 Agent 跑数 + 一份 Word。
 * 列表轮询 queued / running 的状态；点开看结构化预览；下载走带 token 的 blob。
 */
interface SystemOption {
  system_app_id: number;
  name: string;
}

const props = defineProps<{ canWrite: boolean }>();

const visible = ref(false);
const loading = ref(false);
const systems = ref<SystemOption[]>([]);
const reports = ref<AiInsightReport[]>([]);
const filterSystem = ref<number | null>(null);

const creating = ref(false);
const submitting = ref(false);
const form = ref<{ system_app_id: number | null; title: string; prompt: string }>({
  system_app_id: null,
  title: '',
  prompt: '',
});

const preview = ref<AiInsightReport | null>(null);
const previewLoading = ref(false);

let pollTimer: ReturnType<typeof setTimeout> | null = null;

const systemName = computed(() =>
  Object.fromEntries(systems.value.map((s) => [s.system_app_id, s.name])),
);

const visibleReports = computed(() =>
  filterSystem.value
    ? reports.value.filter((r) => r.system_app_id === filterSystem.value)
    : reports.value,
);

const hasPending = computed(() =>
  reports.value.some((r) => r.status === 'queued' || r.status === 'running'),
);

const PROMPT_EXAMPLES = [
  '生成本周生产日报汇总：各产线产量、合格率、与上周对比，指出异常并给建议。',
  '本月销售分析报告：按客户、按产品的订单金额与数量，TOP5 客户，环比上月，附风险提示。',
  '库存周报：当前各物料库存与安全库存对比，低于安全库存的清单，近 30 天出入库趋势。',
];

function statusTag(status: AiInsightReport['status']): {
  type: 'info' | 'warning' | 'success' | 'danger';
  text: string;
} {
  switch (status) {
    case 'queued':
      return { type: 'info', text: '排队中' };
    case 'running':
      return { type: 'warning', text: '生成中' };
    case 'done':
      return { type: 'success', text: '已完成' };
    default:
      return { type: 'danger', text: '失败' };
  }
}

function fmtTime(s: string | null) {
  if (!s) return '—';
  return s.replace('T', ' ').slice(0, 16);
}

async function load() {
  loading.value = true;
  try {
    reports.value = await fetchInsightReports();
  } catch (e: any) {
    ElMessage.error(e?.response?.data?.message || e?.message || '加载报告列表失败');
  } finally {
    loading.value = false;
  }
  schedulePoll();
}

function schedulePoll() {
  stopPoll();
  if (!visible.value || !hasPending.value) return;
  pollTimer = setTimeout(async () => {
    const pending = reports.value.filter((r) => r.status === 'queued' || r.status === 'running');
    await Promise.all(
      pending.map(async (r) => {
        try {
          const fresh = await fetchInsightReport(r.id);
          const idx = reports.value.findIndex((x) => x.id === r.id);
          if (idx >= 0)
            reports.value[idx] = {
              ...reports.value[idx],
              ...fresh,
              structure: undefined,
              markdown: undefined,
            };
          if (fresh.status === 'done' && r.status !== 'done')
            ElMessage.success(`报告「${fresh.title}」已生成`);
          if (fresh.status === 'failed' && r.status !== 'failed')
            ElMessage.warning(`报告「${fresh.title}」生成失败`);
        } catch {
          // 单条拉失败不影响其它
        }
      }),
    );
    schedulePoll();
  }, 4000);
}

function stopPoll() {
  if (pollTimer) {
    clearTimeout(pollTimer);
    pollTimer = null;
  }
}

function open(systemList: SystemOption[]) {
  systems.value = systemList;
  visible.value = true;
  if (systemList.length === 1) form.value.system_app_id = systemList[0].system_app_id;
  load();
  probeWebOffice();
}

function startCreate() {
  creating.value = true;
  if (!form.value.system_app_id && systems.value.length)
    form.value.system_app_id = systems.value[0].system_app_id;
}

async function submit() {
  if (!form.value.system_app_id) {
    ElMessage.warning('请选择系统');
    return;
  }
  if (form.value.prompt.trim().length < 4) {
    ElMessage.warning('写清楚报告要求（至少 4 个字）');
    return;
  }
  submitting.value = true;
  try {
    const report = await createInsightReport({
      system_app_id: form.value.system_app_id,
      prompt: form.value.prompt.trim(),
      title: form.value.title.trim() || undefined,
    });
    reports.value.unshift(report);
    creating.value = false;
    form.value.title = '';
    form.value.prompt = '';
    ElMessage.success('已提交，生成大约需要 1~3 分钟');
    schedulePoll();
  } catch (e: any) {
    ElMessage.error(e?.response?.data?.message || e?.message || '提交失败');
  } finally {
    submitting.value = false;
  }
}

const DOWNLOADER_KEY = 'ai-insight:report-downloader';
const downloading = ref<number | null>(null);

/**
 * 下载前先问「报告下载人」：封皮底部会印上下载人 / 公司名称 / 下载时间，
 * 所以每次下载服务端都重新生成一份 Word，转圈几秒是正常的。
 */
async function download(report: AiInsightReport) {
  if (downloading.value !== null) return;
  let downloader = '';
  try {
    const { value } = await ElMessageBox.prompt(
      '封皮将印上「报告下载人 / 公司名称 / 下载时间」，请填写报告下载人姓名。',
      `下载「${report.title}」`,
      {
        inputValue: localStorage.getItem(DOWNLOADER_KEY) || '',
        inputPlaceholder: '例如：张三',
        inputValidator: (v: string) => {
          const s = (v || '').trim();
          if (!s) return '请填写报告下载人';
          if (s.length > 50) return '最多 50 个字';
          return true;
        },
        confirmButtonText: '生成并下载',
        cancelButtonText: '取消',
      },
    );
    downloader = value.trim();
  } catch {
    return;
  }
  localStorage.setItem(DOWNLOADER_KEY, downloader);

  downloading.value = report.id;
  const mask = ElLoading.service({
    lock: true,
    text: '正在为您生成报告，请稍候…',
    background: 'rgba(255, 255, 255, 0.72)',
  });
  const startedAt = Date.now();
  try {
    await downloadInsightReport(report, downloader);
    // 至少转 1.5 秒，避免一闪而过让人以为没反应
    const rest = 1500 - (Date.now() - startedAt);
    if (rest > 0) await new Promise((r) => setTimeout(r, rest));
    ElMessage.success('报告已下载');
  } catch (e: any) {
    let message = e?.response?.data?.message || e?.message || '下载失败';
    if (e?.response?.data instanceof Blob) {
      try {
        message = JSON.parse(await e.response.data.text())?.message || message;
      } catch {
        // 不是 JSON 就用默认文案
      }
    }
    ElMessage.error(message);
  } finally {
    mask.close();
    downloading.value = null;
  }
}

// ---------- WPS WebOffice 在线查看 / 编辑 ----------

const router = useRouter();
const webofficeEnabled = ref<boolean | null>(null);
const opening = ref<number | null>(null);

async function probeWebOffice() {
  if (webofficeEnabled.value !== null) return;
  try {
    webofficeEnabled.value = (await fetchWebOfficeConfig()).enabled;
  } catch {
    webofficeEnabled.value = false;
  }
}

/**
 * 按当前版式重新渲染一份 Word（不填下载人），登记到 weboffice-service（同一份报告同一个 key：
 * 源文件没变就复用同一份在线文档，变了就叠成新版本），然后新页签打开 /weboffice?file=… 用 WPS 在线编辑。
 * 在线改动存在 weboffice-service 的版本里，不回写报告本身；「下载 Word」仍是按下载人重新生成的那份。
 */
async function openOnline(report: AiInsightReport) {
  if (opening.value !== null) return;
  opening.value = report.id;
  try {
    const { blob, filename, fingerprint } = await fetchInsightReportDocx(report, undefined, true);
    const doc = await createWebOfficeDocument({
      file: blob,
      name: filename,
      key: `ai-report:${report.id}`,
      // 内容或版式变了（重新生成 / 封皮改版）→ 在线文档叠新版本；没变 → 复用，在线改过的内容还在
      sourceRev: fingerprint,
      // 页脚右下角的「二维码 + 扫码查看详情」谁都不能改：每次在线保存，服务端都把这版的页脚套回去
      lockFooter: true,
      editable: props.canWrite,
    });
    // 用 path 而不是 name：路由名类型来自构建时生成的 elegant 声明，这里不依赖它
    const href = router.resolve({
      path: '/weboffice',
      query: { file: doc.file_id, edit: props.canWrite ? '1' : '0' },
    }).href;
    window.open(href, '_blank', 'noopener');
  } catch (e: any) {
    let message = e?.response?.data?.message || e?.message || '打开失败';
    if (e?.response?.data instanceof Blob) {
      try {
        message = JSON.parse(await e.response.data.text())?.message || message;
      } catch {
        // 不是 JSON 就用默认文案
      }
    }
    ElMessage.error(message);
  } finally {
    opening.value = null;
  }
}

async function regenerate(report: AiInsightReport) {
  try {
    const fresh = await regenerateInsightReport(report.id);
    const idx = reports.value.findIndex((x) => x.id === report.id);
    if (idx >= 0) reports.value[idx] = fresh;
    ElMessage.success('已重新排队');
    schedulePoll();
  } catch (e: any) {
    ElMessage.error(e?.response?.data?.message || e?.message || '操作失败');
  }
}

async function remove(report: AiInsightReport) {
  try {
    await ElMessageBox.confirm(`删除报告「${report.title}」？Word 文件会一并删除。`, '删除报告', {
      type: 'warning',
      confirmButtonText: '删除',
      cancelButtonText: '取消',
    });
  } catch {
    return;
  }
  try {
    await deleteInsightReport(report.id);
    reports.value = reports.value.filter((x) => x.id !== report.id);
    if (preview.value?.id === report.id) preview.value = null;
  } catch (e: any) {
    ElMessage.error(e?.response?.data?.message || e?.message || '删除失败');
  }
}

async function showPreview(report: AiInsightReport) {
  previewLoading.value = true;
  preview.value = report;
  try {
    preview.value = await fetchInsightReport(report.id);
  } catch (e: any) {
    ElMessage.error(e?.response?.data?.message || e?.message || '加载报告失败');
  } finally {
    previewLoading.value = false;
  }
}

watch(visible, (v) => {
  if (!v) {
    stopPoll();
    creating.value = false;
    preview.value = null;
  }
});

onBeforeUnmount(stopPoll);

defineExpose({ open });
</script>

<template>
  <ElDrawer
    v-model="visible"
    title="报告管理"
    size="560px"
    :append-to-body="true"
    class="ai-reports-drawer"
  >
    <template #header>
      <div class="ai-reports__head">
        <span class="ai-reports__title">报告管理</span>
        <ElSelect
          v-model="filterSystem"
          placeholder="全部系统"
          clearable
          size="small"
          class="ai-reports__filter"
        >
          <ElOption
            v-for="s in systems"
            :key="s.system_app_id"
            :label="s.name"
            :value="s.system_app_id"
          />
        </ElSelect>
        <ElButton size="small" :loading="loading" @click="load">
          <ElIcon><Refresh /></ElIcon>
        </ElButton>
        <ElButton
          v-if="props.canWrite && !creating"
          type="primary"
          size="small"
          @click="startCreate"
        >
          <ElIcon class="mr-4px"><Plus /></ElIcon>
          新建报告
        </ElButton>
      </div>
    </template>

    <!-- 新建 -->
    <div v-if="creating" class="ai-reports__create">
      <ElForm label-position="top" size="default">
        <ElFormItem label="系统">
          <ElSelect v-model="form.system_app_id" placeholder="选择要出报告的系统" class="w-full">
            <ElOption
              v-for="s in systems"
              :key="s.system_app_id"
              :label="s.name"
              :value="s.system_app_id"
            />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="报告标题（可不填，AI 会自己起）">
          <ElInput v-model="form.title" maxlength="60" placeholder="例如：10 月第 2 周生产周报" />
        </ElFormItem>
        <ElFormItem label="报告要求">
          <ElInput
            v-model="form.prompt"
            type="textarea"
            :rows="5"
            maxlength="4000"
            show-word-limit
            placeholder="像给同事布置任务一样写：要看哪些指标、什么时间范围、按什么维度、要不要对比和建议。AI 会自己去查数据。"
          />
          <div class="ai-reports__examples">
            <span class="ai-reports__examples-label">示例：</span>
            <a
              v-for="(ex, i) in PROMPT_EXAMPLES"
              :key="i"
              class="ai-reports__example"
              @click="form.prompt = ex"
            >
              {{ ex.slice(0, 14) }}…
            </a>
          </div>
        </ElFormItem>
      </ElForm>
      <div class="ai-reports__create-actions">
        <ElButton @click="creating = false">取消</ElButton>
        <ElButton type="primary" :loading="submitting" @click="submit">提交生成</ElButton>
      </div>
    </div>

    <!-- 预览 -->
    <div v-else-if="preview" class="ai-reports__preview">
      <div class="ai-reports__preview-head">
        <ElButton text size="small" @click="preview = null">‹ 返回列表</ElButton>
        <div v-if="preview.status === 'done' && preview.has_docx" class="ai-reports__preview-actions">
          <ElButton
            v-if="webofficeEnabled"
            size="small"
            :loading="opening === preview.id"
            @click="openOnline(preview)"
          >
            <ElIcon class="mr-4px"><Edit /></ElIcon>
            {{ props.canWrite ? '在线编辑' : '在线查看' }}
          </ElButton>
          <ElButton
            type="primary"
            size="small"
            :loading="downloading === preview.id"
            @click="download(preview)"
          >
            <ElIcon class="mr-4px"><Download /></ElIcon>
            下载 Word
          </ElButton>
        </div>
      </div>
      <div v-if="previewLoading" class="ai-reports__loading">
        <ElIcon class="is-loading"><Loading /></ElIcon>
        加载中…
      </div>
      <template v-else-if="preview.structure">
        <h3 class="ai-reports__doc-title">{{ preview.structure.title || preview.title }}</h3>
        <p class="ai-reports__doc-meta">
          {{ systemName[preview.system_app_id] ?? '' }} · {{ fmtTime(preview.finished_at) }}
          <template v-if="preview.structure.meta?.scope">
            · {{ preview.structure.meta.scope }}
          </template>
        </p>
        <p v-if="preview.structure.summary" class="ai-reports__doc-summary">
          {{ preview.structure.summary }}
        </p>
        <section
          v-for="(sec, i) in preview.structure.sections"
          :key="i"
          class="ai-reports__section"
        >
          <h4>{{ sec.heading }}</h4>
          <p class="ai-reports__body">{{ sec.body }}</p>
          <div v-if="sec.table?.columns?.length" class="ai-reports__table-wrap">
            <table class="ai-reports__table">
              <thead>
                <tr>
                  <th v-for="(c, ci) in sec.table.columns" :key="ci">{{ c }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="(row, ri) in sec.table.rows" :key="ri">
                  <td v-for="(c, ci) in sec.table.columns" :key="ci">{{ row[ci] ?? '' }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>
        <section v-if="preview.structure.conclusions?.length" class="ai-reports__section">
          <h4>结论</h4>
          <ul>
            <li v-for="(c, i) in preview.structure.conclusions" :key="i">{{ c }}</li>
          </ul>
        </section>
        <section v-if="preview.structure.suggestions?.length" class="ai-reports__section">
          <h4>建议</h4>
          <ul>
            <li v-for="(c, i) in preview.structure.suggestions" :key="i">{{ c }}</li>
          </ul>
        </section>
        <section
          v-if="preview.structure.caveats?.length"
          class="ai-reports__section ai-reports__section--muted"
        >
          <h4>口径说明</h4>
          <ul>
            <li v-for="(c, i) in preview.structure.caveats" :key="i">{{ c }}</li>
          </ul>
        </section>
      </template>
      <div v-else-if="preview.status === 'failed'" class="ai-reports__failed">
        生成失败：{{ preview.error || '未知错误' }}
        <ElButton v-if="props.canWrite" size="small" class="ml-8px" @click="regenerate(preview)">
          重新生成
        </ElButton>
      </div>
      <div v-else class="ai-reports__loading">
        <ElIcon class="is-loading"><Loading /></ElIcon>
        报告正在生成，完成后自动刷新…
      </div>
    </div>

    <!-- 列表 -->
    <template v-else>
      <ElEmpty v-if="!loading && !visibleReports.length" description="还没有报告">
        <ElButton v-if="props.canWrite" type="primary" @click="startCreate">
          新建第一份报告
        </ElButton>
      </ElEmpty>
      <ul v-else class="ai-reports__list">
        <li v-for="r in visibleReports" :key="r.id" class="ai-reports__item">
          <div class="ai-reports__item-main" @click="showPreview(r)">
            <div class="ai-reports__item-title">
              <ElIcon class="ai-reports__item-icon"><Document /></ElIcon>
              <span class="truncate">{{ r.title }}</span>
              <ElTag :type="statusTag(r.status).type" size="small" effect="light" round>
                <ElIcon
                  v-if="r.status === 'running' || r.status === 'queued'"
                  class="is-loading mr-2px"
                  :size="11"
                >
                  <Loading />
                </ElIcon>
                {{ statusTag(r.status).text }}
              </ElTag>
            </div>
            <div class="ai-reports__item-sub">
              <span>{{ systemName[r.system_app_id] ?? `系统 #${r.system_app_id}` }}</span>
              <span>·</span>
              <span>{{ fmtTime(r.finished_at ?? r.created_at) }}</span>
              <span v-if="r.duration_ms">· {{ (r.duration_ms / 1000).toFixed(0) }}s</span>
            </div>
            <p v-if="r.summary" class="ai-reports__item-summary">{{ r.summary }}</p>
            <p
              v-else-if="r.status === 'failed'"
              class="ai-reports__item-summary ai-reports__item-summary--error"
            >
              {{ r.error }}
            </p>
          </div>
          <div class="ai-reports__item-actions">
            <ElTooltip content="预览" placement="top">
              <ElButton text size="small" @click="showPreview(r)">
                <ElIcon><View /></ElIcon>
              </ElButton>
            </ElTooltip>
            <ElTooltip
              v-if="webofficeEnabled"
              :content="props.canWrite ? '在线编辑（WPS）' : '在线查看（WPS）'"
              placement="top"
            >
              <ElButton
                text
                size="small"
                :disabled="r.status !== 'done' || !r.has_docx"
                :loading="opening === r.id"
                @click="openOnline(r)"
              >
                <ElIcon><Edit /></ElIcon>
              </ElButton>
            </ElTooltip>
            <ElTooltip content="下载 Word" placement="top">
              <ElButton
                text
                size="small"
                type="primary"
                :disabled="r.status !== 'done' || !r.has_docx"
                :loading="downloading === r.id"
                @click="download(r)"
              >
                <ElIcon><Download /></ElIcon>
              </ElButton>
            </ElTooltip>
            <ElTooltip v-if="props.canWrite" content="重新生成" placement="top">
              <ElButton
                text
                size="small"
                :disabled="r.status === 'running' || r.status === 'queued'"
                @click="regenerate(r)"
              >
                <ElIcon><Refresh /></ElIcon>
              </ElButton>
            </ElTooltip>
            <ElTooltip v-if="props.canWrite" content="删除" placement="top">
              <ElButton text size="small" type="danger" @click="remove(r)">
                <ElIcon><Delete /></ElIcon>
              </ElButton>
            </ElTooltip>
          </div>
        </li>
      </ul>
    </template>
  </ElDrawer>
</template>

<style scoped lang="scss">
.ai-reports__head {
  display: flex;
  align-items: center;
  gap: 8px;
  width: 100%;
  padding-right: 8px;
}

.ai-reports__title {
  flex: 1;
  font-size: 16px;
  font-weight: 600;
}

.ai-reports__filter {
  width: 150px;
}

.ai-reports__create-actions {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
}

.ai-reports__examples {
  display: flex;
  flex-wrap: wrap;
  gap: 4px 10px;
  margin-top: 6px;
  font-size: 12px;
  line-height: 1.6;
}

.ai-reports__examples-label {
  color: var(--el-text-color-placeholder);
}

.ai-reports__example {
  color: var(--el-color-primary);
  cursor: pointer;

  &:hover {
    text-decoration: underline;
  }
}

.ai-reports__list {
  margin: 0;
  padding: 0;
  list-style: none;
}

.ai-reports__item {
  display: flex;
  gap: 8px;
  padding: 12px 10px;
  border-radius: 10px;
  transition: background 0.15s;

  &:hover {
    background: var(--el-fill-color-light);
  }

  & + & {
    margin-top: 4px;
  }
}

.ai-reports__item-main {
  flex: 1;
  min-width: 0;
  cursor: pointer;
}

.ai-reports__item-title {
  display: flex;
  align-items: center;
  gap: 6px;
  font-size: 14px;
  font-weight: 500;
}

.ai-reports__item-icon {
  flex-shrink: 0;
  color: var(--el-color-primary);
}

.ai-reports__item-sub {
  display: flex;
  gap: 6px;
  margin-top: 3px;
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}

.ai-reports__item-summary {
  display: -webkit-box;
  margin: 6px 0 0;
  overflow: hidden;
  font-size: 12.5px;
  line-height: 1.6;
  color: var(--el-text-color-secondary);
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;

  &--error {
    color: var(--el-color-danger);
  }
}

.ai-reports__item-actions {
  display: flex;
  flex-shrink: 0;
  align-items: flex-start;
}

.ai-reports__preview-head {
  display: flex;
  justify-content: space-between;
  margin-bottom: 12px;
}

.ai-reports__preview-actions {
  display: flex;
  gap: 6px;
}

.ai-reports__loading,
.ai-reports__failed {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 24px 0;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}

.ai-reports__failed {
  color: var(--el-color-danger);
}

.ai-reports__doc-title {
  margin: 0 0 4px;
  font-size: 18px;
  font-weight: 600;
}

.ai-reports__doc-meta {
  margin: 0 0 12px;
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}

.ai-reports__doc-summary {
  margin: 0 0 14px;
  padding: 10px 12px;
  border-left: 3px solid var(--el-color-primary);
  border-radius: 0 8px 8px 0;
  background: var(--el-color-primary-light-9);
  font-size: 13.5px;
  line-height: 1.7;
}

.ai-reports__section {
  margin-bottom: 14px;

  h4 {
    margin: 0 0 6px;
    font-size: 14px;
    font-weight: 600;
  }

  ul {
    margin: 0;
    padding-left: 20px;
    font-size: 13px;
    line-height: 1.7;
  }

  &--muted {
    color: var(--el-text-color-secondary);

    h4 {
      color: var(--el-text-color-secondary);
    }
  }
}

.ai-reports__body {
  margin: 0;
  font-size: 13.5px;
  line-height: 1.75;
  white-space: pre-wrap;
}

.ai-reports__table-wrap {
  margin-top: 8px;
  overflow-x: auto;
}

.ai-reports__table {
  border-collapse: collapse;
  font-size: 12.5px;

  th,
  td {
    padding: 5px 10px;
    border: 1px solid var(--el-border-color-lighter);
    white-space: nowrap;
  }

  th {
    background: var(--el-fill-color-light);
    font-weight: 600;
  }
}
</style>
