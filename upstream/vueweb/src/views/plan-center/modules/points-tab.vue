<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDatePicker,
  ElInputNumber,
  ElMessage,
  ElOption,
  ElPagination,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElSkeleton,
  ElSwitch,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { billingErrorText, formatCents, formatDate, formatDateTime } from '@/components/billing/billing-format';
import {
  type PointsApi,
  createProxyPointsOrder,
  downloadPointsEvents,
  fetchPointsEvents,
  fetchPointsOverview,
  fetchPointsPrices,
  fetchProxyPointsOrders,
  savePointsSettings,
} from '@/service/api/points';
import { fetchMemberPickerData } from '@/features/member-picker';
import { usePlanCenter } from './context';

/**
 * 点数（product/44 统一点数）：一个企业一个点数余额。
 *  - 每月送的点（按套餐，月底清零）先用，再用买的点（先到期的先用，买的点 12 个月有效、套餐到期也不作废）；
 *  - 每个功能按「动作」扣点：做成了才扣，失败全退，同一个操作重试只扣一次；
 *  - 明细：有财务权限的人看全企业，其他人只看自己的；
 *  - 购买点数包走原来的收银台；自动续点只有超级管理员能开；服务商可以给自己绑定的客户代买。
 */
defineOptions({ name: 'PlanCenterPointsTab' });

const { finance, openCheckout, revision } = usePlanCenter();

const ov = ref<PointsApi.Overview | null>(null);
const prices = ref<PointsApi.Price[]>([]);
const salePacks = ref<PointsApi.SalePack[]>([]);
const loading = ref(false);
const error = ref('');

async function load(force = true) {
  loading.value = true;
  error.value = '';
  try {
    const [o, p] = await Promise.all([fetchPointsOverview(force), fetchPointsPrices()]);
    ov.value = o;
    prices.value = p.prices;
    salePacks.value = p.packs;
    p.packs.forEach((x) => {
      qty[x.code] = qty[x.code] ?? 1;
    });
  } catch (e) {
    error.value = billingErrorText(e, '点数信息加载失败');
  } finally {
    loading.value = false;
  }
}

const unlimited = computed(() => Boolean(ov.value?.unlimited || ov.value?.exempt));
const monthlyPct = computed(() => {
  const m = ov.value?.monthly;
  if (!m || m.limit <= 0) return 0;
  return Math.min(100, Math.round((m.used / m.limit) * 100));
});

const SOURCE: Record<string, string> = { ORDER: '购买', MIGRATE: '老资源包折算', GRANT: '赠送', TRIAL: '试用赠送' };
function sourceText(p: PointsApi.Pack) {
  if (p.remark?.startsWith('服务商代买')) return '服务商代买';
  return SOURCE[p.source] ?? p.source;
}

// ---------------- 价目表 ----------------
const billable = computed(() => prices.value.filter((p) => p.billable));
const free = computed(() => prices.value.filter((p) => !p.billable));

// ---------------- 买点数包 ----------------
const qty = reactive<Record<string, number>>({});
function buy(p: PointsApi.SalePack) {
  openCheckout({ quote: { type: 'PACK', sku_code: p.code, qty: qty[p.code] || 1 } });
}

// ---------------- 自动续点 ----------------
const savingTopup = ref(false);
async function toggleTopup(v: string | number | boolean) {
  if (!ov.value) return;
  savingTopup.value = true;
  try {
    await savePointsSettings({ auto_topup: Boolean(v), pack_code: ov.value.auto_topup.pack_code });
    ElMessage.success(v ? '已开启自动续点' : '已关闭自动续点');
    await load();
  } catch (e) {
    ElMessage.error(billingErrorText(e, '保存失败'));
  } finally {
    savingTopup.value = false;
  }
}
async function changeTopupPack(code: string) {
  if (!ov.value) return;
  savingTopup.value = true;
  try {
    await savePointsSettings({ auto_topup: ov.value.auto_topup.enabled, pack_code: code });
    await load();
  } catch (e) {
    ElMessage.error(billingErrorText(e, '保存失败'));
  } finally {
    savingTopup.value = false;
  }
}

// ---------------- 成员姓名（明细里显示名字；通讯录问不到时显示编号） ----------------
const names = ref<Record<number, string>>({});
async function loadNames() {
  try {
    const data = await fetchMemberPickerData();
    const map: Record<number, string> = {};
    data.members.forEach((m) => {
      const uid = Number(m.platformUserId ?? m.id);
      if (Number.isFinite(uid) && uid > 0 && m.name) map[uid] = m.name;
    });
    names.value = map;
  } catch {
    names.value = {};
  }
}
function memberText(uid: number) {
  if (!uid) return '系统';
  return names.value[uid] ?? `#${uid}`;
}

