<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElSelect,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { AdminReviewPanel, type ReviewChange } from '@/components/admin-review';
import {
  type SupportGrant,
  type SupportPlatformSession,
  endSupportSessionById,
  enterSupportRequest,
  fetchCompanyGrants,
  fetchSupportSessions,
  submitSupportRequest,
  supportReviewApi,
} from '@/service/api/support-view';
import { formatSupportRemaining } from '@/components/support-view/support-session';

/**
 * 平台管理 → 企业客户 → 代查看（Y3；契约 product/24 Y3、07 §2.7）。
 *  1. 发起：选企业 → 选客户在「安全 → 平台协助授权」里生成的生效授权 → 写原因、时长 → 2FA 后提交；
 *  2. 待复核：另一位平台员工 2FA 后复核（X4 通用双审组件；不能复核自己的）；
 *  3. 我的申请：通过后申请人本人 2FA「进入」→ 新标签页只读打开客户企业控台（红色横幅 + 全屏水印 + 剩余时间）；
 *  4. 会话：进行中 / 全部会话，可强制结束。
 * 客户在授权页能看到每一次访问记录；撤销授权立即生效。
 */
defineOptions({ name: 'PlatformManageSupportView' });

const tab = ref('apply');
const reviewApi = supportReviewApi();

// ---- 发起
const companyId = ref<number | null>(null);
const grants = ref<SupportGrant[]>([]);
const grantsLoading = ref(false);
const grantsError = ref('');
const form = reactive({ grant_id: null as number | null, reason: '', minutes: 60 });
const submitting = ref(false);
const liveGrants = computed(() => grants.value.filter(g => g.effective_status === 'active'));

async function loadGrants() {
  grantsError.value = '';
  grants.value = [];
  form.grant_id = null;
  if (!companyId.value || companyId.value <= 0) return;
  grantsLoading.value = true;
  try {
    grants.value = (await fetchCompanyGrants(companyId.value)).items;
    form.grant_id = liveGrants.value[0]?.id ?? null;
    if (!liveGrants.value.length) grantsError.value = '该企业当前没有生效的授权：请客户超管在「安全 → 平台协助授权」里生成授权。';
  } catch (e) {
    grantsError.value = (e as Error).message || '授权加载失败';
  } finally {
    grantsLoading.value = false;
  }
}

async function submit() {
  if (!companyId.value || !form.grant_id) return;
  if (form.reason.trim().length < 4) {
    ElMessage.warning('请写明代查看原因（至少 4 个字）');
    return;
  }
  submitting.value = true;
  try {
    await submitSupportRequest({ company_id: companyId.value, grant_id: form.grant_id, reason: form.reason.trim(), minutes: form.minutes });
    ElMessage.success('已提交，等待另一位平台员工复核');
    form.reason = '';
    tab.value = 'mine';
    await loadMine();
  } catch (e) {
    ElMessage.error((e as Error).message || '提交失败');
  } finally {
    submitting.value = false;
  }
}

// ---- 我的申请
const mine = ref<ReviewChange[]>([]);
const mineLoading = ref(false);

async function loadMine() {
  mineLoading.value = true;
  try {
    mine.value = (await reviewApi.list('all', 50)).items.filter(c => c.requested_by_me);
  } catch (e) {
    ElMessage.error((e as Error).message || '加载失败');
  } finally {
    mineLoading.value = false;
  }
}

function enterUrl(code: string): string {
  const b = (import.meta.env.VITE_BASE_URL as string | undefined) || '/';
  return `${b.endsWith('/') ? b : `${b}/`}support-enter?code=${encodeURIComponent(code)}`;
}

/** 先同步开空白标签页（不被拦截），再 2FA 取进入码，最后把空白页导到 support-enter */
async function enter(c: ReviewChange) {
  const w = window.open('about:blank', '_blank');
  try {
    const r = await enterSupportRequest(Number(c.id));
    const url = enterUrl(r.code);
    if (w && !w.closed) {
      w.opener = null;
      w.location.replace(url);
    } else {
      await ElMessageBox.alert(`<a href="${url}" target="_blank" rel="noopener noreferrer">点此在新标签页进入</a>（60 秒内有效，只能用一次）`, '浏览器拦截了新标签页', {
        dangerouslyUseHTMLString: true,
        confirmButtonText: '关闭',
      }).catch(() => undefined);
    }
    await loadMine();
  } catch (e) {
    w?.close();
    ElMessage.error((e as Error).message || '进入失败');
  }
}

// ---- 会话
const sessionScope = ref<'mine' | 'live' | 'all'>('live');
const sessions = ref<SupportPlatformSession[]>([]);
const sessionsLoading = ref(false);

async function loadSessions() {
  sessionsLoading.value = true;
  try {
    sessions.value = (await fetchSupportSessions(sessionScope.value)).items;
  } catch (e) {
    ElMessage.error((e as Error).message || '加载失败');
  } finally {
    sessionsLoading.value = false;
  }
}

async function endSession(s: SupportPlatformSession) {
  try {
    await ElMessageBox.confirm(`结束会话 ${s.session_no}？员工的只读标签页会立即失效。`, '结束代查看', { type: 'warning' });
  } catch {
    return;
  }
  try {
    await endSupportSessionById(s.session_id);
    ElMessage.success('已结束');
    await loadSessions();
  } catch (e) {
    ElMessage.error((e as Error).message || '结束失败');
  }
}

