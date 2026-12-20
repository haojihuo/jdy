<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { ElIcon, ElMessage, ElMessageBox, ElPagination, ElTable, ElTableColumn, vLoading } from 'element-plus';
import { Check, Close } from '@element-plus/icons-vue';
import {
  type AiToolRun,
  type AiToolRunStep,
  type AiToolStats,
  type AiToolVersionMeta,
  fetchAiToolRun,
  fetchAiToolRuns,
  fetchAiToolVersions,
  restoreAiToolVersion,
  toolErrorMessage,
} from '@/service/api/ai-tools';
import RunSteps from './workflow/run-steps.vue';

/**
 * 「版本与记录」页：顶部一行紧凑指标；发布历史是简洁列表，运行记录是主要表格。
 * 数据少时容器按内容收缩；没有数据的指标如实显示 0 和 —。
 * 工作流方式的运行在「模型」一列显示步数，点开在行下面看每一步的记录（点的时候才去取）。
 */

defineOptions({ name: 'HistoryPanel' });

const props = defineProps<{
  toolId: number;
  currentVersion: number;
  /** 工作流步骤里变量的中文名（按现在的草稿查；旧版本里已经删掉的变量查不到，显示它的标识） */
  labelOf?: (nodeId: string, key: string) => string;
}>();

const emit = defineEmits<{
  (e: 'restored'): void;
}>();

const PAGE_SIZE = 20;

const versions = ref<AiToolVersionMeta[]>([]);
const runs = ref<AiToolRun[]>([]);
const stats = ref<AiToolStats | null>(null);
const page = ref(1);
const total = ref(0);
const loading = ref(false);
const loaded = ref(false);

async function load() {
  loading.value = true;
  try {
    const [v, r] = await Promise.all([fetchAiToolVersions(props.toolId), fetchAiToolRuns(props.toolId, { page: page.value, per_page: PAGE_SIZE })]);
    versions.value = v;
    runs.value = r.runs;
    total.value = r.meta?.total ?? r.runs.length;
    stats.value = r.meta?.stats ?? null;
  } catch (error) {
    ElMessage.error(toolErrorMessage(error, '加载记录失败'));
  } finally {
    loading.value = false;
    loaded.value = true;
  }
}

async function restore(v: AiToolVersionMeta) {
  try {
    await ElMessageBox.confirm(`把 v${v.version} 的定义恢复到草稿？当前草稿里未发布的修改会被覆盖。`, '恢复到草稿', { type: 'warning', confirmButtonText: '恢复' });
  } catch {
    return;
  }
  try {
    await restoreAiToolVersion(props.toolId, v.version);
    ElMessage.success(`已把 v${v.version} 恢复到草稿，发布后生效`);
    emit('restored');
  } catch (error) {
    ElMessage.error(toolErrorMessage(error, '恢复失败'));
  }
}

/** 顶部指标：没有数据就是 0 或 —，不编数字 */
const metrics = computed<{ label: string; value: string; unit: string }[]>(() => {
  const s = stats.value;
  const pct = (v: number | null | undefined) => (v === null || v === undefined ? { value: '—', unit: '' } : { value: String(v), unit: '%' });
  return [
    { label: '正式运行', value: String(s?.runs ?? 0), unit: '次' },
    { label: '成功率', ...pct(s?.success_rate) },
    { label: '采纳率', ...pct(s?.accept_rate) },
    { label: '平均耗时', ...(s?.avg_ms === null || s?.avg_ms === undefined ? { value: '—', unit: '' } : { value: (s.avg_ms / 1000).toFixed(1), unit: '秒' }) },
    { label: '累计消耗', value: String(s?.points ?? 0), unit: '点' },
  ];
});

const KIND_LABELS: Record<AiToolRun['kind'], string> = { test: '测试', run: '正式', batch: '批量' };

function statusView(r: AiToolRun): { text: string; cls: string } {
  if (r.status === 'succeeded') return { text: '成功', cls: 'is-ok' };
  if (r.status === 'failed') return { text: '失败', cls: 'is-danger' };
  return { text: r.status === 'queued' ? '排队中' : '进行中', cls: '' };
}

