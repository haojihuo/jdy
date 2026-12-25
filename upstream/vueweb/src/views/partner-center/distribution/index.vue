<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElCard,
  ElDialog,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElOption,
  ElPagination,
  ElSelect,
  ElTabPane,
  ElTable,
  ElTableColumn,
  ElTabs,
  ElTag,
} from 'element-plus';
import { Refresh, Search } from '@element-plus/icons-vue';
import type { DistLink, DistOrder, DistStats, PoolProduct, SellerProduct } from '@/service/api/distribution';
import { KIND_TEXT, MAX_RATE_PERCENT, ORDER_STATUS, distributionApi, distributionErrorText, fmtTime, yuan } from '@/service/api/distribution';
import PosterDialog from './components/poster-dialog.vue';
import { estimateText, productDetailTarget, rateError } from './components/distribution-view';

/**
 * Q5 · 合作伙伴中心「分销中心」（契约 product/29 J6；后端 Q4）。
 *
 * - 选品库：卖家开了分销的主题 / 区块 / 官网建设服务，看比例与预估佣金，一键生成分销链接 / 海报二维码；
 * - 我的链接：点击、下单、成交额、佣金；
 * - 业绩：近 N 天点击 / 下单 / 待结算 / 已结算；分销订单（冷静期、退款冲销同 V2）；佣金明细跳「推广收益」；
 * - 我的商品分销设置（卖家）：给自己上架的商品设分销比例 0–30%（只对之后的订单生效）。
 * 归因、计提、比例快照全在服务端（Q4 / billing），前端不算钱。
 */
defineOptions({ name: 'PartnerCenterDistribution' });

const router = useRouter();

/** FD7：商品名点开市场详情（优先 product_code，兼容数字 id） */
function detailOf(row: { product_code?: string; product_id?: number }) {
  return productDetailTarget(row.product_code, row.product_id);
}

function openDetail(row: { product_code?: string; product_id?: number }): void {
  const t = detailOf(row);
  if (t) router.push(t).catch(() => undefined);
}
const SITE_KINDS = ['site_theme', 'site_section', 'site_service'] as const;
const tab = ref<'pool' | 'links' | 'stats' | 'seller'>('pool');
const demo = ref(false);

// ---------------------------------------------------------------- 选品库
const poolQ = reactive({ q: '', kind: '', sort: 'rate', page: 1, per_page: 20 });
const pool = ref<PoolProduct[]>([]);
const poolTotal = ref(0);
const poolLoading = ref(false);
const creating = ref(0);

async function loadPool(): Promise<void> {
  poolLoading.value = true;
  try {
    const r = await (await distributionApi()).pool({ ...poolQ });
    pool.value = r.items;
    poolTotal.value = r.total;
    demo.value = Boolean(r.demo);
  } catch (e) {
    ElMessage.error(distributionErrorText(e, '选品库加载失败'));
  } finally {
    poolLoading.value = false;
  }
}

// ---------------------------------------------------------------- 链接 / 海报
const links = ref<DistLink[]>([]);
const linksLoading = ref(false);
const poster = reactive<{ open: boolean; link: DistLink | null; seller: string; price: string }>({ open: false, link: null, seller: '', price: '' });

async function loadLinks(): Promise<void> {
  linksLoading.value = true;
  try {
    const r = await (await distributionApi()).links({ page: 1, per_page: 100 });
    links.value = r.items;
    demo.value = Boolean(r.demo);
  } catch (e) {
    ElMessage.error(distributionErrorText(e, '链接加载失败'));
  } finally {
    linksLoading.value = false;
  }
}

async function makeLink(p: PoolProduct): Promise<void> {
  if (p.own) {
    ElMessage.warning('不能分销自己的商品');
    return;
  }
  creating.value = p.product_id;
  try {
    const l = await (await distributionApi()).createLink(p.product_id);
    const price = l.poster?.price_from_cents ?? p.price_from_cents;
    showPoster(l, l.poster?.distributor_name ?? '', price !== null && price !== undefined ? `${yuan(price)} 起` : '');
    p.has_link = true;
    loadLinks();
  } catch (e) {
    ElMessage.error(distributionErrorText(e, '生成链接失败'));
  } finally {
    creating.value = 0;
  }
}

function showPoster(l: DistLink, seller = '', price = ''): void {
  poster.link = l;
  poster.seller = seller;
  poster.price = price;
  poster.open = true;
}

// ---------------------------------------------------------------- 业绩 / 订单
const days = ref(30);
const stats = ref<DistStats | null>(null);
const orders = ref<DistOrder[]>([]);
const ordersTotal = ref(0);
const orderQ = reactive({ page: 1, per_page: 20 });
const statsLoading = ref(false);

