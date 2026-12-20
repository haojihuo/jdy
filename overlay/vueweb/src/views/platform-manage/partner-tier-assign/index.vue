<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import {
  ElButton,
  ElCheckbox,
  ElDialog,
  ElDrawer,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElSelect,
  ElSkeleton,
  ElTable,
  ElTableColumn,
  ElTag,
  ElTimeline,
  ElTimelineItem,
} from 'element-plus';
import { Refresh, Search } from '@element-plus/icons-vue';
import { formatDate, formatDateTime } from '@/components/billing/billing-format';
import { handlePartnerError } from '@/components/partner';
import { approveAdminReview, rejectAdminReview } from '@/service/api/partner-core';
import {
  TIER_ACTIONS,
  TIER_TAG,
  type Tier,
  type TierAdminRequest,
  type TierPartnerDetail,
  type TierPartnerRow,
  assignTier,
  evaluateTier,
  fetchTierPartner,
  fetchTierPartners,
  fetchTierRequests,
} from '@/service/api/partner-tier';

/**
 * 平台端「手工指定合作等级」（routeKey platform-manage_partner-tier-assign；服务商体系 V2 product/20 §1.2）。
 *   - 指定某个等级 = 立即生效并作为保底（计数更高时照常晋级；月度复核不会降到保底以下）；
 *   - 「恢复自动」= 取消保底，回到按有效推广组织数定级（需要降级时照常先通知、宽限）；
 *   - 原因必填；发起后需另一位平台管理员复核才执行（双人审核），全程记审计与等级时间线。
 */
defineOptions({ name: 'PlatformManagePartnerTierAssign' });

const loading = ref(false);
const rows = ref<TierPartnerRow[]>([]);
const total = ref(0);
const tiers = ref<Tier[]>([]);
const q = reactive({ keyword: '', tier_code: '', pending_only: false, manual_only: false, page: 1, per_page: 20 });
const pending = ref<TierAdminRequest[]>([]);

async function load() {
  loading.value = true;
  try {
    const [list, reqs] = await Promise.all([
      fetchTierPartners({
        keyword: q.keyword.trim() || undefined,
        tier_code: q.tier_code || undefined,
        pending_only: q.pending_only ? 1 : 0,
        manual_only: q.manual_only ? 1 : 0,
        page: q.page,
        per_page: q.per_page,
      }),
      fetchTierRequests('PENDING'),
    ]);
    rows.value = list.items;
    total.value = list.total;
    tiers.value = list.tiers;
    pending.value = reqs.items.filter((r) => r.action === 'TIER_ASSIGN');
  } catch (e) {
    handlePartnerError(e, '伙伴等级加载失败');
  } finally {
    loading.value = false;
  }
}

function search() {
  q.page = 1;
  load();
}

onMounted(load);

function tierName(code?: string | null) {
  if (!code) return '—';
  if (code === 'AUTO') return '恢复自动';
  return tiers.value.find((t) => t.code === code)?.name ?? code;
}

// ---------------------------------------------------------------- 指定
const dlg = reactive({ visible: false, saving: false, row: null as TierPartnerRow | null, tier: '', reason: '' });

function openAssign(r: TierPartnerRow) {
  dlg.row = r;
  dlg.tier = r.floor_tier_code ?? r.tier_code ?? '';
  dlg.reason = '';
  dlg.visible = true;
}

async function submitAssign() {
  const r = dlg.row;
  if (!r) return;
  if (!dlg.tier) {
    ElMessage.warning('请选择等级');
    return;
  }
  if (!dlg.reason.trim()) {
    ElMessage.warning('请填写原因');
    return;
  }
  dlg.saving = true;
  try {
    await assignTier(r.subject_id, dlg.tier, dlg.reason.trim());
    dlg.visible = false;
    ElMessage.success('已提交，另一位平台管理员复核后生效');
    load();
  } catch (e) {
    handlePartnerError(e, '提交失败');
  } finally {
    dlg.saving = false;
  }
}

async function evaluate(r: TierPartnerRow) {
  try {
    const res = await evaluateTier(r.subject_id);
    ElMessage.success(`复核完成：${String(res.result?.result ?? '')}`);
    load();
  } catch (e) {
    handlePartnerError(e, '复核失败');
  }
}

