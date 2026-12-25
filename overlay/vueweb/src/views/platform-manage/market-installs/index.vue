<script setup lang="ts">
import { reactive, ref } from 'vue';
import { useRoute } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElEmpty,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElProgress,
  ElSelect,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { Refresh, Search } from '@element-plus/icons-vue';
import { formatDateTime } from '@/components/billing/billing-format';
import { SellerFeatureOff, featureName, handleSellerError, isFeatureOff, sellerErrorText } from '@/components/market-seller';
import { actInstallerResidual, fetchInstallerResiduals, fetchInstallerTasks, retryInstallerTask } from '@/service/api/market-admin';

/**
 * 平台 · 安装任务（MA → installer 代理；installer 的市场接口由 MI 并行开发，字段按 installer Task::brief 防御式读取）。
 * - 任务：市场安装 / 升级 / 卸载 / 托管发布等都是 installer 任务，失败可重试（installer 自己保证幂等与补偿）。
 * - 审核通道：lane=review 的任务是审核员在审核沙箱里装的待审版本，这里只读查看进度；
 *   「进审核沙箱」入口按总控要求本期隐藏（审核员从审核工作台进入，不从这里进）。
 * - 残留：卸载 / 补偿后没清干净的对象（表、流程、菜单等），由 installer residual_cleanup 任务清理，这里只展示，不提供手工删除。
 */
defineOptions({ name: 'PlatformManageMarketInstalls' });

const TASK_STATUS: Record<string, { label: string; type: 'info' | 'primary' | 'success' | 'warning' | 'danger' }> = {
  PENDING: { label: '排队中', type: 'info' },
  QUEUED: { label: '排队中', type: 'info' },
  RUNNING: { label: '执行中', type: 'primary' },
  SUCCEEDED: { label: '成功', type: 'success' },
  FAILED: { label: '失败', type: 'danger' },
  COMPENSATING: { label: '回滚中', type: 'warning' },
  COMPENSATED: { label: '已回滚', type: 'warning' },
  COMPENSATE_INCOMPLETE: { label: '回滚不完整', type: 'danger' },
  CANCELLED: { label: '已取消', type: 'info' },
};
const RETRYABLE = ['FAILED', 'COMPENSATED', 'COMPENSATE_INCOMPLETE'];
const LANES: Record<string, string> = { market: '市场安装', review: '审核沙箱', sandbox: '沙箱' };

function statusMeta(s?: string) {
  return TASK_STATUS[s ?? ''] ?? { label: s ?? '—', type: 'info' as const };
}

const route = useRoute();
const tab = ref(['review', 'residuals'].includes(String(route.query.sub)) ? String(route.query.sub) : 'tasks');

// ---------- 任务 / 审核通道（同一个接口，审核通道固定 lane=review 且只读） ----------
interface Box {
  loading: boolean;
  rows: Api.MarketAdmin.InstallerTask[];
  total: number;
  page: number;
  off: { feature?: string; notReady?: boolean; desc?: string } | null;
  loaded: boolean;
}
function newBox(): Box {
  return reactive({ loading: false, rows: [], total: 0, page: 1, off: null, loaded: false }) as Box;
}
const tasks = newBox();
const review = newBox();
const q = reactive({ lane: '', status: '', kind: '', company_id: '' });

// installer 市场接口未就绪时 MA 会回上游错误，统一显示「准备中」占位而不是满屏报错
function offFrom(e: unknown, fallback: string): Box['off'] {
  const f = isFeatureOff(e);
  if (f.off) return { feature: f.feature || 'installer', notReady: f.notReady };
  return { feature: 'installer', notReady: true, desc: sellerErrorText(e, fallback) };
}

async function loadTasks(box: Box, params: Record<string, any>) {
  box.loading = true;
  try {
    const res = await fetchInstallerTasks({ ...params, page: box.page, per_page: 20 });
    box.rows = res.items;
    box.total = res.total;
    box.off = null;
  } catch (e) {
    box.off = offFrom(e, '加载安装任务失败');
  } finally {
    box.loading = false;
    box.loaded = true;
  }
}