async function loadStats(): Promise<void> {
  statsLoading.value = true;
  try {
    const api = await distributionApi();
    const [s, o] = await Promise.all([api.stats(days.value), api.orders({ ...orderQ })]);
    stats.value = s;
    orders.value = o.items;
    ordersTotal.value = o.total;
    demo.value = Boolean(s.demo || o.demo);
  } catch (e) {
    ElMessage.error(distributionErrorText(e, '业绩加载失败'));
  } finally {
    statsLoading.value = false;
  }
}

const statCards = computed(() => {
  const s = stats.value;
  if (!s) return [];
  return [
    { label: `近 ${s.days} 天点击`, value: String(s.clicks) },
    { label: '下单数', value: String(s.orders) },
    { label: '成交额', value: yuan(s.gmv_cents) },
    { label: '待结算佣金', value: yuan(s.commission_pending_cents), hint: '冷静期 / 待出账 / 账单审核中' },
    { label: '已结算佣金', value: yuan(s.commission_settled_cents), hint: '已入「推广收益」钱包' },
  ];
});

function goEarnings(): void {
  router.push({ name: 'partner-center_earnings' as never, query: { revenue_type: 'DISTRIBUTION' } }).catch(() => undefined);
}

// ---------------------------------------------------------------- 卖家设置
const seller = ref<SellerProduct[]>([]);
const sellerLoading = ref(false);
const rateDlg = reactive<{ open: boolean; row: SellerProduct | null; value: number; saving: boolean }>({ open: false, row: null, value: 0, saving: false });
const rateErr = computed(() => rateError(rateDlg.value));

async function loadSeller(): Promise<void> {
  sellerLoading.value = true;
  try {
    const r = await (await distributionApi()).sellerProducts();
    seller.value = r.items;
    demo.value = Boolean(r.demo);
  } catch (e) {
    ElMessage.error(distributionErrorText(e, '商品加载失败'));
  } finally {
    sellerLoading.value = false;
  }
}

function editRate(row: SellerProduct): void {
  rateDlg.row = row;
  rateDlg.value = row.rate_percent;
  rateDlg.open = true;
}

async function saveRate(): Promise<void> {
  if (!rateDlg.row || rateErr.value) return;
  rateDlg.saving = true;
  try {
    const r = await (await distributionApi()).setSellerRate(rateDlg.row.product_id, rateDlg.value);
    Object.assign(rateDlg.row, r);
    rateDlg.open = false;
    ElMessage.success('已保存，只对之后的订单生效');
  } catch (e) {
    ElMessage.error(distributionErrorText(e, '保存失败'));
  } finally {
    rateDlg.saving = false;
  }
}

// ---------------------------------------------------------------- 切换
function load(): void {
  if (tab.value === 'pool') loadPool();
  else if (tab.value === 'links') loadLinks();
  else if (tab.value === 'stats') loadStats();
  else loadSeller();
}

watch(tab, load);
watch(days, loadStats);
let t: ReturnType<typeof setTimeout> | null = null;
watch(
  () => [poolQ.q, poolQ.kind, poolQ.sort],
  () => {
    poolQ.page = 1;
    if (t) clearTimeout(t);
    t = setTimeout(loadPool, 300);
  },
);
onMounted(load);
</script>