// ---------------------------------------------------------------- 复核
async function approve(req: TierAdminRequest) {
  try {
    await ElMessageBox.confirm(
      `确认把「${req.payload?.subject_id ?? req.target_id}」的等级指定为「${tierName(req.payload?.tier_code)}」？`,
      '复核',
      { type: 'warning' },
    );
  } catch {
    return;
  }
  try {
    await approveAdminReview(req.id);
    ElMessage.success('已通过并生效');
    load();
  } catch (e) {
    handlePartnerError(e, '复核失败（发起人不能复核自己的申请）');
  }
}

async function reject(req: TierAdminRequest) {
  let reason = '';
  try {
    const r = (await ElMessageBox.prompt('驳回原因', '驳回', { inputValidator: (v: string) => Boolean(v && v.trim()) || '请填写原因' })) as { value?: string };
    reason = String(r.value ?? '');
  } catch {
    return;
  }
  try {
    await rejectAdminReview(req.id, reason);
    ElMessage.success('已驳回');
    load();
  } catch (e) {
    handlePartnerError(e, '驳回失败');
  }
}

// ---------------------------------------------------------------- 详情
const drawer = reactive({ visible: false, loading: false, data: null as TierPartnerDetail | null });

async function openDetail(r: TierPartnerRow) {
  drawer.visible = true;
  drawer.loading = true;
  drawer.data = null;
  try {
    drawer.data = await fetchTierPartner(r.subject_id);
  } catch (e) {
    handlePartnerError(e, '详情加载失败');
  } finally {
    drawer.loading = false;
  }
}
</script>

