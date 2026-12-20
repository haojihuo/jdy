<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElDatePicker,
  ElDescriptions,
  ElDescriptionsItem,
  ElDialog,
  ElDrawer,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElOption,
  ElPagination,
  ElProgress,
  ElSelect,
  ElSwitch,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { Refresh, Search } from '@element-plus/icons-vue';
import type { BillingCompanyBrief, BillingCompanyDetail, BillingEdition, BillingMeter } from '@/service/api/billing-admin';
import {
  EDITION_LABELS,
  FEATURE_LABELS,
  METER_TYPE_LABELS,
  SUBSCRIPTION_STATUS,
  assignSubscription,
  fetchCompanies,
  fetchCompanyDetail,
  fetchEditions,
  fetchMeters,
  formatCents,
  formatDate,
  formatLimit,
  formatMicros,
  formatTime,
  grantQuota,
  statusMeta,
} from '@/service/api/billing-admin';
import { jdy2ErrorMessage } from '@/utils/jdy2-error-message';

/**
 * 平台管理 → 企业费用（契约 §5.4 /admin/companies*）。
 *
 * 列表按名称 / ID 搜；点进抽屉看订阅、钱包、各计量项用量、赠送与资源包。
 * 两个写操作：
 *   - 指派版本和到期（含不对外售卖的 INTERNAL；「永不过期」= expires_at 传 null），会同步写回上游 companies.plan_id（A 包负责）；
 *   - 赠送额度（某计量项 + 数量 + 有效期）。
 * 两个都要填原因，billing 记审计日志（§6）。调账 / 入账 / 退款走「财务审核」页的双人流程，不在这里做。
 */
defineOptions({ name: 'PlatformManageBillingCompanies' });

const loading = ref(false);
const rows = ref<BillingCompanyBrief[]>([]);
const total = ref(0);
const page = ref(1);
const pageSize = ref(20);
const keyword = ref('');

const editions = ref<BillingEdition[]>([]);
const meters = ref<BillingMeter[]>([]);

const meterInfo = (key: string) => meters.value.find((m) => m.key === key);
const editionName = (code: string | null | undefined) =>
  (code && (editions.value.find((e) => e.code === code)?.name ?? EDITION_LABELS[code])) || code || '-';

async function loadList() {
  loading.value = true;
  try {
    const res = await fetchCompanies({ keyword: keyword.value.trim() || undefined, page: page.value, per_page: pageSize.value });
    rows.value = res.items;
    total.value = res.total;
  } catch (err) {
    ElMessage.error(jdy2ErrorMessage(err, '加载企业列表失败'));
  } finally {
    loading.value = false;
  }
}

function search() {
  page.value = 1;
  void loadList();
}

async function loadCatalog() {
  try {
    const [e, m] = await Promise.all([fetchEditions(), fetchMeters()]);
    editions.value = e;
    meters.value = m;
  } catch {
    // 目录只用来显示名称和下拉，失败不挡列表（列表本身会报错）
  }
}

// ---------------- 详情抽屉 ----------------

const drawer = reactive({
  visible: false,
  loading: false,
  companyId: 0,
  tab: 'usage',
  detail: null as BillingCompanyDetail | null,
});

async function openDetail(row: BillingCompanyBrief) {
  drawer.companyId = row.company_id;
  drawer.visible = true;
  drawer.tab = 'usage';
  await reloadDetail();
}

async function reloadDetail() {
  drawer.loading = true;
  try {
    drawer.detail = await fetchCompanyDetail(drawer.companyId);
  } catch (err) {
    drawer.detail = null;
    ElMessage.error(jdy2ErrorMessage(err, '加载企业详情失败'));
  } finally {
    drawer.loading = false;
  }
}

