<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import {
  ElAlert,
  ElButton,
  ElDatePicker,
  ElDialog,
  ElDrawer,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElSkeleton,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import { acceptMarketQuoteOffer, closeMarketQuote, createMarketQuote, declineMarketQuoteOffer, fetchMarketQuote, fetchMarketQuotes } from '@/service/api/market';
import MarketStatusTag from '@/components/market/market-status-tag.vue';
import { quoteStatusMeta } from '@/components/market/market-dict';
import { formatCents, formatDate, formatDateTime, stashCheckout } from '@/components/market/market-utils';
import { useMarketFeatures } from '@/components/market/market-features';
import { handleMarketError } from '@/components/market/use-market-error';

/**
 * 询价与报价（M1 §3.6，MS2，开关 quote）：对某个商品发起询价 → 这个商品的服务商报价 → 接受一份报价 →
 * 服务端生成专属规格（sku_id）→ 进确认订单。?create=1&product=&title= 从详情页过来直接打开发起框。一份报价只能下一单，金额是整单总价。
 */
defineOptions({ name: 'AppMarketQuotes' });

const route = useRoute();
const router = useRouter();
const features = useMarketFeatures();

const loading = ref(false);
const list = ref<Api.Market.QuoteRequest[]>([]);

async function load() {
  loading.value = true;
  try {
    list.value = (await fetchMarketQuotes({ per_page: 100 })).items;
  } catch (e) {
    handleMarketError(e, '询价加载失败');
  } finally {
    loading.value = false;
  }
}

// —— 发起 ——
const createOpen = ref(false);
const saving = ref(false);
const form = reactive({ title: '', requirement: '', product_code: '' as string, budget: undefined as number | undefined, expect_at: '' as string, contact: '' });

function openCreate() {
  form.title = typeof route.query.title === 'string' ? route.query.title : '';
  form.product_code = typeof route.query.product === 'string' ? route.query.product : '';
  form.requirement = '';
  form.budget = undefined;
  form.expect_at = '';
  form.contact = '';
  createOpen.value = true;
}

onMounted(() => {
  features.load();
  load();
  if (route.query.create === '1') openCreate();
  // MS2 报价通知链接 /app-market/quotes?no=<询价单号>
  else if (typeof route.query.no === 'string' && route.query.no) openQuote(route.query.no);
});

async function submit() {
  if (!form.title.trim() || form.requirement.trim().length < 10) {
    ElMessage.warning('填一下标题，需求至少写 10 个字');
    return;
  }
  // MS2 询价必须挂一个商品（报价生成的是该商品的专属规格）；没有现成商品的定制需求走「找服务商」
  if (!form.product_code) {
    ElMessage.warning('询价要针对某个商品：请先在商品详情页点「询价」；没有现成商品的定制需求，请到服务商名录直接联系服务商');
    return;
  }
  saving.value = true;
  try {
    const q = await createMarketQuote({
      title: form.title.trim(),
      requirement: form.requirement.trim(),
      product_code: form.product_code || null,
      budget_cents: form.budget ? Math.round(form.budget * 100) : null,
      expect_at: form.expect_at || null,
      contact: form.contact.trim() || null,
    });
    ElMessage.success('询价已发出，服务商报价后会通知你');
    createOpen.value = false;
    router.replace({ query: {} }).catch(() => undefined);
    await load();
    openQuote(q.quote_no ?? '');
  } catch (e) {
    handleMarketError(e, '提交失败');
  } finally {
    saving.value = false;
  }
}

// —— 详情 ——
const openId = ref<string | null>(null);
const detail = ref<Api.Market.QuoteRequest | null>(null);
const detailLoading = ref(false);

async function openQuote(no: string) {
  if (!no) return;
  openId.value = no;
  detailLoading.value = true;
  try {
    detail.value = await fetchMarketQuote(no);
  } catch (e) {
    handleMarketError(e, '加载失败');
  } finally {
    detailLoading.value = false;
  }
}

async function accept(o: Api.Market.QuoteOffer) {
  if (!detail.value) return;
  const ok = await ElMessageBox.confirm(`接受这份报价 ${formatCents(o.price_cents)}？这是整单总价，接受后进入确认订单付款；服务商同时能看到你的企业和联系方式。`, '接受报价', { type: 'info' })
    .then(() => true)
    .catch(() => false);
  if (!ok) return;
  try {
    const r = await acceptMarketQuoteOffer(detail.value.quote_no ?? '', o.quote_no ?? '');
    toCheckout(r.sku_id);
  } catch (e) {
    handleMarketError(e, '操作失败');
    // 报价刚被撤回 / 改价 / 过期：刷新给他看最新的
    openQuote(detail.value.quote_no ?? '');
  }
}

/** 接受了但还没下单（或没付款关单了）：有效期内可以继续 */
function toCheckout(skuId: number) {
  const k = stashCheckout({ from: 'items', input: { items: [{ sku_id: skuId, qty: 1 }] }, productCode: detail.value?.product_code ?? undefined });
  router.push({ name: 'app-market_checkout' as never, query: { k } });
}

async function declineOffer(o: Api.Market.QuoteOffer) {
  if (!detail.value) return;
  const ok = await ElMessageBox.confirm('询价还开着，服务商可以重新报价。', '不接受这份报价', { type: 'info' })
    .then(() => true)
    .catch(() => false);
  if (!ok) return;
  try {
    await declineMarketQuoteOffer(detail.value.quote_no ?? '', o.quote_no ?? '');
    ElMessage.success('已告诉服务商');
    openQuote(detail.value.quote_no ?? '');
    load();
  } catch (e) {
    handleMarketError(e, '操作失败');
  }
}

async function close() {
  if (!detail.value) return;
  const ok = await ElMessageBox.confirm('关闭后服务商不能再报价。', '关闭询价', { type: 'warning' })
    .then(() => true)
    .catch(() => false);
  if (!ok) return;
  try {
    await closeMarketQuote(detail.value.quote_no ?? '');
    ElMessage.success('已关闭');
    openId.value = null;
    load();
  } catch (e) {
    handleMarketError(e, '操作失败');
  }
}
</script>

<template>
  <div class="mk-page">
    <div class="mk-head">
      <div>
        <h2>询价与报价</h2>
        <p>价格要面议的商品在这里谈：说清需求，这个商品的服务商给你报价，满意就接受并下单。</p>
      </div>
      <div class="mk-head__actions">
        <ElButton type="primary" @click="router.push({ name: 'app-market_search' as never })">去挑商品询价</ElButton>
      </div>
    </div>

    <section class="mk-card">
      <ElSkeleton v-if="loading" :rows="5" animated />
      <ElEmpty v-else-if="!list.length" description="还没有询价" />
      <ElTable v-else :data="list" row-key="id" size="small" @row-click="(r: Api.Market.QuoteRequest) => openQuote(r.quote_no ?? '')">
        <ElTableColumn label="需求" min-width="260">
          <template #default="{ row }">
            <b>{{ row.title }}</b>
            <div class="mk-muted">{{ row.quote_no ?? `#${row.id}` }} · {{ formatDateTime(row.created_at) }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="状态" width="110">
          <template #default="{ row }"><MarketStatusTag :meta="quoteStatusMeta(row.status)" /></template>
        </ElTableColumn>
        <ElTableColumn label="报价" width="100" align="center">
          <template #default="{ row }">{{ row.offer_cents ? formatCents(row.offer_cents) : '—' }}</template>
        </ElTableColumn>
        <ElTableColumn label="预算" width="120" align="right">
          <template #default="{ row }">{{ row.budget_cents ? formatCents(row.budget_cents) : '—' }}</template>
        </ElTableColumn>
      </ElTable>
    </section>

    <ElDialog v-model="createOpen" title="发起询价" width="560px" append-to-body>
      <ElForm label-width="80px">
        <ElFormItem label="标题">
          <ElInput v-model="form.title" maxlength="60" placeholder="比如：设备点检系统定制" />
        </ElFormItem>
        <ElFormItem v-if="form.product_code" label="询价商品">
          <ElTag effect="plain">{{ form.product_code }}</ElTag>
        </ElFormItem>
        <ElFormItem label="需求说明">
          <ElInput v-model="form.requirement" type="textarea" :rows="6" maxlength="3000" show-word-limit placeholder="要管哪些事、多少人用、要对接什么、希望怎么验收" />
        </ElFormItem>
        <ElFormItem label="预算（元）">
          <ElInputNumber v-model="form.budget" :min="0" :controls="false" placeholder="选填" class="w-160px" />
        </ElFormItem>
        <ElFormItem label="联系方式">
          <ElInput v-model="form.contact" maxlength="100" placeholder="选填，接受报价后服务商才能看到" />
        </ElFormItem>
        <ElFormItem label="期望完成">
          <ElDatePicker v-model="form.expect_at" type="date" value-format="YYYY-MM-DD" placeholder="选填" />
        </ElFormItem>
      </ElForm>
      <ElAlert type="info" :closable="false" title="需求只发给这个商品的服务商。接受报价之前，对方看不到你是哪家企业和联系方式；需求里请不要写企业名和电话。" />
      <template #footer>
        <ElButton @click="createOpen = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" @click="submit">发出询价</ElButton>
      </template>
    </ElDialog>

    <ElDrawer :model-value="openId !== null" :title="detail?.title ?? '询价详情'" size="600px" append-to-body @close="openId = null">
      <ElSkeleton v-if="detailLoading" :rows="6" animated />
      <template v-else-if="detail">
        <div class="mkq__status">
          <MarketStatusTag :meta="quoteStatusMeta(detail.status)" size="default" />
          <ElButton v-if="['OPEN', 'QUOTED'].includes(detail.status)" link size="small" @click="close">关闭询价</ElButton>
        </div>
        <ElAlert v-if="detail.close_reason" type="info" :closable="false" show-icon class="mt-8px" :title="`原因：${detail.close_reason}`" />
        <ElAlert v-if="detail.order_no" type="success" :closable="false" show-icon class="mt-8px" :title="`已下单：${detail.order_no}`">
          <ElButton link type="primary" @click="router.push({ name: 'app-market_orders' as never, query: { no: detail.order_no } })">看订单</ElButton>
        </ElAlert>
        <ElAlert v-else-if="detail.sku_id" type="warning" :closable="false" show-icon class="mt-8px" title="报价已接受，还没下单">
          <ElButton type="primary" size="small" class="mt-6px" @click="toCheckout(Number(detail.sku_id))">去下单</ElButton>
        </ElAlert>
        <p class="mkq__req">{{ detail.requirement }}</p>
        <h4 class="mkq__h">报价（{{ detail.offers?.length ?? 0 }}）</h4>
        <ElEmpty v-if="!detail.offers?.length" description="还没有服务商报价" :image-size="60" />
        <div v-for="o in detail.offers ?? []" :key="o.id" class="mkq__offer">
          <header>
            <b>报价</b>
            <span class="mk-price">{{ formatCents(o.price_cents) }}</span>
          </header>
          <p v-if="o.spec" class="mkq__spec">{{ o.spec }}</p>
          <footer>
            <span v-if="o.valid_until" class="mk-muted">{{ formatDate(o.valid_until) }} 前有效</span>
            <span class="flex-1" />
            <template v-if="detail.status === 'QUOTED' && o.status === 'SENT'">
              <ElButton size="small" @click="declineOffer(o)">不接受</ElButton>
              <ElButton v-if="features.finance.value !== false" type="primary" size="small" @click="accept(o)">接受并下单</ElButton>
              <span v-else class="mk-muted">请有财务权限的同事来接受</span>
            </template>
            <MarketStatusTag v-else :meta="quoteStatusMeta(o.status)" />
          </footer>
        </div>
      </template>
    </ElDrawer>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/market/market-page.scss' as *;

.mkq {
  &__status {
    display: flex;
    align-items: center;
    justify-content: space-between;
  }

  &__req {
    margin: 12px 0;
    padding: 10px 12px;
    border-radius: 8px;
    font-size: 13px;
    line-height: 1.7;
    white-space: pre-wrap;
    background: var(--el-fill-color-lighter);
  }

  &__h {
    margin: 16px 0 8px;
    font-size: 14px;
  }

  &__offer {
    margin-bottom: 10px;
    padding: 12px 14px;
    border-radius: 10px;
    border: 1px solid var(--el-border-color-lighter);

    header,
    footer {
      display: flex;
      align-items: center;
      justify-content: space-between;
      gap: 8px;
    }
  }

  &__spec {
    margin: 8px 0;
    font-size: 13px;
    white-space: pre-wrap;
    color: var(--el-text-color-regular);
  }
}
</style>