function fmt(v: string | null | undefined): string {
  if (!v) return '—';
  const d = new Date(v);
  if (Number.isNaN(d.getTime())) return v;
  const p = (n: number) => String(n).padStart(2, '0');
  return `${p(d.getMonth() + 1)}-${p(d.getDate())} ${p(d.getHours())}:${p(d.getMinutes())}`;
}

const STATUS: Record<string, string> = { pending: '待复核', approved: '已通过', rejected: '已拒绝', withdrawn: '已撤回', cancelled: '已作废' };

function onTab(name: unknown) {
  if (name === 'mine') loadMine();
  if (name === 'sessions') loadSessions();
}

onMounted(loadMine);
</script>

<template>
  <div class="h-full overflow-auto p-4">
    <div class="mb-3">
      <div class="text-16px font-600">代查看</div>
      <div class="text-12px text-[var(--el-text-color-secondary)]">
        经客户授权后只读查看客户企业控台：发起与进入要本人二次验证，另一位员工复核；只读（只放查看接口），不能导出、不能下载附件原件；每个请求都记审计并对客户可见。
      </div>
    </div>
    <ElTabs v-model="tab" @tab-change="onTab">
      <ElTabPane label="发起" name="apply">
        <ElForm label-width="96px" class="max-w-720px" @submit.prevent>
          <ElFormItem label="企业 ID">
            <ElInputNumber v-model="companyId" :min="1" :controls="false" class="w-200px" />
            <ElButton class="ml-2" :loading="grantsLoading" @click="loadGrants">查授权</ElButton>
          </ElFormItem>
          <ElAlert v-if="grantsError" type="warning" :title="grantsError" :closable="false" class="mb-3" />
          <template v-if="liveGrants.length">
            <ElFormItem label="客户授权">
              <ElSelect v-model="form.grant_id" class="w-full">
                <ElOption
                  v-for="g in liveGrants"
                  :key="g.id"
                  :value="g.id"
                  :label="`${g.grant_no} · 剩余 ${formatSupportRemaining(g.remaining_seconds * 1000)}${g.ticket_no ? ` · 工单 ${g.ticket_no}` : ''}`"
                />
              </ElSelect>
            </ElFormItem>
            <ElFormItem label="时长（分钟）">
              <ElInputNumber v-model="form.minutes" :min="15" :max="240" :step="15" />
              <span class="ml-2 text-12px text-[var(--el-text-color-secondary)]">不会超过客户授权的到期时间</span>
            </ElFormItem>
            <ElFormItem label="原因">
              <ElInput v-model="form.reason" type="textarea" :rows="3" maxlength="500" show-word-limit placeholder="工单号与要排查的问题" />
            </ElFormItem>
            <ElFormItem>
              <ElButton type="primary" :loading="submitting" @click="submit">提交（需二次验证）</ElButton>
            </ElFormItem>
          </template>
        </ElForm>
      </ElTabPane>
      <ElTabPane label="待复核" name="review">
        <AdminReviewPanel :api="reviewApi" title="待复核的代查看申请" empty-text="没有待复核的代查看申请" @changed="loadMine" />
      </ElTabPane>
      <ElTabPane label="我的申请" name="mine">
        <ElEmpty v-if="!mineLoading && mine.length === 0" description="还没有代查看申请" :image-size="60" />
        <ElTable v-else v-loading="mineLoading" :data="mine" size="small">
          <ElTableColumn label="申请" min-width="240">
            <template #default="{ row }">{{ row.title }}</template>
          </ElTableColumn>
          <ElTableColumn label="原因" prop="note" min-width="200" show-overflow-tooltip />
          <ElTableColumn label="状态" width="100">
            <template #default="{ row }">{{ STATUS[row.status] || row.status }}</template>
          </ElTableColumn>
          <ElTableColumn label="复核" width="140">
            <template #default="{ row }">{{ row.reviewed_by_name || '—' }}</template>
          </ElTableColumn>
          <ElTableColumn label="" width="160">
            <template #default="{ row }">
              <ElButton v-if="row.meta.can_enter" type="danger" size="small" @click="enter(row)">进入（需二次验证）</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </ElTabPane>
      <ElTabPane label="会话" name="sessions">
        <div class="mb-2 flex items-center gap-8px">
          <ElSelect v-model="sessionScope" class="w-160px" @change="loadSessions">
            <ElOption value="live" label="进行中（全部员工）" />
            <ElOption value="mine" label="我的" />
            <ElOption value="all" label="全部" />
          </ElSelect>
          <ElButton @click="loadSessions">刷新</ElButton>
        </div>
        <ElTable v-loading="sessionsLoading" :data="sessions" size="small" empty-text="暂无会话">
          <ElTableColumn label="会话" prop="session_no" width="170" />
          <ElTableColumn label="企业" width="100">
            <template #default="{ row }">{{ row.company_id }}</template>
          </ElTableColumn>
          <ElTableColumn label="员工" prop="staff_name" width="120" />
          <ElTableColumn label="开始" width="120">
            <template #default="{ row }">{{ fmt(row.issued_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" min-width="180">
            <template #default="{ row }">
              <ElTag v-if="row.live" type="danger" size="small">进行中 · 剩余 {{ formatSupportRemaining(row.remaining_seconds * 1000) }}</ElTag>
              <span v-else>{{ fmt(row.ended_at || row.expires_at) }} {{ row.end_reason || '' }}</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="" width="100">
            <template #default="{ row }">
              <ElButton v-if="row.live" link type="danger" @click="endSession(row)">结束</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </ElTabPane>
    </ElTabs>
  </div>
</template>