<template>
  <div class="dist-page">
    <div class="head">
      <div>
        <h2>分销赚佣金</h2>
        <p class="sub">把服务商上架的官网主题、区块和建站服务推荐给客户：买家 30 天内经你的链接下单，佣金按卖家设的比例从卖家收入里扣给你，结算走「推广收益」。</p>
      </div>
      <div class="actions">
        <ElButton :icon="Refresh" @click="load">刷新</ElButton>
        <ElButton @click="goEarnings">佣金明细</ElButton>
      </div>
    </div>
    <ElAlert v-if="demo" class="mb" type="info" :closable="false" show-icon title="分销接口还在上线中，下面是演示数据" />

    <ElTabs v-model="tab">
      <ElTabPane label="选品库" name="pool">
        <div class="filters">
          <ElInput v-model="poolQ.q" :prefix-icon="Search" clearable placeholder="搜索商品" style="width: 240px" />
          <ElSelect v-model="poolQ.kind" style="width: 150px">
            <ElOption label="全部类型" value="" />
            <ElOption v-for="k in SITE_KINDS" :key="k" :label="KIND_TEXT[k]" :value="k" />
          </ElSelect>
          <ElSelect v-model="poolQ.sort" style="width: 150px">
            <ElOption label="比例从高到低" value="rate" />
            <ElOption label="销量" value="sales" />
            <ElOption label="最新" value="new" />
          </ElSelect>
        </div>
        <ElTable v-loading="poolLoading" :data="pool" empty-text="暂时没有开放分销的商品">
          <ElTableColumn label="商品" min-width="200">
            <template #default="{ row }">
              <div class="prod">
                <ElButton v-if="detailOf(row)" link type="primary" class="prod-title" @click="openDetail(row)">{{ row.title }}</ElButton>
                <span v-else class="prod-title">{{ row.title }}</span>
                <ElTag size="small" effect="plain">{{ KIND_TEXT[row.kind as keyof typeof KIND_TEXT] }}</ElTag>
              </div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="售价" width="110">
            <template #default="{ row }">{{ row.price_from_cents !== null ? `${yuan(row.price_from_cents)} 起` : '—' }}</template>
          </ElTableColumn>
          <ElTableColumn label="分销比例" width="100">
            <template #default="{ row }">{{ row.rate_percent }}%</template>
          </ElTableColumn>
          <ElTableColumn label="预估单笔佣金" width="130">
            <template #default="{ row }">{{ estimateText(row.est_commission_cents, row.price_from_cents, row.rate_percent) }}</template>
          </ElTableColumn>
          <ElTableColumn label="销量" prop="sales" width="80" />
          <ElTableColumn label="操作" width="150" fixed="right">
            <template #default="{ row }">
              <ElButton v-if="row.own" link disabled>自己的商品</ElButton>
              <ElButton v-else link type="primary" :loading="creating === row.product_id" @click="makeLink(row)">
                {{ row.has_link ? '链接与海报' : '生成链接' }}
              </ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
        <ElPagination
          v-if="poolTotal > poolQ.per_page"
          v-model:current-page="poolQ.page"
          class="pager"
          layout="prev, pager, next, total"
          :page-size="poolQ.per_page"
          :total="poolTotal"
          @current-change="loadPool"
        />
      </ElTabPane>

      <ElTabPane label="我的链接" name="links">
        <ElTable v-loading="linksLoading" :data="links" empty-text="还没有生成过分销链接，去选品库挑一个">
          <ElTableColumn label="商品" min-width="180">
            <template #default="{ row }">
              <ElButton v-if="detailOf(row)" link type="primary" @click="openDetail(row)">{{ row.product_title }}</ElButton>
              <span v-else>{{ row.product_title }}</span>
            </template>
          </ElTableColumn>
          <ElTableColumn label="分销码" prop="code" width="110" />
          <ElTableColumn label="比例" width="80">
            <template #default="{ row }">{{ row.rate_percent }}%</template>
          </ElTableColumn>
          <ElTableColumn label="点击" prop="clicks" width="80" />
          <ElTableColumn label="下单" prop="orders" width="80" />
          <ElTableColumn label="成交额" width="110">
            <template #default="{ row }">{{ yuan(row.gmv_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="预估佣金" width="110">
            <template #default="{ row }">{{ yuan(row.commission_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="生成时间" width="150">
            <template #default="{ row }">{{ fmtTime(row.created_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="120" fixed="right">
            <template #default="{ row }">
              <ElButton link type="primary" @click="showPoster(row, row.poster?.distributor_name ?? '', row.poster?.price_from_cents != null ? `${yuan(row.poster.price_from_cents)} 起` : '')">链接与海报</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
      </ElTabPane>

      <ElTabPane label="业绩与订单" name="stats">
        <div class="filters">
          <ElSelect v-model="days" style="width: 140px">
            <ElOption label="近 7 天" :value="7" />
            <ElOption label="近 30 天" :value="30" />
            <ElOption label="近 90 天" :value="90" />
          </ElSelect>
        </div>
        <div v-loading="statsLoading" class="cards">
          <ElCard v-for="c in statCards" :key="c.label" shadow="never" class="card">
            <div class="label">{{ c.label }}</div>
            <div class="value">{{ c.value }}</div>
            <div v-if="c.hint" class="hint">{{ c.hint }}</div>
          </ElCard>
        </div>
        <h4 class="sec">分销订单</h4>
        <ElTable :data="orders" empty-text="还没有经你的链接成交的订单">
          <ElTableColumn label="订单号" prop="order_no" width="170" />
          <ElTableColumn label="商品" prop="product_title" min-width="160" />
          <ElTableColumn label="买家" prop="buyer_name" min-width="140" />
          <ElTableColumn label="实付" width="110">
            <template #default="{ row }">{{ yuan(row.amount_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="比例" width="80">
            <template #default="{ row }">{{ row.rate_percent }}%</template>
          </ElTableColumn>
          <ElTableColumn label="佣金" width="110">
            <template #default="{ row }">{{ yuan(row.commission_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="110">
            <template #default="{ row }">
              <ElTag :type="ORDER_STATUS[row.status as keyof typeof ORDER_STATUS].type" size="small">{{ ORDER_STATUS[row.status as keyof typeof ORDER_STATUS].text }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="下单时间" width="150">
            <template #default="{ row }">{{ fmtTime(row.created_at) }}</template>
          </ElTableColumn>
        </ElTable>
        <ElPagination
          v-if="ordersTotal > orderQ.per_page"
          v-model:current-page="orderQ.page"
          class="pager"
          layout="prev, pager, next, total"
          :page-size="orderQ.per_page"
          :total="ordersTotal"
          @current-change="loadStats"
        />
      </ElTabPane>

      <ElTabPane label="我的商品分销设置" name="seller">
        <ElAlert class="mb" type="info" :closable="false" show-icon>
          给自己上架的主题、区块、建站服务设分销比例（0–30% 整数）：平台抽成先算，分销佣金从你到手的部分里扣；改动只对之后的订单生效。设为 0 即不开放分销。
        </ElAlert>
        <ElTable v-loading="sellerLoading" :data="seller" empty-text="你还没有上架的商品">
          <ElTableColumn label="商品" min-width="200">
            <template #default="{ row }">
              <span class="prod-title">{{ row.title }}</span>
              <ElTag size="small" effect="plain" class="ml">{{ KIND_TEXT[row.kind as keyof typeof KIND_TEXT] }}</ElTag>
            </template>
          </ElTableColumn>
          <ElTableColumn label="售价" width="110">
            <template #default="{ row }">{{ row.price_from_cents !== null ? `${yuan(row.price_from_cents)} 起` : '—' }}</template>
          </ElTableColumn>
          <ElTableColumn label="分销比例" width="110">
            <template #default="{ row }">{{ row.distributable ? `${row.rate_percent}%` : '不支持' }}</template>
          </ElTableColumn>
          <ElTableColumn label="最近修改" width="150">
            <template #default="{ row }">{{ fmtTime(row.rate_updated_at) }}</template>
          </ElTableColumn>
          <ElTableColumn label="操作" width="110" fixed="right">
            <template #default="{ row }">
              <ElButton link type="primary" :disabled="!row.distributable" @click="editRate(row)">设置</ElButton>
            </template>
          </ElTableColumn>
        </ElTable>
        <ElEmpty v-if="!sellerLoading && !seller.length" description="上架商品在「应用市场 → 我的商品」里管理" :image-size="60" />
      </ElTabPane>
    </ElTabs>

    <PosterDialog v-model="poster.open" :link="poster.link" :seller="poster.seller" :price-text="poster.price" />

    <ElDialog v-model="rateDlg.open" title="分销比例" width="420px">
      <ElForm label-width="90px" @submit.prevent>
        <ElFormItem label="商品">{{ rateDlg.row?.title }}</ElFormItem>
        <ElFormItem label="分销比例" :error="rateErr">
          <ElInputNumber v-model="rateDlg.value" :min="0" :max="MAX_RATE_PERCENT" :step="1" :precision="0" />
          <span class="unit">%</span>
        </ElFormItem>
      </ElForm>
      <p class="hint">只对保存之后产生的订单生效；已下单的按下单时的比例计算。</p>
      <template #footer>
        <ElButton @click="rateDlg.open = false">取消</ElButton>
        <ElButton type="primary" :loading="rateDlg.saving" :disabled="Boolean(rateErr)" @click="saveRate">保存</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped>
.dist-page {
  padding: 16px;
}
.head {
  display: flex;
  justify-content: space-between;
  align-items: flex-start;
  gap: 12px;
}
.head h2 {
  margin: 0;
  font-size: 18px;
}
.sub {
  margin: 4px 0 12px;
  color: var(--el-text-color-secondary);
  font-size: 13px;
}
.actions {
  display: flex;
  gap: 8px;
}
.mb {
  margin-bottom: 12px;
}
.ml {
  margin-left: 6px;
}
.filters {
  display: flex;
  gap: 8px;
  margin-bottom: 12px;
  flex-wrap: wrap;
}
.prod {
  display: flex;
  align-items: center;
  gap: 6px;
}
.prod-title {
  font-weight: 500;
}
.pager {
  margin-top: 12px;
  justify-content: flex-end;
}
.cards {
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(180px, 1fr));
  gap: 12px;
  margin-bottom: 16px;
}
.card .label {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
.card .value {
  font-size: 22px;
  font-weight: 600;
  margin: 4px 0;
}
.card .hint {
  font-size: 12px;
  color: var(--el-text-color-placeholder);
}
.sec {
  margin: 8px 0;
}
.unit {
  margin-left: 6px;
}
.hint {
  font-size: 12px;
  color: var(--el-text-color-secondary);
}
</style>