// ---- 工作流运行的分步记录：点开才取 ----
const expanded = ref<string[]>([]);
const stepsOf = reactive<Record<number, { loading: boolean; steps: AiToolRunStep[]; error: string }>>({});

async function toggleSteps(r: AiToolRun) {
  const key = String(r.id);
  if (expanded.value.includes(key)) {
    expanded.value = expanded.value.filter((k) => k !== key);
    return;
  }
  expanded.value = [...expanded.value, key];
  if (stepsOf[r.id]?.steps.length) return;
  stepsOf[r.id] = { loading: true, steps: [], error: '' };
  try {
    const detail = await fetchAiToolRun(r.id);
    stepsOf[r.id] = { loading: false, steps: detail.steps ?? [], error: '' };
  } catch (error) {
    stepsOf[r.id] = { loading: false, steps: [], error: toolErrorMessage(error, '取不到这次运行的分步记录') };
  }
}

function rowKey(r: AiToolRun): string {
  return String(r.id);
}

function contextText(r: AiToolRun): string {
  const c = r.context ?? {};
  const parts = [c.system_name, c.column_name, c.form_name].filter((x): x is string => typeof x === 'string' && x !== '');
  if (parts.length) return parts.join(' / ');
  return r.kind === 'test' ? '测试台' : '—';
}

function timeText(v: string | null): string {
  return v ? v.slice(0, 16).replace('T', ' ') : '—';
}

onMounted(load);
watch(page, load);
defineExpose({ reload: load });
</script>