<template>
  <div class="pp-page">
    <header class="pp-head">
      <div>
        <h2>手工指定合作等级</h2>
        <p>指定的等级立即生效并作为保底；恢复自动后按有效推广组织数定级。原因必填，另一位平台管理员复核后才执行。</p>
      </div>
      <div class="pp-head__actions">
        <ElButton :icon="Refresh" :loading="loading" @click="load">刷新</ElButton>
      </div>
    </header>

    <section v-if="pending.length" class="pp-card">
      <div class="pp-card__head">
        <h3 class="pp-card__title">待复核 <ElTag type="danger" size="small" round>{{ pending.length }}</ElTag></h3>
      </div>
      <ElTable :data="pending" size="small">
        <ElTableColumn label="主体" width="120">
          <template #default="{ row }">#{{ row.payload?.subject_id ?? row.target_id }}</template>
        </ElTableColumn>
        <ElTableColumn label="变更" min-width="200">
          <template #default="{ row }">{{ tierName(row.payload?.from_code) }} → {{ tierName(row.payload?.tier_code) }}</template>
        </ElTableColumn>
        <ElTableColumn prop="reason" label="原因" min-width="180" />
        <ElTableColumn label="发起人" width="90">
          <template #default="{ row }">{{ row.requested_by }}</template>
        </ElTableColumn>
        <ElTableColumn label="发起时间" width="160">
          <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
        </ElTableColumn>
        <ElTableColumn label="操作" width="130" fixed="right">
          <template #default="{ row }">
            <ElButton link type="primary" size="small" @click="approve(row)">通过</ElButton>
            <ElButton link type="danger" size="small" @click="reject(row)">驳回</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
    </section>

    <section class="pp-card">
      <div class="pt-filter">
        <ElInput v-model="q.keyword" placeholder="伙伴名称 / 企业 ID / 主体 ID" clearable style="width: 240px" @keyup.enter="search" />
        <ElSelect v-model="q.tier_code" placeholder="全部等级" clearable style="width: 150px" @change="search">
          <ElOption v-for="t in tiers" :key="t.code" :label="t.name" :value="t.code" />
        </ElSelect>
        <ElCheckbox v-model="q.pending_only" @change="search">待生效降级</ElCheckbox>
        <ElCheckbox v-model="q.manual_only" @change="search">平台指定保底</ElCheckbox>
        <ElButton type="primary" :icon="Search" @click="search">查询</ElButton>
      </div>
      <ElSkeleton v-if="loading && !rows.length" :rows="6" animated />
      <ElEmpty v-else-if="!rows.length" description="暂无合作伙伴" />
      <ElTable v-else :data="rows" size="small">
        <ElTableColumn label="伙伴" min-width="200">
          <template #default="{ row }">
            <div>{{ row.display_name || `主体 ${row.subject_id}` }}</div>
            <small class="pp-muted">主体 {{ row.subject_id }}<template v-if="row.company_id"> · 企业 {{ row.company_id }}</template></small>
          </template>
        </ElTableColumn>
        <ElTableColumn label="当前等级" width="130">
          <template #default="{ row }">
            <ElTag v-if="row.tier_code" :type="TIER_TAG[row.tier_code] ?? 'info'" effect="dark" round size="small">{{ row.tier_name }}</ElTag>
            <span v-else class="pp-muted">未定级</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="有效推广组织" width="120" prop="effective_clients" />
        <ElTableColumn label="自动等级 / 保底" width="160">
          <template #default="{ row }">{{ tierName(row.auto_tier_code) }} / {{ row.floor_tier_code ? tierName(row.floor_tier_code) : '—' }}</template>
        </ElTableColumn>
        <ElTableColumn label="待生效降级" width="170">
          <template #default="{ row }">
            <template v-if="row.pending_tier_code">{{ tierName(row.pending_tier_code) }}（{{ formatDate(row.pending_effective_at) }}）</template>
            <span v-else class="pp-muted">—</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="身份状态" width="100" prop="status" />
        <ElTableColumn label="操作" width="200" fixed="right">
          <template #default="{ row }">
            <ElButton link type="primary" size="small" :disabled="Boolean(row.pending_request_id)" @click="openAssign(row)">
              {{ row.pending_request_id ? '待复核' : '指定等级' }}
            </ElButton>
            <ElButton link size="small" @click="evaluate(row)">立即复核</ElButton>
            <ElButton link size="small" @click="openDetail(row)">时间线</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
      <ElPagination
        v-if="total > q.per_page"
        v-model:current-page="q.page"
        class="mt-12px"
        layout="total, prev, pager, next"
        :total="total"
        :page-size="q.per_page"
        @current-change="load"
      />
    </section>

    <ElDialog v-model="dlg.visible" title="指定合作等级" width="480px" append-to-body>
      <ElForm label-width="90px">
        <ElFormItem label="伙伴">{{ dlg.row?.display_name }}（当前 {{ tierName(dlg.row?.tier_code) }}）</ElFormItem>
        <ElFormItem label="等级" required>
          <ElSelect v-model="dlg.tier" style="width: 220px">
            <ElOption v-for="t in tiers" :key="t.code" :label="`${t.name}（保底）`" :value="t.code" />
            <ElOption label="恢复自动（取消保底）" value="AUTO" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="原因" required>
          <ElInput v-model="dlg.reason" type="textarea" :rows="3" maxlength="255" placeholder="例如：战略合作协议约定、纠正计数异常" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="dlg.visible = false">取消</ElButton>
        <ElButton type="primary" :loading="dlg.saving" @click="submitAssign">提交复核</ElButton>
      </template>
    </ElDialog>

    <ElDrawer v-model="drawer.visible" title="等级时间线" size="460px" append-to-body>
      <ElSkeleton v-if="drawer.loading" :rows="6" animated />
      <template v-else-if="drawer.data">
        <p>
          {{ drawer.data.subject.display_name }} · 当前
          <ElTag v-if="drawer.data.tier" :type="TIER_TAG[drawer.data.tier.code] ?? 'info'" size="small">{{ drawer.data.tier.name }}</ElTag>
          · 有效推广组织 {{ drawer.data.effective_clients ?? 0 }} 家
        </p>
        <ElEmpty v-if="!drawer.data.history?.length" description="暂无记录" />
        <ElTimeline v-else>
          <ElTimelineItem v-for="(h, i) in drawer.data.history" :key="i" :timestamp="formatDateTime(h.effective_at || h.created_at)">
            <b>{{ TIER_ACTIONS[h.action] ?? h.action }}</b>
            <span v-if="h.from_code || h.to_code">：{{ tierName(h.from_code) }} → {{ tierName(h.to_code) }}</span>
            <div class="pp-muted">{{ h.reason }}<template v-if="h.reviewed_by">（发起 {{ h.requested_by }} / 复核 {{ h.reviewed_by }}）</template></div>
          </ElTimelineItem>
        </ElTimeline>
      </template>
    </ElDrawer>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss';

.pt-filter {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
  margin-bottom: 12px;
}
</style>
