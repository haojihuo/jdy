<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDescriptions,
  ElDescriptionsItem,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElPagination,
  ElRadioButton,
  ElRadioGroup,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import {
  type SupportAccessRow,
  type SupportGrant,
  createTenantGrant,
  fetchTenantAccessLog,
  fetchTenantOverview,
  revokeTenantGrant,
} from '@/service/api/support-view';
import { formatSupportRemaining } from '@/components/support-view/support-session';

/**
 * 安全 → 平台协助授权（Y3，企业超管；契约 product/24 Y3、07 §2.7）。
 *  - 生成授权：时长 15 分钟–4 小时，范围固定「只读」（不能改、不能导出、不能下载附件原件），可填工单号与说明；同时只有一张生效授权；
 *  - 撤销：立即生效，平台员工正在进行的代查看下一次请求就失效；
 *  - 平台员工发起代查看还要他本人 2FA + 另一位平台员工复核；本页列出每张授权下的申请与会话（员工只显示「平台客服 张*」）；
 *  - 访问记录：会话里的每一次请求（时间、员工、页面接口、结果），来自日志中心（side=support）。
 */
defineOptions({ name: 'OrgSecuritySupportGrants' });

const MINUTES = [15, 30, 60, 120, 240];
const loading = ref(false);
const error = ref('');
const items = ref<SupportGrant[]>([]);
const active = ref<SupportGrant | null>(null);
const limits = ref({ min_minutes: 15, max_minutes: 240 });
const form = reactive({ minutes: 60, ticket_no: '', note: '' });
const creating = ref(false);
const now = ref(Date.now());
let timer: number | undefined;

const log = reactive({ items: [] as SupportAccessRow[], total: 0, page: 1, per_page: 20, session_id: null as number | null, loading: false, error: '' });

const activeRemaining = computed(() => {
  if (!active.value?.expires_at) return '';
  return formatSupportRemaining(Date.parse(active.value.expires_at) - now.value);
});
const minuteOptions = computed(() => MINUTES.filter(m => m >= limits.value.min_minutes && m <= limits.value.max_minutes));

const STATUS: Record<string, { label: string; type: 'success' | 'info' | 'warning' | 'danger' }> = {
  active: { label: '生效中', type: 'success' },
  expired: { label: '已到期', type: 'info' },
  revoked: { label: '已撤销', type: 'danger' },
};
const REQ_STATUS: Record<string, string> = { pending: '待平台复核', approved: '已通过', rejected: '已拒绝', withdrawn: '已撤回', cancelled: '已作废' };