<template>
  <div v-loading="loading && !loaded" class="hp">
    <!-- 指标：一行 -->
    <dl class="hp-metrics atx-panel">
      <div v-for="m in metrics" :key="m.label" class="hp-metric">
        <dt>{{ m.label }}</dt>
        <dd>
          {{ m.value }}
          <small v-if="m.unit">{{ m.unit }}</small>
        </dd>
      </div>
    </dl>

    <div class="hp-cols">
      <!-- 发布历史：简洁列表 -->
      <section class="hp-versions atx-panel">
        <header class="hp-head">
          <h2 class="atx-h3">发布历史</h2>
          <span v-if="versions.length" class="hp-head__note">{{ versions.length }} 个版本</span>
        </header>
        <p v-if="!versions.length" class="hp-empty">还没有发布过。发布后，每个版本都会留在这里，随时可以恢复。</p>
        <ul v-else class="hp-vlist">
          <li v-for="v in versions" :key="v.version">
            <div class="hp-v__top">
              <span class="hp-v__no">v{{ v.version }}</span>
              <span v-if="v.version === currentVersion" class="atx-tag atx-tag--green">当前</span>
              <span class="hp-v__time">{{ timeText(v.published_at) }}</span>
            </div>
            <p class="hp-v__note" :class="{ 'is-blank': !v.note }">{{ v.note || '没有填写发布说明' }}</p>
            <button type="button" class="atx-link" @click="restore(v)">恢复到草稿</button>
          </li>
        </ul>
      </section>

      <!-- 运行记录：主表格 -->
      <section class="hp-runs atx-panel">
        <header class="hp-head">
          <h2 class="atx-h3">运行记录</h2>
          <span class="hp-head__note">共 {{ total }} 条，含测试</span>
        </header>
        <p v-if="!runs.length" class="hp-empty">还没有运行记录。到「测试」页运行一次，或在表单里使用之后，记录会出现在这里。</p>
        <template v-else>
          <ElTable :data="runs" :row-key="rowKey" :expand-row-keys="expanded" class="hp-table">
            <!--
              列宽合计不超过运行记录面板的常见宽度（约 980px），否则最后一列「失败原因」会被挤出去。
              平台的表格列默认居中（列上带 is-center）、单元格没有左右内边距：文字列要逐列写 align="left"，内边距在样式里补。
            -->
            <!-- 展开行：工作流的分步记录。展开由「模型」列里的链接控制，这一列本身的箭头藏掉 -->
            <ElTableColumn type="expand" width="1" class-name="hp-expand">
              <template #default="{ row }">
                <div class="hp-steps">
                  <p v-if="stepsOf[row.id]?.loading" class="hp-steps__note">正在取分步记录…</p>
                  <p v-else-if="stepsOf[row.id]?.error" class="hp-steps__note is-error">{{ stepsOf[row.id].error }}</p>
                  <p v-else-if="!stepsOf[row.id]?.steps.length" class="hp-steps__note">这次运行没有留下分步记录。</p>
                  <RunSteps v-else :steps="stepsOf[row.id].steps" :label-of="props.labelOf" />
                </div>
              </template>
            </ElTableColumn>
            <ElTableColumn label="时间" width="156" align="left">
              <template #default="{ row }">{{ timeText(row.created_at) }}</template>
            </ElTableColumn>
            <ElTableColumn label="类型" width="64" align="left">
              <template #default="{ row }">{{ KIND_LABELS[row.kind as AiToolRun['kind']] ?? row.kind }}</template>
            </ElTableColumn>
            <ElTableColumn label="版本" width="64" align="left">
              <template #default="{ row }">{{ row.tool_version ? `v${row.tool_version}` : '草稿' }}</template>
            </ElTableColumn>
            <ElTableColumn label="状态" width="88" align="left">
              <template #default="{ row }">
                <span class="atx-status" :class="statusView(row).cls">{{ statusView(row).text }}</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="采纳" width="56" align="center">
              <template #default="{ row }">
                <ElIcon v-if="row.accepted === true" class="hp-yes" aria-label="已采纳"><Check /></ElIcon>
                <ElIcon v-else-if="row.accepted === false" class="hp-no" aria-label="未采纳"><Close /></ElIcon>
                <span v-else class="hp-dim">—</span>
              </template>
            </ElTableColumn>
            <ElTableColumn label="来源" min-width="100" align="left" show-overflow-tooltip>
              <template #default="{ row }">{{ contextText(row) }}</template>
            </ElTableColumn>
            <ElTableColumn label="模型" min-width="124" align="left" show-overflow-tooltip>
              <template #default="{ row }">
                <button v-if="row.mode === 'workflow'" type="button" class="atx-link hp-steps__link" :aria-expanded="expanded.includes(String(row.id))" @click="toggleSteps(row)">
                  工作流{{ row.steps_total ? ` · ${row.steps_total} 步` : '' }}
                </button>
                <template v-else>{{ row.model || '—' }}</template>
              </template>
            </ElTableColumn>
            <ElTableColumn label="耗时" width="76" align="right">
              <template #default="{ row }">{{ (row.duration_ms / 1000).toFixed(1) }} 秒</template>
            </ElTableColumn>
            <ElTableColumn label="消耗" width="88" align="right">
              <template #default="{ row }">{{ row.points }} 点</template>
            </ElTableColumn>
            <ElTableColumn label="失败原因" min-width="160" align="left" show-overflow-tooltip>
              <template #default="{ row }">
                <span v-if="row.error" class="hp-error">{{ row.error }}</span>
                <span v-else class="hp-dim">—</span>
              </template>
            </ElTableColumn>
          </ElTable>
          <ElPagination v-if="total > PAGE_SIZE" v-model:current-page="page" :total="total" :page-size="PAGE_SIZE" layout="prev, pager, next" size="small" class="hp-pager" />
        </template>
      </section>
    </div>
  </div>
</template>

<style scoped lang="scss">
.hp {
  display: flex;
  flex-direction: column;
  gap: 16px;
  height: 100%;
  min-height: 0;
  padding-right: 4px;
  overflow: auto;
}

/* 五个指标排成一行，不做大号数字卡片 */
.hp-metrics {
  display: flex;
  flex: 0 0 auto;
  flex-wrap: wrap;
  padding: 0 8px;
  margin: 0;
}

