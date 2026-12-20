<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  ElAlert,
  ElBadge,
  ElButton,
  ElCard,
  ElDrawer,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElSelect,
  ElSwitch,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { Refresh, Search } from '@element-plus/icons-vue';
import {
  INTERVENE_OPS,
  PURPOSES,
  PURPOSE_OPTIONS,
  batchActTasks,
  claimTask,
  decideIntervention,
  fetchFlows,
  fetchInterventions,
  fetchRoleOptions,
  fetchTasks,
  formatTime,
  newIdempotencyKey,
  releaseTask,
  showPartnerError,
} from '@/service/api/partner-flow';
import ReviewDetail from './components/review-detail.vue';

/**
 * 平台管理 → 申请审核（routeKey platform-manage_partner-reviews，P2 §4.8、§8.2）。
 *
 * 待办分三个范围：我的（已认领 / 指定给我）、岗位池（我所在岗位未认领的）、全部；另有「双人复核」页签处理平台干预的复核单。
 * 岗位任务先认领后办理，认领超时自动释放（后端）；批量通过 / 驳回只允许同一流程同一节点、且该节点没有必填审核字段（后端再校验）。
 * 地址 ?no=<申请号>&task=<任务 id> 直接打开审核页（待办通知链接用）。
 */
defineOptions({ name: 'PlatformManagePartnerReviews' });

const route = useRoute();
const router = useRouter();

type Scope = 'mine' | 'post' | 'all' | 'dual';
const scope = ref<Scope>('mine');
const loading = ref(false);
const rows = ref<Api.PartnerFlow.TaskRow[]>([]);
const total = ref(0);
const counts = ref<Api.PartnerFlow.TaskCounts>({});
const selected = ref<Api.PartnerFlow.TaskRow[]>([]);

const filters = reactive({ keyword: '', flow_code: '', role_id: '' as string, purpose: '', overdue: false, page: 1 });
const flows = ref<Api.PartnerFlow.FlowRow[]>([]);
const roles = ref<Api.PartnerFlow.RoleOption[]>([]);

async function load() {
  if (scope.value === 'dual') {
    loadDual();
    return;
  }
  loading.value = true;
  try {
    const r = await fetchTasks({
      scope: scope.value,
      keyword: filters.keyword.trim() || undefined,
      flow_code: filters.flow_code || undefined,
      role_id: filters.role_id || undefined,
      purpose: filters.purpose || undefined,
      overdue: filters.overdue ? 1 : undefined,
      page: filters.page,
      page_size: 20,
    });
    rows.value = r.items;
    total.value = r.total;
    if (r.counts) counts.value = r.counts;
  } catch (e) {
    showPartnerError(e, '读取待办失败');
  } finally {
    loading.value = false;
  }
}

watch(scope, () => {
  filters.page = 1;
  selected.value = [];
  load();
});

function search() {
  filters.page = 1;
  load();
}

async function claim(row: Api.PartnerFlow.TaskRow) {
  try {
    await claimTask(row.id);
    ElMessage.success('已认领');
    load();
  } catch (e) {
    showPartnerError(e, '认领失败');
    load();
  }
}

async function release(row: Api.PartnerFlow.TaskRow) {
  try {
    await releaseTask(row.id);
    ElMessage.success('已释放回岗位池');
    load();
  } catch (e) {
    showPartnerError(e, '释放失败');
  }
}

// ---- 批量 ----
const batchProblem = computed(() => {
  const s = selected.value;
  if (!s.length) return '';
  const key = (r: Api.PartnerFlow.TaskRow) => `${r.flow_code}|${r.flow_version ?? ''}|${r.node_id}`;
  if (new Set(s.map(key)).size > 1) return '批量只能选同一流程的同一节点';
  if (s.some((r) => r.has_required_fields)) return '该节点有必填审核字段，不能批量';
  if (s.some((r) => r.claimed_by && !r.claimed_by_me)) return '选中的任务里有别人认领的';
  return '';
});