function loadMain() {
  loadTasks(tasks, {
    lane: q.lane || undefined,
    status: q.status || undefined,
    kind: q.kind.trim() || undefined,
    company_id: q.company_id.trim() || undefined,
  });
}
function loadReview() {
  loadTasks(review, { lane: 'review' });
}

async function retry(t: Api.MarketAdmin.InstallerTask) {
  try {
    await ElMessageBox.confirm(`重试任务 ${t.id}（${t.kind ?? t.type ?? ''}）？installer 会从失败步骤继续，已完成的步骤不会重复执行。`, '重试', {
      type: 'warning',
    });
    await retryInstallerTask(String(t.id));
    ElMessage.success('已提交重试');
    loadMain();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '重试失败');
  }
}

// ---------- 残留 ----------
const res = reactive({ loading: false, rows: [] as Record<string, any>[], total: 0, page: 1, status: 'OPEN', off: null as Box['off'], loaded: false });

async function loadResiduals() {
  res.loading = true;
  try {
    const r = await fetchInstallerResiduals({ status: res.status || undefined, page: res.page, per_page: 20 });
    res.rows = r.items;
    res.total = r.total;
    res.off = null;
  } catch (e) {
    res.off = offFrom(e, '加载残留失败');
  } finally {
    res.loading = false;
    res.loaded = true;
  }
}

/** 残留：retry = 按补偿记录再撤一次（成功即 RESOLVED）；dismiss = 人工确认后忽略（MA 留审计） */
async function residualAct(row: Record<string, any>, act: 'retry' | 'dismiss') {
  try {
    await ElMessageBox.confirm(act === 'retry' ? `重试清理残留 #${row.id}？` : `忽略残留 #${row.id}？请确认已人工处理。`, act === 'retry' ? '重试' : '忽略', { type: 'warning' });
    const r = await actInstallerResidual(row.id, act);
    ElMessage.success(r?.status === 'RESOLVED' || r?.status === 'DISMISSED' ? '已处理' : '仍未清理干净，请稍后再试或人工处理');
    loadResiduals();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '操作失败');
  }
}

function onTab(name: string | number) {
  if (name === 'review' && !review.loaded) loadReview();
  if (name === 'residuals' && !res.loaded) loadResiduals();
}
loadMain();
onTab(tab.value);
</script>