.hp-metric {
  display: flex;
  flex: 1 1 150px;
  gap: 10px;
  align-items: baseline;
  padding: 0 16px;
  margin: 14px 0;

  & + & {
    border-left: 1px solid var(--at-line-soft);
  }

  dt {
    font-size: 13px;
    color: var(--at-muted);
    white-space: nowrap;
  }

  dd {
    margin: 0;
    font-size: 18px;
    font-weight: 600;
    line-height: 1.3;
    color: var(--at-ink);
    white-space: nowrap;
  }

  small {
    font-size: 12px;
    font-weight: 400;
    color: var(--at-muted);
  }
}

/* 两块按内容高度排：数据少就矮，不撑满 */
.hp-cols {
  display: flex;
  flex: 0 0 auto;
  flex-wrap: wrap;
  gap: 16px;
  align-items: flex-start;
}

.hp-versions {
  flex: 1 1 300px;
  min-width: 0;
  max-width: 420px;
}

.hp-runs {
  flex: 4 1 620px;
  min-width: 0;
}

.hp-head {
  display: flex;
  gap: 10px;
  align-items: baseline;
  padding: 16px 20px 12px;
}

.hp-head__note {
  font-size: 13px;
  color: var(--at-faint);
}

.hp-empty {
  max-width: 560px;
  padding: 0 20px 20px;
  margin: 0;
  font-size: 13px;
  line-height: 1.7;
  color: var(--at-muted);
}

.hp-vlist {
  padding: 0;
  margin: 0;
  list-style: none;

  li {
    padding: 12px 20px 14px;
    border-top: 1px solid var(--at-line-soft);
  }
}

.hp-v__top {
  display: flex;
  gap: 8px;
  align-items: center;
}

.hp-v__no {
  font-size: 14px;
  font-weight: 600;
  color: var(--at-ink);
}

.hp-v__time {
  margin-left: auto;
  font-size: 12px;
  color: var(--at-faint);
}

.hp-v__note {
  margin: 4px 0 6px;
  font-size: 13px;
  line-height: 1.6;
  color: var(--at-text);
  overflow-wrap: anywhere;

  &.is-blank {
    color: var(--at-faint);
  }
}

.hp-table {
  --el-table-border-color: var(--at-line-soft);
  --el-table-header-bg-color: var(--at-fill);
  --el-table-header-text-color: var(--at-muted);
  --el-table-text-color: var(--at-text);
  --el-table-row-hover-bg-color: var(--at-fill);

  font-size: 13px;

  :deep(th.el-table__cell) {
    font-size: 12px;
    font-weight: 500;
  }

  /* 平台把单元格的左右内边距清掉了；这里补回来，首尾两列和面板标题对齐 */
  :deep(.el-table__cell .cell) {
    padding: 0 12px;
  }

  :deep(.el-table__cell:first-child .cell) {
    padding-left: 20px;
  }

  :deep(.el-table__cell:last-child .cell) {
    padding-right: 20px;
  }

  :deep(.el-table__inner-wrapper::before) {
    display: none;
  }

  /* 展开列只借它的展开行，箭头不要 */
  :deep(.hp-expand .cell) {
    display: none;
  }

  :deep(.el-table__expanded-cell) {
    padding: 0;
    background: var(--at-fill);
  }
}

.hp-steps {
  padding: 12px 20px 16px;

  :deep(.rs) {
    background: var(--at-surface);
  }
}

.hp-steps__note {
  margin: 0;
  font-size: 13px;
  color: var(--at-muted);

  &.is-error {
    color: var(--at-red);
  }
}

.hp-steps__link {
  font-weight: 400;
}

.hp-runs:not(:has(.hp-pager)) .hp-table {
  border-radius: 0 0 var(--at-radius) var(--at-radius);
}

.hp-yes {
  font-size: 15px;
  color: var(--at-green-dot);
}

.hp-no {
  font-size: 15px;
  color: var(--at-faint);
}

.hp-dim {
  color: #8a93a1;
}

.hp-error {
  color: var(--at-red);
}

.hp-pager {
  justify-content: flex-end;
  padding: 12px 16px;
}

@media (max-width: 900px) {
  .hp-versions {
    max-width: none;
  }
}
</style>