async function batch(action: 'approve' | 'reject') {
  if (batchProblem.value) {
    ElMessage.warning(batchProblem.value);
    return;
  }
  let comment = '';
  try {
    const r = await ElMessageBox.prompt(`对选中的 ${selected.value.length} 条${action === 'approve' ? '批量通过' : '批量驳回'}。`, action === 'approve' ? '批量通过' : '批量驳回', {
      inputPlaceholder: action === 'approve' ? '审核意见（可空）' : '驳回意见（必填，企业可见）',
      inputValidator: (v: string) => (action === 'reject' && !(v ?? '').trim() ? '请填写驳回意见' : true),
      type: action === 'approve' ? 'info' : 'warning',
    });
    comment = String((r as { value?: string }).value ?? '').trim();
  } catch {
    return;
  }
  try {
    const r = await batchActTasks(
      selected.value.map((x) => x.id),
      action,
      comment,
      newIdempotencyKey(),
    );
    // 按逐条结果提示：全部成功 / 部分失败（列出每条失败的申请号和原因）/ 全部失败（R3 P1-8）
    const failed = r.failed;
    if (!failed.length) {
      ElMessage.success(`批量处理完成，共 ${r.done} 条`);
    } else {
      const label = (id: Api.PartnerFlow.Id) => {
        const row = selected.value.find((x) => Number(x.id) === Number(id));
        return row?.instance_no ?? `任务 ${id}`;
      };
      const lines = failed.map((f) => `${label(f.id)}：${f.message}`).join('\n');
      ElMessageBox.alert(lines, r.done ? `成功 ${r.done} 条，失败 ${failed.length} 条` : `全部失败（${failed.length} 条）`, {
        type: r.done ? 'warning' : 'error',
        customStyle: { whiteSpace: 'pre-line' },
      }).catch(() => undefined);
    }
    selected.value = [];
    load();
  } catch (e) {
    showPartnerError(e, '批量处理失败');
  }
}

// ---- 双人复核 ----
const dualRows = ref<Api.PartnerFlow.Intervention[]>([]);
async function loadDual() {
  loading.value = true;
  try {
    dualRows.value = await fetchInterventions();
    counts.value = { ...counts.value, dual_pending: dualRows.value.length };
  } catch (e) {
    showPartnerError(e, '读取复核单失败');
  } finally {
    loading.value = false;
  }
}

async function decide(row: Api.PartnerFlow.Intervention, decision: 'approve' | 'reject') {
  if (row.requested_by_me) {
    ElMessage.warning('发起人不能复核自己的申请，请让另一位平台人员处理');
    return;
  }
  let comment = '';
  try {
    const r = await ElMessageBox.prompt(
      `${decision === 'approve' ? '同意执行' : '拒绝'}「${INTERVENE_OPS[row.op]?.label ?? row.op}」：${row.company_name ?? ''} ${row.instance_no}`,
      '双人复核',
      {
        inputPlaceholder: '复核意见',
        inputValidator: (v: string) => (decision === 'reject' && !(v ?? '').trim() ? '请填写拒绝理由' : true),
        type: 'warning',
      },
    );
    comment = String((r as { value?: string }).value ?? '').trim();
  } catch {
    return;
  }
  try {
    await decideIntervention(row.id, decision, comment);
    ElMessage.success(decision === 'approve' ? '已同意并执行' : '已拒绝');
    loadDual();
  } catch (e) {
    showPartnerError(e, '复核失败');
  }
}

// ---- 审核页 ----
const detail = computed(() => (typeof route.query.no === 'string' && route.query.no ? { no: route.query.no, task: (route.query.task as string) || null } : null));

function open(row: { instance_no: string; id?: Api.PartnerFlow.Id }) {
  router.push({ query: { ...route.query, no: row.instance_no, task: row.id !== undefined ? String(row.id) : undefined } });
}

function closeDetail() {
  router.replace({ query: { ...route.query, no: undefined, task: undefined } });
}

function onDone() {
  closeDetail();
  load();
}

onMounted(async () => {
  load();
  const [f, r] = await Promise.all([fetchFlows().catch(() => []), fetchRoleOptions().catch(() => [])]);
  flows.value = f;
  roles.value = r;
});
</script>

