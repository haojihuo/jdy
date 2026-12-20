<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue';
import {
  ElButton,
  ElDialog,
  ElDrawer,
  ElForm,
  ElFormItem,
  ElInput,
  ElInputNumber,
  ElMessage,
  ElMessageBox,
  ElOption,
  ElPagination,
  ElSelect,
  ElTable,
  ElTableColumn,
} from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { formatCents, formatDateTime } from '@/components/billing/billing-format';
import { MoneyInput, QUOTE_STATUS, SellerFeatureOff, SellerStatusTag, featureName, handleSellerError, isFeatureOff, optionsOf } from '@/components/market-seller';
import { actAdminQuote, adminSendQuote, fetchAdminQuote, fetchAdminQuotes } from '@/service/api/market-admin';

/**
 * 平台管理 · 应用市场 · 询价报价监管（契约 §8 platform-manage_market-quotes；后端 MS2 Quote；开关 quote，三期）。
 *
 * 伙伴商品平台不参与报价，只监管：看需求单与报价是否异常（飞单、报价远离同类价、长期不响应），可写原因关闭（留审计）。
 * 平台自营商品（owner_partner_id = 0）由平台在这里报价、撤回、婉拒。报价接受后生成的专属 SKU 只对该企业可见、到期失效（MA createPrivateSku）。
 */
defineOptions({ name: 'PlatformManageMarketQuotes' });

const loading = ref(false);
const rows = ref<(Api.MarketPartner.Quote & { partner_name?: string; company_id?: number })[]>([]);
const total = ref(0);
const off = ref<{ off: boolean; feature?: string; notReady?: boolean }>({ off: false });
const query = reactive({ q: '', status: '', page: 1, per_page: 20 });
const detail = ref<(Api.MarketPartner.Quote & { partner_name?: string; company_id?: number }) | null>(null);

async function load() {
  loading.value = true;
  try {
    const r = await fetchAdminQuotes({ q: query.q || undefined, status: query.status || undefined, page: query.page, per_page: query.per_page });
    rows.value = r.items;
    total.value = r.total;
    off.value = { off: false };
  } catch (e) {
    off.value = isFeatureOff(e);
    if (!off.value.off) handleSellerError(e, '加载询价失败');
  } finally {
    loading.value = false;
  }
}

const noOf = (q: Api.MarketPartner.Quote) => String(q.request_no ?? q.quote_no ?? '');
const selfRun = (q: Api.MarketPartner.Quote) => Number(q.owner_partner_id ?? 0) === 0;
const liveQuoteNo = (q: Api.MarketPartner.Quote) => ((q.quotes ?? []) as Record<string, any>[]).find((x) => x.status === 'SENT')?.quote_no as string | undefined;

async function open(row: Api.MarketPartner.Quote) {
  detail.value = row;
  try {
    const d = await fetchAdminQuote(noOf(row));
    const last = ((d.quotes ?? []) as Record<string, any>[])[0];
    detail.value = { ...row, ...d, quote_no: d.request_no, title: d.product_title, valid_until: d.offer_valid_until, offer_note: last?.note ?? null } as Api.MarketPartner.Quote;
  } catch (e) {
    handleSellerError(e, '详情加载失败');
  }
}

// —— 自营商品报价 ——
const offerOpen = ref(false);
const saving = ref(false);
const offer = reactive({ price_cents: null as number | null, valid_days: 7, note: '' });

async function sendOffer() {
  if (!detail.value) return;
  if (!offer.price_cents) {
    ElMessage.warning('请填写报价金额');
    return;
  }
  saving.value = true;
  try {
    await adminSendQuote(noOf(detail.value), { price_cents: offer.price_cents, valid_days: offer.valid_days, note: offer.note.trim() || undefined });
    ElMessage.success('报价已发出');
    offerOpen.value = false;
    await open(detail.value);
    load();
  } catch (e) {
    handleSellerError(e, '报价失败');
  } finally {
    saving.value = false;
  }
}

async function withdraw(q: Api.MarketPartner.Quote) {
  try {
    await ElMessageBox.confirm('撤回后买家不能再接受这份报价。', '撤回报价', { type: 'warning' });
    await actAdminQuote(noOf(q), 'withdraw', { quote_no: liveQuoteNo(q) });
    ElMessage.success('已撤回');
    await open(q);
    load();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '操作失败');
  }
}

async function act(q: Api.MarketPartner.Quote, act: 'close' | 'decline') {
  try {
    const { value } = await ElMessageBox.prompt(
      act === 'close' ? '关闭后买卖双方都不能再报价 / 接受，原因买家会看到：' : '原因买家会看到：',
      act === 'close' ? '关闭需求单' : '婉拒询价',
      { inputValidator: (v) => !!v?.trim() || '请填写原因', type: 'warning' },
    );
    await actAdminQuote(noOf(q), act, { reason: value.trim() });
    ElMessage.success('已处理');
    detail.value = null;
    load();
  } catch (e) {
    if (e !== 'cancel' && e !== 'close') handleSellerError(e, '操作失败');
  }
}

onMounted(load);
</script>