const usageRows = computed(() => {
  const m = drawer.detail?.meters ?? {};
  return Object.entries(m)
    .filter(([, v]) => v.type !== 'FEATURE')
    .map(([key, v]) => {
      const info = meterInfo(key);
      const limit = Number(v.limit);
      const used = v.used === null || v.used === undefined ? null : Number(v.used);
      const percent = limit > 0 && used !== null ? Math.min(100, Math.round((used / limit) * 100)) : 0;
      return {
        key,
        name: v.name ?? info?.name ?? key,
        type: v.type,
        unit: v.unit ?? info?.unit ?? '',
        limit,
        used,
        percent,
      };
    })
    .sort((a, b) => (meterInfo(a.key)?.sort_order ?? 0) - (meterInfo(b.key)?.sort_order ?? 0));
});

const featureRows = computed(() =>
  Object.entries(drawer.detail?.features ?? {}).map(([key, v]) => ({
    key,
    name: meterInfo(key)?.name ?? FEATURE_LABELS[key] ?? key,
    on: Number(v) === 1,
  })),
);

function progressStatus(p: number): '' | 'warning' | 'exception' {
  if (p >= 100) return 'exception';
  if (p >= 80) return 'warning';
  return '';
}

// ---------------- 指派版本 ----------------

const assign = reactive({
  visible: false,
  saving: false,
  form: { edition_code: '', never: false, expires_at: '' as string, reason: '' },
});

function openAssign() {
  const sub = drawer.detail?.subscription;
  assign.form.edition_code = sub?.edition_code ?? '';
  assign.form.never = !sub?.expires_at && sub?.edition_code === 'INTERNAL';
  assign.form.expires_at = sub?.expires_at ? formatDate(sub.expires_at) : '';
  assign.form.reason = '';
  assign.visible = true;
}

function onAssignEditionChange(code: string) {
  // INTERNAL 默认永不过期（契约 D4）
  if (code === 'INTERNAL') assign.form.never = true;
}

async function submitAssign() {
  const f = assign.form;
  if (!f.edition_code) {
    ElMessage.warning('请选择版本');
    return;
  }
  if (!f.never && !f.expires_at) {
    ElMessage.warning('请选择到期日，或勾选「永不过期」');
    return;
  }
  if (!f.reason.trim()) {
    ElMessage.warning('请填写原因（会记入审计日志）');
    return;
  }
  assign.saving = true;
  try {
    const res = await assignSubscription(drawer.companyId, {
      edition_code: f.edition_code,
      expires_at: f.never ? null : f.expires_at,
      reason: f.reason.trim(),
    });
    // billing 会在 warnings 里提示保留了已付费的降级计划等情况，原样展示给操作人
    const warnings = (res as { warnings?: string[] } | null | undefined)?.warnings ?? [];
    if (warnings.length) ElMessage.warning({ message: `已指派。注意：${warnings.join('；')}`, duration: 8000 });
    else ElMessage.success('已指派');
    assign.visible = false;
    await Promise.all([reloadDetail(), loadList()]);
  } catch (err) {
    ElMessage.error(jdy2ErrorMessage(err, '指派失败'));
  } finally {
    assign.saving = false;
  }
}

// ---------------- 赠送额度 ----------------

const grant = reactive({
  visible: false,
  saving: false,
  form: { meter: '', qty: 1, expires_at: '' as string, reason: '' },
});

const grantableMeters = computed(() => meters.value.filter((m) => m.type === 'FLOW' || m.type === 'STOCK'));

function openGrant() {
  grant.form.meter = grantableMeters.value[0]?.key ?? '';
  grant.form.qty = 1;
  grant.form.expires_at = '';
  grant.form.reason = '';
  grant.visible = true;
}