// ---------------- 明细 ----------------
function thisMonth() {
  const d = new Date();
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`;
}
const month = ref(thisMonth());
const kind = ref('');
const page = ref(1);
const events = ref<PointsApi.Event[]>([]);
const total = ref(0);
const evLoading = ref(false);
const evError = ref('');

async function loadEvents() {
  evLoading.value = true;
  evError.value = '';
  try {
    const r = await fetchPointsEvents({ month: month.value, kind: kind.value || undefined, page: page.value, limit: 20 });
    events.value = r.items;
    total.value = r.total;
  } catch (e) {
    evError.value = billingErrorText(e, '明细加载失败');
  } finally {
    evLoading.value = false;
  }
}
watch([month, kind], () => {
  page.value = 1;
  loadEvents();
});
watch(page, loadEvents);

async function exportCsv() {
  try {
    await downloadPointsEvents({ month: month.value, kind: kind.value || undefined });
  } catch (e) {
    ElMessage.error(billingErrorText(e, '导出失败'));
  }
}

function pointsText(e: PointsApi.Event) {
  if (e.kind === 'HOLD') return `冻结 ${e.held}`;
  if (e.kind === 'RELEASE') return `退回 ${e.held}`;
  const v = Math.round(e.points * 100) / 100;
  return v > 0 ? `+${v}` : String(v);
}
function kindTone(k: string): 'success' | 'info' | 'warning' | 'danger' | 'primary' {
  if (k === 'CHARGE') return 'warning';
  if (k === 'RELEASE') return 'info';
  if (k === 'HOLD') return 'info';
  return 'success';
}

// ---------------- 服务商代买 ----------------
const proxyOpen = ref(false);
const proxy = reactive({ customer: undefined as number | undefined, pack: '', qty: 1, payFrom: 'MAIN' as 'MAIN' | 'PREPAID' });
const proxyOrders = ref<PointsApi.ProxyOrder[]>([]);
const proxyBusy = ref(false);
let proxyKey = '';

async function loadProxy() {
  try {
    proxyOrders.value = (await fetchProxyPointsOrders()).items;
  } catch {
    proxyOrders.value = [];
  }
}
watch(proxyOpen, (v) => {
  if (v) {
    if (!proxy.pack && salePacks.value.length) proxy.pack = salePacks.value[0].code;
    loadProxy();
  }
});
const proxyAmount = computed(() => {
  const p = salePacks.value.find((x) => x.code === proxy.pack);
  return p ? p.price_cents * (proxy.qty || 1) : 0;
});
async function submitProxy() {
  if (!proxy.customer || !proxy.pack) {
    ElMessage.warning('请填写客户企业编号并选择点数包');
    return;
  }
  // 同一次提交（连点、网络重试）用同一个键，billing 只扣一次款
  proxyKey = proxyKey || `${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
  proxyBusy.value = true;
  try {
    const r = await createProxyPointsOrder({
      customer_company_id: proxy.customer,
      pack_code: proxy.pack,
      qty: proxy.qty || 1,
      pay_from: proxy.payFrom,
      idempotency_key: proxyKey,
    });
    ElMessage.success(`已给企业 ${proxy.customer} 买了 ${r.points} 点，付款 ${formatCents(r.amount_cents)}`);
    proxyKey = '';
    await loadProxy();
  } catch (e) {
    ElMessage.error(billingErrorText(e, '代买失败'));
    proxyKey = '';
  } finally {
    proxyBusy.value = false;
  }
}

watch(revision, () => {
  load();
  loadEvents();
});
onMounted(() => {
  load(false);
  loadEvents();
  loadNames();
});
</script>

<template>
  <div class="pt">
    <ElSkeleton v-if="loading && !ov" :rows="6" animated />
    <ElAlert v-else-if="error && !ov" type="error" :title="error" show-icon :closable="false" />

    <template v-else-if="ov">
      <ElAlert
        v-if="!ov.mode"
        type="info"
        :closable="false"
        show-icon
        title="统一点数还没有启用"
        description="目前仍按原来的各项额度计算。启用后，AI、识别、短信等功能都按下面的价目表扣点。"
        class="pt-gap"
      />
      <ElAlert
        v-else-if="ov.empty"
        type="error"
        :closable="false"
        show-icon
        title="点数已用完"
        description="要扣点的功能（AI 问答、搭系统、识别等）暂时用不了，其他功能照常。买点数包或开启自动续点后即可继续。"
        class="pt-gap"
      />
      <ElAlert
        v-else-if="ov.low"
        type="warning"
        :closable="false"
        show-icon
        title="点数不多了"
        description="剩余不到本月总量的 20%。可以提前买点数包，或开启自动续点。"
        class="pt-gap"
      />

      <!-- 余额 -->
      <section class="pt-stats">
        <div class="pt-stat pt-stat--main">
          <span>现在可用</span>
          <strong>{{ unlimited ? '不限' : ov.available.toLocaleString() }}</strong>
          <em v-if="ov.held > 0">另有 {{ ov.held }} 点冻结中（任务做完才扣，失败全退）</em>
          <em v-else>点</em>
        </div>
        <div class="pt-stat">
          <span>本月套餐赠送</span>
          <strong>{{ ov.monthly.limit < 0 ? '不限' : `${ov.monthly.remaining} / ${ov.monthly.limit}` }}</strong>
          <div v-if="ov.monthly.limit > 0" class="pt-bar"><i :style="{ width: `${monthlyPct}%` }" /></div>
          <em>{{ formatDate(ov.monthly.resets_at) }} 重新送满，没用完的不结转</em>
        </div>
        <div class="pt-stat">
          <span>买的点</span>
          <strong>{{ ov.pack_remaining.toLocaleString() }}</strong>
          <em>12 个月有效，套餐到期也照样能用</em>
        </div>
        <div class="pt-stat">
          <span>本月已用</span>
          <strong>{{ Math.round(ov.month_used).toLocaleString() }}</strong>
          <em>失败退回 {{ ov.month_refunded }} 次</em>
        </div>
      </section>

      <!-- 本月按功能 -->
      <section v-if="ov.by_action.length" class="pt-card">
        <div class="pt-head"><h3>本月用在哪</h3></div>
        <div class="pt-actions">
          <div v-for="a in ov.by_action" :key="a.action ?? '-'" class="pt-action">
            <span>{{ a.name }}</span>
            <b>{{ Math.round(a.points) }} 点</b>
            <em>{{ a.count }} 次</em>
          </div>
        </div>
      </section>

      <!-- 买的点数（批次） -->
      <section class="pt-card">
        <div class="pt-head">
          <h3>买的点数</h3>
          <p>先到期的先用</p>
        </div>
        <ElTable v-if="ov.packs.length" :data="ov.packs" size="small">
          <ElTableColumn label="来源" width="130">
            <template #default="{ row }">{{ sourceText(row) }}</template>
          </ElTableColumn>
          <ElTableColumn label="总数" prop="total" width="100" />
          <ElTableColumn label="剩余" prop="remaining" width="100" />
          <ElTableColumn label="到期" width="130">
            <template #default="{ row }">{{ row.expires_at ? formatDate(row.expires_at) : '长期' }}</template>
          </ElTableColumn>
          <ElTableColumn label="说明" prop="remark" min-width="160" show-overflow-tooltip />
        </ElTable>
        <p v-else class="pt-empty">还没有买过点数。</p>
      </section>

      <!-- 买点数包 + 自动续点 -->
      <section v-if="finance && ov.mode && !ov.exempt" class="pt-card">
        <div class="pt-head">
          <h3>买点数包</h3>
          <p>买得越多越便宜；用钱包余额或在线支付</p>
        </div>
        <div class="pt-packs">
          <div v-for="p in salePacks" :key="p.code" class="pt-pack">
            <b>{{ p.points.toLocaleString() }} 点</b>
            <span class="pt-pack__price">{{ formatCents(p.price_cents) }}</span>
            <em>约 {{ (p.cents_per_point / 100).toFixed(3) }} 元/点 · 12 个月有效</em>
            <div class="pt-pack__buy">
              <ElInputNumber v-model="qty[p.code]" :min="1" :max="100" size="small" controls-position="right" />
              <ElButton type="primary" size="small" round @click="buy(p)">购买</ElButton>
            </div>
          </div>
        </div>

        <div class="pt-topup">
          <div>
            <b>自动续点</b>
            <p>点数不够时，自动从钱包余额买一个点数包，任务不中断。钱包余额不够时不会买，会提醒管理员。</p>
          </div>
          <div class="pt-topup__ctl">
            <ElSelect
              :model-value="ov.auto_topup.pack_code"
              size="small"
              style="width: 170px"
              :disabled="!ov.is_super || savingTopup"
              @change="changeTopupPack"
            >
              <ElOption v-for="p in salePacks" :key="p.code" :label="`${p.points} 点 / ${formatCents(p.price_cents)}`" :value="p.code" />
            </ElSelect>
            <ElSwitch
              :model-value="ov.auto_topup.enabled"
              :loading="savingTopup"
              :disabled="!ov.is_super"
              @change="toggleTopup"
            />
          </div>
        </div>
        <p v-if="!ov.is_super" class="pt-note">只有企业超级管理员能开关自动续点。</p>
      </section>

      <!-- 价目表 -->
      <section class="pt-card">
        <div class="pt-head">
          <h3>价目表</h3>
          <p>1 点标价 0.1 元。做成了才扣，失败全退；同一个操作重试只扣一次</p>
        </div>
        <ElTable :data="billable" size="small">
          <ElTableColumn label="功能" prop="name" min-width="150" />
          <ElTableColumn label="怎么扣" min-width="200">
            <template #default="{ row }">
              {{ row.label }}
              <span v-if="row.extra_per_chars > 0" class="pt-sub">
                ；读写超过 {{ (row.extra_per_chars / 10000).toFixed(0) }} 万字，每多 {{ (row.extra_per_chars / 10000).toFixed(0) }} 万字加 {{ row.extra_points }} 点
              </span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="说明" prop="note" min-width="200" show-overflow-tooltip />
          <ElTableColumn label="调价预告" min-width="180">
            <template #default="{ row }">
              <span v-if="row.scheduled" class="pt-warn">{{ formatDate(row.scheduled.effective_at) }} 起改为 {{ row.scheduled.label }}</span>
              <span v-else class="pt-sub">—</span>
            </template>
          </ElTableColumn>
        </ElTable>
        <p v-if="free.length" class="pt-free">
          不扣点：<span v-for="f in free" :key="f.action">{{ f.name }}</span>
        </p>
      </section>

      <!-- 明细 -->
      <section class="pt-card">
        <div class="pt-head">
          <h3>点数明细</h3>
          <div class="pt-filters">
            <ElDatePicker v-model="month" type="month" value-format="YYYY-MM" :clearable="false" style="width: 130px" />
            <ElRadioGroup v-model="kind" size="small">
              <ElRadioButton value="">全部</ElRadioButton>
              <ElRadioButton value="CHARGE">扣点</ElRadioButton>
              <ElRadioButton value="RELEASE">退回</ElRadioButton>
              <ElRadioButton value="PURCHASE">买入</ElRadioButton>
            </ElRadioGroup>
            <ElButton size="small" round @click="exportCsv">导出</ElButton>
          </div>
        </div>
        <p v-if="!ov.can_manage" class="pt-note">这里只显示你自己的用量；全企业的明细请找有财务权限的管理员查看。</p>
        <ElAlert v-if="evError" type="error" :title="evError" :closable="false" />
        <ElTable v-loading="evLoading" :data="events" size="small">
          <ElTableColumn label="时间" width="160">
            <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="类型" width="90">
            <template #default="{ row }">
              <ElTag :type="kindTone(row.kind)" size="small" effect="plain">{{ row.kind_label }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="干了什么" min-width="220" show-overflow-tooltip>
            <template #default="{ row }">
              {{ row.description || '—' }}
              <ElTag v-if="row.delegated" size="small" type="info">服务商代操作</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="点数" width="110">
            <template #default="{ row }">
              <span :class="row.points > 0 ? 'pt-plus' : row.points < 0 ? 'pt-minus' : ''">{{ pointsText(row) }}</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="之后可用" width="100">
            <template #default="{ row }">{{ row.balance_after ?? '—' }}</template>
          </ElTableColumn>
          <ElTableColumn label="成员" width="110" show-overflow-tooltip>
            <template #default="{ row }">{{ memberText(row.user_id) }}</template>
          </ElTableColumn>
        </ElTable>
        <ElPagination
          v-if="total > 20"
          v-model:current-page="page"
          :page-size="20"
          :total="total"
          layout="prev, pager, next, total"
          class="pt-pager"
        />
      </section>

      <!-- 服务商代买 -->
      <section v-if="finance && ov.mode" class="pt-card">
        <div class="pt-head">
          <h3>给客户代买点数（服务商）</h3>
          <ElButton link type="primary" @click="proxyOpen = !proxyOpen">{{ proxyOpen ? '收起' : '展开' }}</ElButton>
        </div>
        <template v-if="proxyOpen">
          <p class="pt-note">只能给绑定在本企业名下的客户买，钱从本企业扣，点数直接到客户账上；按实付金额的 10% 计佣金。</p>
          <div class="pt-proxy">
            <ElInputNumber v-model="proxy.customer" :min="1" :controls="false" placeholder="客户企业编号" style="width: 150px" />
            <ElSelect v-model="proxy.pack" style="width: 180px">
              <ElOption v-for="p in salePacks" :key="p.code" :label="`${p.points} 点 / ${formatCents(p.price_cents)}`" :value="p.code" />
            </ElSelect>
            <ElInputNumber v-model="proxy.qty" :min="1" :max="100" style="width: 110px" />
            <ElRadioGroup v-model="proxy.payFrom" size="small">
              <ElRadioButton value="MAIN">钱包余额</ElRadioButton>
              <ElRadioButton value="PREPAID">预存款</ElRadioButton>
            </ElRadioGroup>
            <ElButton type="primary" round :loading="proxyBusy" @click="submitProxy">代买（{{ formatCents(proxyAmount) }}）</ElButton>
          </div>
          <ElTable v-if="proxyOrders.length" :data="proxyOrders" size="small" class="pt-gap-top">
            <ElTableColumn label="订单号" prop="order_no" min-width="170" />
            <ElTableColumn label="客户企业" prop="customer_company_id" width="100" />
            <ElTableColumn label="点数" prop="points" width="90" />
            <ElTableColumn label="金额" width="100">
              <template #default="{ row }">{{ formatCents(row.amount_cents) }}</template>
            </ElTableColumn>
            <ElTableColumn label="付款" width="160">
              <template #default="{ row }">{{ formatDateTime(row.paid_at) }}</template>
            </ElTableColumn>
          </ElTable>
        </template>
      </section>
    </template>
  </div>
</template>

<style scoped lang="scss">
@use './pc.scss' as *;

.pt {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.pt-gap {
  margin-bottom: 0;
}

.pt-gap-top {
  margin-top: 12px;
}

.pt-card {
  @include pc-card;
  padding: 20px 22px;
}

.pt-head {
  @include pc-section-head;
}

.pt-stats {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 14px;
}

.pt-stat {
  @include pc-card;
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: 18px 20px;

  span {
    color: var(--el-text-color-secondary);
    font-size: 13px;
  }

  strong {
    font-size: 24px;
    font-weight: 700;
  }

  em {
    color: var(--el-text-color-secondary);
    font-size: 12px;
    font-style: normal;
  }

  &--main strong {
    color: var(--el-color-primary);
    font-size: 30px;
  }
}

.pt-bar {
  @include pc-bar;

  i {
    display: block;
    height: 100%;
    background: var(--el-color-primary);
  }
}

.pt-actions {
  display: flex;
  flex-wrap: wrap;
  gap: 10px;
}

.pt-action {
  display: flex;
  align-items: baseline;
  gap: 8px;
  padding: 8px 14px;
  border-radius: 10px;
  background: var(--el-fill-color-light);
  font-size: 13px;

  em {
    color: var(--el-text-color-secondary);
    font-style: normal;
    font-size: 12px;
  }
}

.pt-packs {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(200px, 1fr));
  gap: 12px;
}

.pt-pack {
  display: flex;
  flex-direction: column;
  gap: 6px;
  padding: 16px;
  border: 1px solid var(--el-border-color-lighter);
  border-radius: 12px;

  b {
    font-size: 18px;
  }

  &__price {
    color: var(--el-color-danger);
    font-size: 16px;
    font-weight: 600;
  }

  em {
    color: var(--el-text-color-secondary);
    font-size: 12px;
    font-style: normal;
  }

  &__buy {
    display: flex;
    gap: 8px;
    align-items: center;
    margin-top: 4px;
  }
}

.pt-topup {
  display: flex;
  justify-content: space-between;
  align-items: center;
  gap: 16px;
  margin-top: 18px;
  padding-top: 16px;
  border-top: 1px dashed var(--el-border-color);

  p {
    margin: 4px 0 0;
    color: var(--el-text-color-secondary);
    font-size: 12px;
  }

  &__ctl {
    display: flex;
    align-items: center;
    gap: 12px;
  }
}

.pt-filters {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}

.pt-note,
.pt-empty {
  margin: 4px 0 10px;
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.pt-sub {
  color: var(--el-text-color-secondary);
  font-size: 12px;
}

.pt-warn {
  color: var(--el-color-warning);
  font-size: 12px;
}

.pt-free {
  margin: 12px 0 0;
  color: var(--el-text-color-secondary);
  font-size: 12px;

  span + span::before {
    content: '、';
  }
}

.pt-plus {
  color: var(--el-color-success);
}

.pt-minus {
  color: var(--el-color-danger);
}

.pt-pager {
  margin-top: 12px;
  justify-content: flex-end;
}

.pt-proxy {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 10px;
}

@media (max-width: 900px) {
  .pt-stats {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }

  .pt-topup {
    flex-direction: column;
    align-items: flex-start;
  }
}
</style>