function fmt(v: string | null | undefined): string {
  if (!v) return '—';
  const d = new Date(v);
  if (Number.isNaN(d.getTime())) return v;
  const p = (n: number) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}:${p(d.getSeconds())}`;
}

async function load() {
  loading.value = true;
  error.value = '';
  try {
    const r = await fetchTenantOverview();
    items.value = r.items;
    active.value = r.active;
    limits.value = r.limits;
  } catch (e) {
    error.value = (e as Error).message || '加载失败';
  } finally {
    loading.value = false;
  }
}

async function loadLog() {
  log.loading = true;
  log.error = '';
  try {
    const r = await fetchTenantAccessLog({ page: log.page, per_page: log.per_page, session_id: log.session_id });
    log.items = r.items;
    log.total = r.total;
  } catch (e) {
    log.error = (e as Error).message || '访问记录加载失败';
  } finally {
    log.loading = false;
  }
}

async function create() {
  try {
    await ElMessageBox.confirm(
      `授权后 ${form.minutes} 分钟内，平台员工经另一位员工复核后可只读查看本企业的数据（不能修改、导出或下载附件），每次访问都会记录在本页。`,
      '确认授权平台协助',
      { confirmButtonText: '授权', cancelButtonText: '取消', type: 'warning' },
    );
  } catch {
    return;
  }
  creating.value = true;
  try {
    await createTenantGrant({ minutes: form.minutes, ticket_no: form.ticket_no.trim() || undefined, note: form.note.trim() || undefined });
    ElMessage.success('已授权');
    form.ticket_no = '';
    form.note = '';
    await load();
  } catch (e) {
    ElMessage.error((e as Error).message || '授权失败');
  } finally {
    creating.value = false;
  }
}

async function revoke(g: SupportGrant) {
  let reason = '';
  try {
    const r = await ElMessageBox.prompt('撤销立即生效，正在进行的代查看会马上失效。可填写原因（选填）。', '撤销授权', {
      confirmButtonText: '撤销',
      cancelButtonText: '取消',
      inputPlaceholder: '原因（选填）',
      type: 'warning',
    });
    reason = String(r.value ?? '').trim();
  } catch {
    return;
  }
  try {
    const r = await revokeTenantGrant(g.id, reason || undefined);
    ElMessage.success(r.ended_sessions.length ? `已撤销，结束了 ${r.ended_sessions.length} 个进行中的会话` : '已撤销');
    await load();
    await loadLog();
  } catch (e) {
    ElMessage.error((e as Error).message || '撤销失败');
  }
}

function showLogOf(sessionId: number | null) {
  log.session_id = sessionId;
  log.page = 1;
  loadLog();
}

onMounted(() => {
  load();
  loadLog();
  timer = window.setInterval(() => {
    now.value = Date.now();
  }, 30_000);
});
onBeforeUnmount(() => {
  if (timer) window.clearInterval(timer);
});
</script>

<template>
  <div class="h-full overflow-auto p-4">
    <div class="mb-3">
      <div class="text-16px font-600">平台协助授权</div>
      <div class="text-12px text-[var(--el-text-color-secondary)]">
        需要平台客服帮您排查问题时，在这里生成限时授权。授权只读、最长 4 小时、随时可撤销；平台员工进入前还要通过二次验证和另一位员工复核，每一次访问都记录在下方。
      </div>
    </div>
    <ElAlert v-if="error" type="error" :title="error" :closable="false" class="mb-3" />

    <div v-loading="loading" class="sv-card mb-4">
      <template v-if="active">
        <div class="mb-2 flex items-center gap-8px">
          <ElTag type="success">生效中</ElTag>
          <span class="font-600">授权 {{ active.grant_no }}</span>
          <span class="text-12px text-[var(--el-text-color-secondary)]">剩余 {{ activeRemaining }}</span>
          <div class="flex-1" />
          <ElButton type="danger" plain size="small" @click="revoke(active)">撤销授权</ElButton>
        </div>
        <ElDescriptions :column="3" size="small" border>
          <ElDescriptionsItem label="范围">只读（不能修改、导出、下载附件原件）</ElDescriptionsItem>
          <ElDescriptionsItem label="时长">{{ active.minutes }} 分钟</ElDescriptionsItem>
          <ElDescriptionsItem label="到期">{{ fmt(active.expires_at) }}</ElDescriptionsItem>
          <ElDescriptionsItem label="工单号">{{ active.ticket_no || '—' }}</ElDescriptionsItem>
          <ElDescriptionsItem label="说明" :span="2">{{ active.note || '—' }}</ElDescriptionsItem>
        </ElDescriptions>
      </template>
      <template v-else>
        <div class="mb-2 font-600">生成新的授权</div>
        <ElForm label-width="90px" size="default" @submit.prevent>
          <ElFormItem label="授权时长">
            <ElRadioGroup v-model="form.minutes">
              <ElRadioButton v-for="m in minuteOptions" :key="m" :value="m">{{ m >= 60 ? `${m / 60} 小时` : `${m} 分钟` }}</ElRadioButton>
            </ElRadioGroup>
          </ElFormItem>
          <ElFormItem label="范围">
            <ElTag type="info">只读</ElTag>
            <span class="ml-2 text-12px text-[var(--el-text-color-secondary)]">不能新增、修改、删除、提交、导出，也不能下载附件原件</span>
          </ElFormItem>
          <ElFormItem label="工单号">
            <ElInput v-model="form.ticket_no" maxlength="64" placeholder="选填：客服给您的工单号" class="max-w-320px" />
          </ElFormItem>
          <ElFormItem label="说明">
            <ElInput v-model="form.note" maxlength="200" show-word-limit placeholder="选填：需要协助的问题" class="max-w-520px" />
          </ElFormItem>
          <ElFormItem>
            <ElButton type="primary" :loading="creating" @click="create">授权平台协助</ElButton>
          </ElFormItem>
        </ElForm>
      </template>
    </div>

    <div class="mb-2 font-600">授权与会话记录</div>
    <ElEmpty v-if="!loading && items.length === 0" description="还没有授权过平台协助" :image-size="60" />
    <div v-for="g in items" :key="g.id" class="sv-card mb-3">
      <div class="mb-2 flex flex-wrap items-center gap-8px">
        <ElTag size="small" :type="STATUS[g.effective_status]?.type || 'info'">{{ STATUS[g.effective_status]?.label || g.effective_status }}</ElTag>
        <span class="font-600">{{ g.grant_no }}</span>
        <span class="text-12px text-[var(--el-text-color-secondary)]">
          {{ fmt(g.created_at) }} 授权 {{ g.minutes }} 分钟 · 到期 {{ fmt(g.expires_at) }}
          <template v-if="g.revoked_at">· {{ fmt(g.revoked_at) }} 撤销{{ g.revoke_reason ? `（${g.revoke_reason}）` : '' }}</template>
        </span>
      </div>
      <ElTable v-if="g.requests && g.requests.length" :data="g.requests" size="small" class="mb-2">
        <ElTableColumn label="申请" prop="request_no" width="170" />
        <ElTableColumn label="平台员工" prop="staff_display" width="130" />
        <ElTableColumn label="原因" prop="reason" min-width="200" show-overflow-tooltip />
        <ElTableColumn label="时长" width="90">
          <template #default="{ row }">{{ row.minutes }} 分钟</template>
        </ElTableColumn>
        <ElTableColumn label="状态" width="110">
          <template #default="{ row }">{{ REQ_STATUS[row.status] || row.status }}</template>
        </ElTableColumn>
        <ElTableColumn label="申请时间" width="170">
          <template #default="{ row }">{{ fmt(row.requested_at) }}</template>
        </ElTableColumn>
      </ElTable>
      <ElTable v-if="g.sessions && g.sessions.length" :data="g.sessions" size="small">
        <ElTableColumn label="会话" prop="session_no" width="170" />
        <ElTableColumn label="平台员工" prop="staff_display" width="130" />
        <ElTableColumn label="开始" width="170">
          <template #default="{ row }">{{ fmt(row.issued_at) }}</template>
        </ElTableColumn>
        <ElTableColumn label="结束" min-width="200">
          <template #default="{ row }">
            <ElTag v-if="row.live" size="small" type="danger">进行中</ElTag>
            <template v-else>{{ fmt(row.ended_at || row.expires_at) }} {{ row.end_reason_text || '' }}</template>
          </template>
        </ElTableColumn>
        <ElTableColumn label="" width="110">
          <template #default="{ row }">
            <ElButton link type="primary" @click="showLogOf(row.id)">访问记录</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
    </div>

    <div class="mb-2 mt-4 flex items-center gap-8px">
      <span class="font-600">访问记录</span>
      <ElTag v-if="log.session_id" closable size="small" @close="showLogOf(null)">只看会话 #{{ log.session_id }}</ElTag>
      <div class="flex-1" />
      <ElButton size="small" @click="loadLog">刷新</ElButton>
    </div>
    <ElAlert v-if="log.error" type="warning" :title="log.error" :closable="false" class="mb-2" />
    <ElTable v-loading="log.loading" :data="log.items" size="small" empty-text="暂无访问记录">
      <ElTableColumn label="时间" prop="at" width="180" />
      <ElTableColumn label="平台员工" prop="staff" width="130" />
      <ElTableColumn label="会话" prop="session_no" width="170" />
      <ElTableColumn label="请求" min-width="280">
        <template #default="{ row }">
          <span class="font-mono text-12px">{{ row.method }} {{ row.route }}</span>
        </template>
      </ElTableColumn>
      <ElTableColumn label="结果" width="150">
        <template #default="{ row }">
          <ElTag size="small" :type="row.result === 'success' ? 'success' : row.result === 'denied' ? 'warning' : 'danger'">
            {{ row.result === 'success' ? '已查看' : row.result === 'denied' ? '已拦截' : '失败' }}
          </ElTag>
          <span v-if="row.error_code" class="ml-1 text-11px text-[var(--el-text-color-secondary)]">{{ row.error_code }}</span>
        </template>
      </ElTableColumn>
    </ElTable>
    <ElPagination
      v-if="log.total > log.per_page"
      v-model:current-page="log.page"
      class="mt-2"
      layout="prev, pager, next, total"
      :page-size="log.per_page"
      :total="log.total"
      @current-change="loadLog"
    />
  </div>
</template>

<style scoped>
.sv-card {
  padding: 12px 16px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 8px;
  background: var(--el-bg-color);
}
</style>