async function submitGrant() {
  const f = grant.form;
  if (!f.meter || f.qty <= 0) {
    ElMessage.warning('请选择计量项并填写数量');
    return;
  }
  if (!f.expires_at) {
    ElMessage.warning('请选择有效期');
    return;
  }
  if (!f.reason.trim()) {
    ElMessage.warning('请填写原因（会记入审计日志）');
    return;
  }
  grant.saving = true;
  try {
    await grantQuota(drawer.companyId, { meter: f.meter, qty: f.qty, expires_at: f.expires_at, reason: f.reason.trim() });
    ElMessage.success('已赠送');
    grant.visible = false;
    await reloadDetail();
  } catch (err) {
    ElMessage.error(jdy2ErrorMessage(err, '赠送失败'));
  } finally {
    grant.saving = false;
  }
}

function disabledPast(d: Date) {
  return d.getTime() < Date.now() - 86_400_000;
}

onMounted(() => {
  void loadCatalog();
  void loadList();
});
</script>

<template>
  <div class="billing-admin-page">
    <ElCard class="card-wrapper" shadow="never">
      <div class="page-head">
        <div>
          <h1 class="page-title">企业费用</h1>
          <p class="page-subtitle">查看企业的订阅、余额与用量，指派版本，赠送额度。</p>
        </div>
        <ElButton :icon="Refresh" :loading="loading" @click="loadList">刷新</ElButton>
      </div>

      <div class="toolbar">
        <ElInput
          v-model="keyword"
          :prefix-icon="Search"
          clearable
          placeholder="企业名称或 ID"
          class="w-280px"
          @keyup.enter="search"
          @clear="search"
        />
        <ElButton type="primary" @click="search">查询</ElButton>
      </div>

      <ElTable v-loading="loading" :data="rows" border stripe @row-dblclick="openDetail">
        <ElTableColumn label="企业" min-width="200">
          <template #default="{ row }">
            <div class="cell-main">{{ row.company_name }}</div>
            <div class="muted">ID {{ row.company_id }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="版本" width="130">
          <template #default="{ row }">
            {{ row.edition_name || editionName(row.edition_code) }}
            <ElTag v-if="row.exempt" size="small" type="info" class="ml-4px" :title="row.exempt_reason || ''">免检</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="状态" width="100">
          <template #default="{ row }">
            <ElTag size="small" :type="statusMeta(SUBSCRIPTION_STATUS, row.status).type">
              {{ statusMeta(SUBSCRIPTION_STATUS, row.status).text }}
            </ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="到期" width="120">
          <template #default="{ row }">{{ row.expires_at ? formatDate(row.expires_at) : '永不过期' }}</template>
        </ElTableColumn>
        <ElTableColumn label="现金" width="120" align="right">
          <template #default="{ row }"><span class="money">{{ formatCents(row.cash_cents) }}</span></template>
        </ElTableColumn>
        <ElTableColumn label="赠送金" width="110" align="right">
          <template #default="{ row }">{{ formatCents(row.gift_cents) }}</template>
        </ElTableColumn>
        <ElTableColumn label="冻结" width="100" align="right">
          <template #default="{ row }">{{ formatCents(row.frozen_cents) }}</template>
        </ElTableColumn>
        <ElTableColumn label="余额续用" width="90" align="center">
          <template #default="{ row }">{{ row.overage_enabled ? '开' : '关' }}</template>
        </ElTableColumn>
        <ElTableColumn label="操作" width="90" fixed="right">
          <template #default="{ row }">
            <ElButton link type="primary" @click="openDetail(row)">详情</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>

      <div class="pager">
        <ElPagination
          v-model:current-page="page"
          v-model:page-size="pageSize"
          :total="total"
          :page-sizes="[20, 50, 100]"
          layout="total, sizes, prev, pager, next"
          background
          @current-change="loadList"
          @size-change="search"
        />
      </div>
    </ElCard>

    <ElDrawer v-model="drawer.visible" size="760px" :title="drawer.detail?.company.name ?? '企业详情'" destroy-on-close>
      <div v-loading="drawer.loading" class="drawer-body">
        <template v-if="drawer.detail">
          <ElAlert v-if="drawer.detail.exempt" type="info" show-icon :closable="false" class="mb-12px">
            <template #title>该企业不计费（平台企业 / 身份桥企业 / 内部无限版），所有额度检查直接放行。</template>
          </ElAlert>
          <ElAlert v-if="drawer.detail.wallet?.auto_debit_frozen" type="error" show-icon :closable="false" class="mb-12px">
            <template #title>对账不平，已冻结该企业的自动扣费。请到「报表与对账」查看告警。</template>
          </ElAlert>

          <div class="summary">
            <div class="summary-card">
              <div class="stat-label">当前版本</div>
              <div class="stat-value">
                {{ drawer.detail.subscription?.edition_name || editionName(drawer.detail.subscription?.edition_code) }}
              </div>
              <div class="muted">
                <ElTag size="small" :type="statusMeta(SUBSCRIPTION_STATUS, drawer.detail.subscription?.status).type">
                  {{ statusMeta(SUBSCRIPTION_STATUS, drawer.detail.subscription?.status).text }}
                </ElTag>
                <span v-if="drawer.detail.subscription?.template_version" class="ml-6px">模板 v{{ drawer.detail.subscription.template_version }}</span>
              </div>
            </div>
            <div class="summary-card">
              <div class="stat-label">到期</div>
              <div class="stat-value">
                {{ drawer.detail.subscription?.expires_at ? formatDate(drawer.detail.subscription.expires_at) : '永不过期' }}
              </div>
              <div v-if="drawer.detail.subscription?.grace_until" class="muted">宽限至 {{ formatDate(drawer.detail.subscription.grace_until) }}</div>
            </div>
            <div class="summary-card">
              <div class="stat-label">现金余额</div>
              <div class="stat-value money">{{ formatCents(drawer.detail.wallet?.cash_cents) }}</div>
              <div class="muted">
                赠送金 {{ formatCents(drawer.detail.wallet?.gift_cents) }} · 冻结 {{ formatCents(drawer.detail.wallet?.frozen_cents) }}
              </div>
            </div>
          </div>

          <div class="drawer-actions">
            <ElButton type="primary" @click="openAssign">指派版本</ElButton>
            <ElButton @click="openGrant">赠送额度</ElButton>
            <ElButton :icon="Refresh" @click="reloadDetail">刷新</ElButton>
          </div>

          <ElTabs v-model="drawer.tab">
            <ElTabPane label="用量" name="usage">
              <ElTable :data="usageRows" size="small" border max-height="420">
                <ElTableColumn label="计量项" min-width="150">
                  <template #default="{ row }">{{ row.name }}</template>
                </ElTableColumn>
                <ElTableColumn label="类型" width="90">
                  <template #default="{ row }">{{ METER_TYPE_LABELS[row.type] ?? row.type }}</template>
                </ElTableColumn>
                <ElTableColumn label="已用 / 上限" width="170" align="right">
                  <template #default="{ row }">
                    {{ row.used === null ? '-' : row.used.toLocaleString('zh-CN') }} / {{ formatLimit(row.limit, row.unit) }}
                  </template>
                </ElTableColumn>
                <ElTableColumn label="占比" min-width="150">
                  <template #default="{ row }">
                    <ElProgress v-if="row.limit > 0 && row.used !== null" :percentage="row.percent" :status="progressStatus(row.percent)" :stroke-width="8" />
                    <span v-else class="muted">{{ row.limit === -1 ? '不限' : '-' }}</span>
                  </template>
                </ElTableColumn>
              </ElTable>
              <template v-if="drawer.detail.wallet?.pending_micros">
                <p class="muted mt-8px">待结算按量应付：{{ formatMicros(drawer.detail.wallet.pending_micros) }}</p>
              </template>
            </ElTabPane>

            <ElTabPane label="功能" name="features">
              <div v-if="featureRows.length" class="feature-grid">
                <div v-for="f in featureRows" :key="f.key" class="feature-item">
                  <ElTag :type="f.on ? 'success' : 'info'" size="small">{{ f.on ? '开' : '关' }}</ElTag>
                  <span>{{ f.name }}</span>
                </div>
              </div>
              <ElEmpty v-else description="暂无功能开关数据" :image-size="60" />
            </ElTabPane>

            <ElTabPane label="赠送与资源包" name="grants">
              <h4 class="section-title">赠送</h4>
              <ElTable :data="drawer.detail.grants ?? []" size="small" border empty-text="暂无赠送">
                <ElTableColumn label="计量项" min-width="130">
                  <template #default="{ row }">{{ meterInfo(row.meter)?.name ?? row.meter }}</template>
                </ElTableColumn>
                <ElTableColumn label="数量" width="100" align="right">
                  <template #default="{ row }">{{ row.qty }}</template>
                </ElTableColumn>
                <ElTableColumn label="剩余" width="90" align="right">
                  <template #default="{ row }">{{ row.remaining ?? '-' }}</template>
                </ElTableColumn>
                <ElTableColumn label="有效期至" width="110">
                  <template #default="{ row }">{{ formatDate(row.expires_at) }}</template>
                </ElTableColumn>
                <ElTableColumn label="原因 / 操作人" min-width="160" show-overflow-tooltip>
                  <template #default="{ row }">{{ row.reason || '-' }}<span v-if="row.operator_name" class="muted"> · {{ row.operator_name }}</span></template>
                </ElTableColumn>
                <ElTableColumn label="时间" width="150">
                  <template #default="{ row }">{{ formatTime(row.created_at) }}</template>
                </ElTableColumn>
              </ElTable>
              <h4 class="section-title">资源包</h4>
              <ElTable :data="drawer.detail.packs ?? []" size="small" border empty-text="暂无资源包">
                <ElTableColumn label="资源包" min-width="150">
                  <template #default="{ row }">{{ row.name || row.code }}</template>
                </ElTableColumn>
                <ElTableColumn label="计量项" min-width="120">
                  <template #default="{ row }">{{ meterInfo(row.meter)?.name ?? row.meter }}</template>
                </ElTableColumn>
                <ElTableColumn label="数量 / 剩余" width="140" align="right">
                  <template #default="{ row }">{{ row.qty }} / {{ row.remaining ?? '-' }}</template>
                </ElTableColumn>
                <ElTableColumn label="到期" width="110">
                  <template #default="{ row }">{{ formatDate(row.expires_at) }}</template>
                </ElTableColumn>
              </ElTable>
            </ElTabPane>

            <ElTabPane label="基本信息" name="info">
              <ElDescriptions :column="2" border size="small">
                <ElDescriptionsItem label="企业 ID">{{ drawer.detail.company.id }}</ElDescriptionsItem>
                <ElDescriptionsItem label="企业类型">
                  {{ drawer.detail.company.is_platform ? '平台企业' : drawer.detail.company.is_bridge ? '身份桥企业' : '普通企业' }}
                </ElDescriptionsItem>
                <ElDescriptionsItem label="开通时间">{{ formatTime(drawer.detail.subscription?.started_at) }}</ElDescriptionsItem>
                <ElDescriptionsItem label="周期">{{ drawer.detail.subscription?.cycle ?? '-' }}</ElDescriptionsItem>
                <ElDescriptionsItem label="余额续用">{{ drawer.detail.overage_enabled ? '已开启' : '未开启' }}</ElDescriptionsItem>
                <ElDescriptionsItem label="自动扣费">{{ drawer.detail.wallet?.auto_debit_frozen ? '已冻结' : '正常' }}</ElDescriptionsItem>
              </ElDescriptions>
            </ElTabPane>
          </ElTabs>
        </template>
        <ElEmpty v-else-if="!drawer.loading" description="没有取到企业详情" />
      </div>
    </ElDrawer>

    <ElDialog v-model="assign.visible" title="指派版本" width="480px" :close-on-click-modal="false" append-to-body>
      <ElAlert type="warning" show-icon :closable="false" class="mb-12px">
        <template #title>平台直接指派，不产生订单、不扣钱，立即生效并同步到上游套餐。</template>
      </ElAlert>
      <ElForm label-width="80px">
        <ElFormItem label="版本" required>
          <ElSelect v-model="assign.form.edition_code" class="w-full" @change="onAssignEditionChange">
            <ElOption
              v-for="e in editions"
              :key="e.code"
              :label="`${e.name}（${e.code}）${e.sellable ? '' : ' · 不对外售卖'}`"
              :value="e.code"
            />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="永不过期">
          <ElSwitch v-model="assign.form.never" />
        </ElFormItem>
        <ElFormItem v-if="!assign.form.never" label="到期日" required>
          <ElDatePicker v-model="assign.form.expires_at" type="date" value-format="YYYY-MM-DD" :disabled-date="disabledPast" class="w-full" />
        </ElFormItem>
        <ElFormItem label="原因" required>
          <ElInput v-model="assign.form.reason" type="textarea" :rows="2" maxlength="200" placeholder="如：合同客户，线下签约 1 年" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="assign.visible = false">取消</ElButton>
        <ElButton type="primary" :loading="assign.saving" @click="submitAssign">确定指派</ElButton>
      </template>
    </ElDialog>

    <ElDialog v-model="grant.visible" title="赠送额度" width="480px" :close-on-click-modal="false" append-to-body>
      <ElForm label-width="80px">
        <ElFormItem label="计量项" required>
          <ElSelect v-model="grant.form.meter" filterable class="w-full">
            <ElOption v-for="m in grantableMeters" :key="m.key" :label="`${m.name}（${m.unit}）`" :value="m.key" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="数量" required>
          <ElInputNumber v-model="grant.form.qty" :min="1" controls-position="right" class="w-200px" />
          <span class="muted ml-6px">{{ meterInfo(grant.form.meter)?.unit }}</span>
        </ElFormItem>
        <ElFormItem label="有效期至" required>
          <ElDatePicker v-model="grant.form.expires_at" type="date" value-format="YYYY-MM-DD" :disabled-date="disabledPast" class="w-full" />
        </ElFormItem>
        <ElFormItem label="原因" required>
          <ElInput v-model="grant.form.reason" type="textarea" :rows="2" maxlength="200" placeholder="如：故障补偿" />
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="grant.visible = false">取消</ElButton>
        <ElButton type="primary" :loading="grant.saving" @click="submitGrant">确定赠送</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped>
.page-head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 14px;
}