<template>
  <div class="pp-page">
    <div class="pp-head">
      <div>
        <h2>询价报价监管</h2>
        <p>买家需求单与服务商报价的监管。伙伴商品由伙伴报价，平台只处理异常；平台自营商品在这里报价。</p>
      </div>
      <div class="pp-head__actions">
        <ElButton :icon="Refresh" @click="load">刷新</ElButton>
      </div>
    </div>

    <div class="pp-card">
      <SellerFeatureOff v-if="off.off" :feature="off.feature ? featureName(off.feature) : '询价报价'" :not-ready="off.notReady" @retry="load" />
      <template v-else>
        <div class="ms-toolbar">
          <ElInput v-model="query.q" placeholder="需求单号" clearable @keyup.enter="load" @clear="load" />
          <ElSelect v-model="query.status" placeholder="全部状态" clearable @change="load">
            <ElOption v-for="o in optionsOf(QUOTE_STATUS)" :key="o.value" :value="o.value" :label="o.label" />
          </ElSelect>
        </div>
        <ElTable v-loading="loading" :data="rows" size="small" @row-click="(r: any) => open(r)">
          <ElTableColumn label="需求" min-width="200">
            <template #default="{ row }">
              <b>{{ row.product_title || row.title || '—' }}</b>
              <div class="ms-sub ms-mono">{{ row.quote_no }}</div>
            </template>
          </ElTableColumn>
          <ElTableColumn label="买家企业" width="100">
            <template #default="{ row }">{{ row.company_id ?? row.buyer_label ?? '—' }}</template>
          </ElTableColumn>
          <ElTableColumn label="服务商" min-width="140">
            <template #default="{ row }">{{ row.partner_name || (selfRun(row) ? '平台自营' : `服务商 #${row.owner_partner_id}`) }}</template>
          </ElTableColumn>
          <ElTableColumn label="预算 / 报价" width="200">
            <template #default="{ row }">{{ formatCents(row.budget_cents) }} / {{ formatCents(row.offer_cents) }}</template>
          </ElTableColumn>
          <ElTableColumn label="状态" width="110">
            <template #default="{ row }">
              <SellerStatusTag :map="QUOTE_STATUS" :value="row.status" />
            </template>
          </ElTableColumn>
          <ElTableColumn label="时间" width="150">
            <template #default="{ row }">{{ formatDateTime(row.created_at) }}</template>
          </ElTableColumn>
        </ElTable>
        <div class="ms-pager">
          <ElPagination v-model:current-page="query.page" :page-size="query.per_page" :total="total" layout="total, prev, pager, next" @current-change="load" />
        </div>
      </template>
    </div>

    <ElDrawer :model-value="!!detail" size="520px" title="需求单详情" @close="detail = null">
      <template v-if="detail">
        <dl class="pp-kv">
          <div>
            <dt>单号</dt>
            <dd class="ms-mono">{{ detail.quote_no || detail.id }}</dd>
          </div>
          <div>
            <dt>状态</dt>
            <dd><SellerStatusTag :map="QUOTE_STATUS" :value="detail.status" /></dd>
          </div>
          <div>
            <dt>预算</dt>
            <dd>{{ formatCents(detail.budget_cents) }}</dd>
          </div>
          <div>
            <dt>报价</dt>
            <dd>{{ formatCents(detail.offer_cents) }}</dd>
          </div>
          <div>
            <dt>报价有效期</dt>
            <dd>{{ formatDateTime(detail.valid_until) }}</dd>
          </div>
          <div>
            <dt>关联商品</dt>
            <dd>{{ detail.product_id ? `#${detail.product_id}` : '—' }}</dd>
          </div>
        </dl>
        <div class="ms-section-title">需求描述</div>
        <p class="mq-text">{{ detail.requirement || '—' }}</p>
        <div class="ms-section-title">报价说明</div>
        <p class="mq-text">{{ detail.offer_note || '—' }}</p>
        <div v-if="['OPEN', 'QUOTED'].includes(detail.status)" class="pp-actions">
          <template v-if="selfRun(detail)">
            <ElButton type="primary" @click="offerOpen = true">{{ liveQuoteNo(detail) ? '修改报价' : '报价' }}</ElButton>
            <ElButton v-if="liveQuoteNo(detail)" @click="withdraw(detail)">撤回报价</ElButton>
            <ElButton @click="act(detail, 'decline')">婉拒</ElButton>
          </template>
          <ElButton type="danger" plain @click="act(detail, 'close')">关闭需求单</ElButton>
        </div>
      </template>
    </ElDrawer>

    <ElDialog v-model="offerOpen" title="报价（平台自营商品）" width="480px" append-to-body>
      <ElForm label-width="90px">
        <ElFormItem label="整单总价" required><MoneyInput v-model="offer.price_cents" /></ElFormItem>
        <ElFormItem label="有效天数" required><ElInputNumber v-model="offer.valid_days" :min="1" :max="30" /></ElFormItem>
        <ElFormItem label="说明"><ElInput v-model="offer.note" type="textarea" :rows="3" maxlength="2000" /></ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="offerOpen = false">取消</ElButton>
        <ElButton type="primary" :loading="saving" @click="sendOffer">发送报价</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.mq-text {
  margin: 0;
  white-space: pre-wrap;
  line-height: 1.6;
}

:deep(.el-table__row) {
  cursor: pointer;
}
</style>