<template>
  <div class="pp-page">
    <ElCard shadow="never">
      <ElTabs v-model="tab" @tab-change="onTab">
        <!-- 任务 -->
        <ElTabPane label="安装任务" name="tasks">
          <SellerFeatureOff v-if="tasks.off" :feature="featureName(tasks.off.feature)" :not-ready="tasks.off.notReady" :desc="tasks.off.desc" @retry="loadMain" />
          <template v-else>
            <div class="ms-toolbar">
              <ElSelect v-model="q.lane" clearable placeholder="全部通道" @change="(tasks.page = 1), loadMain()">
                <ElOption v-for="(n, k) in LANES" :key="k" :value="k" :label="n" />
              </ElSelect>
              <ElSelect v-model="q.status" clearable placeholder="全部状态" @change="(tasks.page = 1), loadMain()">
                <ElOption v-for="(m, k) in TASK_STATUS" :key="k" :value="k" :label="`${m.label}（${k}）`" />
              </ElSelect>
              <ElInput v-model="q.kind" placeholder="任务类型" clearable @keyup.enter="(tasks.page = 1), loadMain()" />
              <ElInput v-model="q.company_id" placeholder="企业 id" clearable @keyup.enter="(tasks.page = 1), loadMain()" />
              <ElButton type="primary" :icon="Search" @click="(tasks.page = 1), loadMain()">查询</ElButton>
              <span class="ms-toolbar__grow" />
              <ElButton :icon="Refresh" :loading="tasks.loading" @click="loadMain" />
            </div>
            <ElTable v-loading="tasks.loading" :data="tasks.rows" size="small" border>
              <template #empty><ElEmpty description="没有任务" :image-size="60" /></template>
              <ElTableColumn label="任务" prop="id" width="90" />
              <ElTableColumn label="类型" min-width="140">
                <template #default="{ row }">{{ row.kind ?? row.type ?? '—' }}</template>
              </ElTableColumn>
              <ElTableColumn label="通道" width="100">
                <template #default="{ row }">{{ LANES[row.lane] ?? row.lane ?? '—' }}</template>
              </ElTableColumn>
              <ElTableColumn label="企业" width="80">
                <template #default="{ row }">{{ row.company_id ?? '—' }}</template>
              </ElTableColumn>
              <ElTableColumn label="状态" width="110">
                <template #default="{ row }">
                  <ElTag :type="statusMeta(row.status).type" size="small">{{ statusMeta(row.status).label }}</ElTag>
                </template>
              </ElTableColumn>
              <ElTableColumn label="进度" width="140">
                <template #default="{ row }">
                  <ElProgress :percentage="Math.min(100, Math.max(0, Number(row.progress ?? 0)))" :stroke-width="8" />
                </template>
              </ElTableColumn>
              <ElTableColumn label="错误" min-width="200" show-overflow-tooltip>
                <template #default="{ row }">
                  <span v-if="row.error" style="color: var(--el-color-danger)">{{ row.error }}</span>
                  <span v-else class="ms-sub">—</span>
                </template>
              </ElTableColumn>
              <ElTableColumn label="创建 / 结束" width="160">
                <template #default="{ row }">
                  {{ formatDateTime(row.created_at) }}
                  <div v-if="row.finished_at" class="ms-sub">{{ formatDateTime(row.finished_at) }}</div>
                </template>
              </ElTableColumn>
              <ElTableColumn label="操作" width="80" fixed="right">
                <template #default="{ row }">
                  <ElButton v-if="RETRYABLE.includes(row.status) && row.lane !== 'review'" link type="primary" @click="retry(row)">重试</ElButton>
                </template>
              </ElTableColumn>
            </ElTable>
            <div class="ms-pager">
              <ElPagination v-model:current-page="tasks.page" :total="tasks.total" :page-size="20" layout="total, prev, pager, next" @current-change="loadMain" />
            </div>
          </template>
        </ElTabPane>

        <!-- 审核通道（只读） -->
        <ElTabPane label="审核通道" name="review" lazy>
          <ElAlert
            type="info"
            :closable="false"
            show-icon
            class="mb-12px"
            title="审核员在审核沙箱里安装待审版本产生的任务，仅供查看进度；进入审核沙箱请从「商品审核」工作台进入。"
          />
          <SellerFeatureOff v-if="review.off" :feature="featureName(review.off.feature)" :not-ready="review.off.notReady" :desc="review.off.desc" @retry="loadReview" />
          <template v-else>
            <ElTable v-loading="review.loading" :data="review.rows" size="small" border>
              <template #empty><ElEmpty description="没有审核任务" :image-size="60" /></template>
              <ElTableColumn label="任务" prop="id" width="90" />
              <ElTableColumn label="类型" min-width="140">
                <template #default="{ row }">{{ row.kind ?? row.type ?? '—' }}</template>
              </ElTableColumn>
              <ElTableColumn label="商品 / 版本" min-width="140">
                <template #default="{ row }">{{ row.product_id ?? row.payload?.product_id ?? '—' }} / {{ row.version_id ?? row.payload?.version_id ?? '—' }}</template>
              </ElTableColumn>
              <ElTableColumn label="状态" width="110">
                <template #default="{ row }">
                  <ElTag :type="statusMeta(row.status).type" size="small">{{ statusMeta(row.status).label }}</ElTag>
                </template>
              </ElTableColumn>
              <ElTableColumn label="进度" width="140">
                <template #default="{ row }">
                  <ElProgress :percentage="Math.min(100, Math.max(0, Number(row.progress ?? 0)))" :stroke-width="8" />
                </template>
              </ElTableColumn>
              <ElTableColumn label="错误" min-width="200" show-overflow-tooltip>
                <template #default="{ row }">{{ row.error ?? '—' }}</template>
              </ElTableColumn>
              <ElTableColumn label="创建" width="150">
                <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
              </ElTableColumn>
            </ElTable>
            <div class="ms-pager">
              <ElPagination v-model:current-page="review.page" :total="review.total" :page-size="20" layout="total, prev, pager, next" @current-change="loadReview" />
            </div>
          </template>
        </ElTabPane>

        <!-- 残留 -->
        <ElTabPane label="残留清理" name="residuals" lazy>
          <ElAlert
            type="warning"
            :closable="false"
            show-icon
            class="mb-12px"
            title="卸载或安装回滚后没清干净的对象。installer 的残留清理任务会定期重试；仍然 OPEN 的需要排查原因（如被企业自建对象引用），不要在租户库手工删除。"
          />
          <SellerFeatureOff v-if="res.off" :feature="featureName(res.off.feature)" :not-ready="res.off.notReady" :desc="res.off.desc" @retry="loadResiduals" />
          <template v-else>
            <div class="ms-toolbar">
              <ElSelect v-model="res.status" clearable placeholder="全部" @change="(res.page = 1), loadResiduals()">
                <ElOption value="OPEN" label="待清理" />
                <ElOption value="RESOLVED" label="已清理" />
                <ElOption value="DISMISSED" label="已忽略" />
              </ElSelect>
              <span class="ms-toolbar__grow" />
              <ElButton :icon="Refresh" :loading="res.loading" @click="loadResiduals" />
            </div>
            <ElTable v-loading="res.loading" :data="res.rows" size="small" border>
              <template #empty><ElEmpty description="没有残留" :image-size="60" /></template>
              <ElTableColumn label="#" prop="id" width="70" />
              <ElTableColumn label="企业" width="80">
                <template #default="{ row }">{{ row.company_id ?? '—' }}</template>
              </ElTableColumn>
              <ElTableColumn label="安装 / 任务" width="140">
                <template #default="{ row }">{{ row.installation_id ?? '—' }} / {{ row.task_id ?? '—' }}</template>
              </ElTableColumn>
              <ElTableColumn label="对象" min-width="160" show-overflow-tooltip>
                <template #default="{ row }">{{ row.label ?? row.object ?? '—' }}</template>
              </ElTableColumn>
              <ElTableColumn label="说明" min-width="220" show-overflow-tooltip>
                <template #default="{ row }">{{ row.message ?? '—' }}</template>
              </ElTableColumn>
              <ElTableColumn label="状态" width="90">
                <template #default="{ row }">
                  <ElTag :type="row.status === 'OPEN' ? 'warning' : 'success'" size="small">{{ row.status === 'OPEN' ? '待清理' : row.status ?? '—' }}</ElTag>
                </template>
              </ElTableColumn>
              <ElTableColumn label="发现时间" width="150">
                <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
              </ElTableColumn>
              <ElTableColumn label="" width="110" fixed="right">
                <template #default="{ row }">
                  <template v-if="row.status === 'OPEN'">
                    <ElButton link type="primary" @click="residualAct(row, 'retry')">重试</ElButton>
                    <ElButton link type="info" @click="residualAct(row, 'dismiss')">忽略</ElButton>
                  </template>
                </template>
              </ElTableColumn>
            </ElTable>
            <div class="ms-pager">
              <ElPagination v-model:current-page="res.page" :total="res.total" :page-size="20" layout="total, prev, pager, next" @current-change="loadResiduals" />
            </div>
          </template>
        </ElTabPane>
      </ElTabs>
    </ElCard>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;
</style>