<template>
  <div class="ppr">
    <ElCard shadow="never">
      <div class="ppr-head">
        <div>
          <h1 class="ppr-title">申请审核</h1>
          <p class="ppr-sub">伙伴入驻、升降级、退出等申请的平台审核任务。岗位任务先认领后办理，认领 2 小时未办自动释放。</p>
        </div>
        <ElButton :icon="Refresh" :loading="loading" @click="load">刷新</ElButton>
      </div>

      <ElTabs v-model="scope">
        <ElTabPane name="mine">
          <template #label>
            <ElBadge :value="counts.mine ?? 0" :hidden="!counts.mine" :max="99">我的待办</ElBadge>
          </template>
        </ElTabPane>
        <ElTabPane name="post">
          <template #label>
            <ElBadge :value="counts.post ?? 0" :hidden="!counts.post" :max="99" type="info">岗位池</ElBadge>
          </template>
        </ElTabPane>
        <ElTabPane label="全部" name="all" />
        <ElTabPane name="dual">
          <template #label>
            <ElBadge :value="counts.dual_pending ?? 0" :hidden="!counts.dual_pending" :max="99" type="warning">双人复核</ElBadge>
          </template>
        </ElTabPane>
      </ElTabs>

      <template v-if="scope !== 'dual'">
        <div class="ppr-filters">
          <ElInput v-model="filters.keyword" :prefix-icon="Search" clearable placeholder="企业名 / 申请号" class="w-200px" @keyup.enter="search" @clear="search" />
          <ElSelect v-model="filters.flow_code" clearable filterable placeholder="流程" class="w-180px" @change="search">
            <ElOption v-for="f in flows" :key="f.flow_code" :value="f.flow_code" :label="f.name" />
          </ElSelect>
          <ElSelect v-model="filters.role_id" clearable placeholder="角色" class="w-140px" @change="search">
            <ElOption v-for="r in roles" :key="r.id" :value="String(r.id)" :label="r.name" />
          </ElSelect>
          <ElSelect v-model="filters.purpose" clearable placeholder="用途" class="w-120px" @change="search">
            <ElOption v-for="p in PURPOSE_OPTIONS" :key="p.value" :value="p.value" :label="p.label" />
          </ElSelect>
          <span class="ppr-switch">
            <ElSwitch v-model="filters.overdue" @change="search" />
            只看超时
            <ElTag v-if="counts.overdue" type="danger" size="small">{{ counts.overdue }}</ElTag>
          </span>
          <span class="flex-1" />
          <template v-if="selected.length">
            <span class="ppr-muted">已选 {{ selected.length }} 条</span>
            <ElButton type="primary" plain size="small" :disabled="Boolean(batchProblem)" @click="batch('approve')">批量通过</ElButton>
            <ElButton type="danger" plain size="small" :disabled="Boolean(batchProblem)" @click="batch('reject')">批量驳回</ElButton>
          </template>
        </div>
        <ElAlert v-if="batchProblem" type="warning" :title="batchProblem" :closable="false" show-icon class="mb-8px" />

        <ElTable v-loading="loading" :data="rows" border stripe @selection-change="(v: Api.PartnerFlow.TaskRow[]) => (selected = v)">
          <ElTableColumn type="selection" width="42" />
          <ElTableColumn label="企业" min-width="180">
            <template #default="{ row }">
              <div class="ppr-name">{{ row.company_name ?? '-' }}</div>
              <div class="ppr-muted">{{ row.instance_no }}</div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="申请" min-width="160">
            <template #default="{ row }">
              <ElTag size="small" effect="plain">{{ PURPOSES[row.purpose as Api.PartnerFlow.Purpose]?.label ?? row.purpose }}</ElTag>
              {{ row.role_name }}<span v-if="row.tier_name" class="ppr-muted"> · {{ row.tier_name }}</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="节点" min-width="140">
            <template #default="{ row }">
              {{ row.node_name }}
              <div class="ppr-muted">{{ row.flow_code }} v{{ row.flow_version }}</div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="岗位 / 认领" width="150">
            <template #default="{ row }">
              <div>{{ row.post_name ?? '指定人' }}</div>
              <div class="ppr-muted">{{ row.claimed_by_name ? `${row.claimed_by_me ? '我' : row.claimed_by_name} 已认领` : '未认领' }}</div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="截止" width="150">
            <template #default="{ row }">
              <span :class="{ 'ppr-overdue': row.overdue }">{{ formatTime(row.due_at) }}</span>
              <ElTag v-if="row.overdue" type="danger" size="small" class="ml-4px">超时</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="到达时间" width="140">
            <template #default="{ row }">{{ formatTime(row.created_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="160" fixed="right">
            <template #default="{ row }">
              <ElButton v-if="!row.claimed_by && row.post_name" link type="primary" @click="claim(row)">认领</ElButton>
              <ElButton v-if="row.claimed_by_me" link @click="release(row)">释放</ElButton>
              <ElButton link type="primary" @click="open(row)">{{ row.claimed_by_me || (!row.post_name && !row.claimed_by) ? '审核' : '查看' }}</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
        <div v-if="total > 20" class="ppr-pager">
          <ElPagination v-model:current-page="filters.page" :total="total" :page-size="20" layout="total, prev, pager, next" @current-change="load" />
        </div>
      </template>

      <template v-else>
        <ElAlert type="info" :closable="false" show-icon class="mb-10px" title="强制通过、强制终止、跳过缴费 / 考试节点需要第二位平台人员复核；发起人不能复核自己的申请。" />
        <ElTable v-loading="loading" :data="dualRows" border stripe>
          <ElTableColumn label="申请" min-width="200">
            <template #default="{ row }">
              <div class="ppr-name">{{ row.company_name ?? '-' }}</div>
              <ElButton link type="primary" size="small" @click="open({ instance_no: row.instance_no })">{{ row.instance_no }}</ElButton>
            </template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="140">
            <template #default="{ row }">
              <ElTag type="warning" size="small">{{ INTERVENE_OPS[row.op as Api.PartnerFlow.InterveneOp]?.label ?? row.op }}</ElTag>
              <div v-if="row.node_name" class="ppr-muted">{{ row.node_name }}</div>
            </template>
          </ElTableColumn>
          <ElTableColumn prop="reason" label="原因" min-width="200" show-overflow-tooltip />
          <ElTableColumn label="发起人" width="140">
            <template #default="{ row }">
              {{ row.requested_by_me ? '我' : row.requested_by_name }}
              <div class="ppr-muted">{{ formatTime(row.created_at) }}</div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="复核" width="150" fixed="right">
            <template #default="{ row }">
              <template v-if="row.requested_by_me">
                <span class="ppr-muted">等待他人复核</span>
              </template>
              <template v-else>
                <ElButton link type="primary" @click="decide(row, 'approve')">同意</ElButton>
                <ElButton link type="danger" @click="decide(row, 'reject')">拒绝</ElButton>
              </template>
            </template>
          </ElTableColumn>
        </ElTable>
      </template>
    </ElCard>

    <ElDrawer :model-value="Boolean(detail)" :title="`审核 · ${detail?.no ?? ''}`" size="86%" destroy-on-close @close="closeDetail">
      <ReviewDetail v-if="detail" :key="detail.no" :no="detail.no" :task-id="detail.task" @done="onDone" />
    </ElDrawer>
  </div>
</template>

<style scoped>
.ppr-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
}

.ppr-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: var(--el-text-color-primary);
}

.ppr-sub,
.ppr-muted {
  margin: 4px 0 0;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.ppr-filters {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  margin-bottom: 10px;
}

.ppr-switch {
  display: inline-flex;
  gap: 6px;
  align-items: center;
  font-size: 13px;
}

.ppr-name {
  font-weight: 500;
}

.ppr-overdue {
  color: var(--el-color-danger);
}

.ppr-pager {
  display: flex;
  justify-content: flex-end;
  margin-top: 12px;
}
</style>