.page-title {
  margin: 0;
  font-size: 18px;
  font-weight: 700;
  color: var(--el-text-color-primary);
}

.page-subtitle {
  margin: 4px 0 0;
  font-size: 13px;
  color: var(--el-text-color-secondary);
}

.toolbar {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-bottom: 10px;
}

.pager {
  display: flex;
  justify-content: flex-end;
  margin-top: 12px;
}

.cell-main {
  font-weight: 500;
}

.muted {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.money {
  font-variant-numeric: tabular-nums;
  font-weight: 600;
}

.drawer-body {
  min-height: 200px;
}

.summary {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 12px;
}

.summary-card {
  padding: 12px 14px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 6px;
  background: var(--el-fill-color-lighter);
}

.stat-label {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.stat-value {
  margin: 4px 0;
  font-size: 18px;
  font-weight: 700;
  color: var(--el-text-color-primary);
}

.drawer-actions {
  display: flex;
  gap: 8px;
  margin: 14px 0 6px;
}

.section-title {
  margin: 14px 0 8px;
  padding-left: 8px;
  border-left: 3px solid rgb(var(--primary-color));
  font-size: 14px;
  font-weight: 600;
}

.feature-grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 10px 16px;
}

.feature-item {
  display: flex;
  align-items: center;
  gap: 8px;
  font-size: 13px;
}
</style>
