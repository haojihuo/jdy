<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  ElAlert,
  ElButton,
  ElDatePicker,
  ElDialog,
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
  ElTag,
} from 'element-plus';
import { Plus, Refresh } from '@element-plus/icons-vue';
import { formatCents, formatDateTime } from '@/components/billing/billing-format';
import { MoneyInput, handleSellerError } from '@/components/market-seller';
import { changeCampaignStatus, fetchCampaign, fetchCampaigns, saveCampaign } from '@/service/api/market-admin';

/**
 * 平台管理 · 应用市场 · 市场活动（契约 §8 platform-manage_market-promo；后端 MA Promo，字段照 PromoController / PromoEngine）。
 *
 *   FLASH_SALE 限时折扣、BUNDLE_DEAL 组合活动  ← 开关 flash_sale；必须有活动商品（items: sku_id + 活动价 + 库存）才能启用
 *   COUPON 优惠券、FULL_REDUCTION 满减、ADD_ON_PURCHASE 加价购 ← 开关 coupon；规则按类型填表，数值由服务端校验（PromoRules）
 * 只有草稿能改；进行中的活动只能结束或取消。本页建的都是平台承担（bearer = PLATFORM）的活动，伙伴活动入口在伙伴端。
 * 活动价不能高于标价、划线价按近 30 天最低成交价（K10）——服务端校验，这里只做提示。
 */
defineOptions({ name: 'PlatformManageMarketPromo' });

const KINDS: Record<string, { label: string; feature: string; items: boolean; tpl: Record<string, any> }> = {
  FLASH_SALE: { label: '限时折扣', feature: '限时折扣', items: true, tpl: {} },
  BUNDLE_DEAL: { label: '组合活动', feature: '限时折扣', items: true, tpl: {} },
  COUPON: {
    label: '优惠券',
    feature: '优惠券',
    items: false,
    tpl: { type: 'AMOUNT', value: 5000, threshold_cents: 0, max_off_cents: null, per_company_limit: 1, total: 1000, valid_days: 30, scope: {} },
  },
  FULL_REDUCTION: {
    label: '满减',
    feature: '优惠券',
    items: false,
    tpl: { tiers: [{ threshold_cents: 100000, off_cents: 10000 }], scope: {} },
  },
  ADD_ON_PURCHASE: { label: '加价购', feature: '优惠券', items: true, tpl: { threshold_cents: 100000, scope: {} } },
};

const STATUS: Record<string, { label: string; type: 'info' | 'success' | 'warning' | 'danger' }> = {
  DRAFT: { label: '草稿', type: 'info' },
  ACTIVE: { label: '进行中', type: 'success' },
  ENDED: { label: '已结束', type: 'info' },
  CANCELLED: { label: '已取消', type: 'warning' },
};

const loading = ref(false);
const rows = ref<Api.MarketAdmin.Campaign[]>([]);
const total = ref(0);
const query = reactive({ kind: '', status: '', page: 1, per_page: 20 });

async function load() {
  loading.value = true;
  try {
    const r = await fetchCampaigns({ kind: query.kind || undefined, status: query.status || undefined, page: query.page, per_page: query.per_page });
    rows.value = r.items;
    total.value = r.total;
  } catch (e) {
    handleSellerError(e, '加载活动失败');
  } finally {
    loading.value = false;
  }
}

// ---------------- 编辑 ----------------
const visible = ref(false);
const saving = ref(false);
const editId = ref<number | undefined>();
const form = reactive({
  kind: 'FLASH_SALE',
  name: '',
  range: null as [string, string] | null,
  budget_cents: null as number | null,
  rules: {} as Record<string, any>,
  productIds: '',
  items: [] as { sku_id: number | undefined; promo_price_cents: number | null; stock: number | null }[],
});
const kindMeta = computed(() => KINDS[form.kind]);
const editable = ref(true);

async function open(c?: Api.MarketAdmin.Campaign) {
  editId.value = c?.id;
  editable.value = !c || c.status === 'DRAFT';
  let detail: Record<string, any> | null = null;
  if (c) {
    // 详情带活动商品 items；取不到就按列表行编辑（items 为空）
    detail = await fetchCampaign(c.id).catch((e) => {
      handleSellerError(e, '加载活动商品失败');
      return null;
    });
  }
  form.kind = c?.kind ?? 'FLASH_SALE';
  form.name = c?.name ?? '';
  form.range = c?.starts_at && c?.ends_at ? [String(c.starts_at), String(c.ends_at)] : null;
  form.budget_cents = c?.budget_cents ?? null;
  setRules(c?.rules ?? KINDS[form.kind].tpl);
  form.items = ((detail?.items as any[]) ?? []).map((i) => ({ sku_id: i.sku_id, promo_price_cents: i.promo_price_cents ?? null, stock: i.stock ?? null }));
  visible.value = true;
}

/** 深拷贝一份再编辑，免得改到列表行 / 模板；适用商品用逗号分隔的 id 编辑 */
function setRules(raw: Record<string, any>) {
  const r = JSON.parse(JSON.stringify(raw ?? {})) as Record<string, any>;
  if (form.kind === 'FULL_REDUCTION' && !Array.isArray(r.tiers)) r.tiers = [];
  form.rules = r;
  form.productIds = ((r.scope?.product_ids ?? []) as number[]).join(', ');
}

function onKind() {
  setRules(KINDS[form.kind].tpl);
}

/** 提交的规则：去掉空值，适用范围从输入框转成数字列表 */
function buildRules(): Record<string, any> | null {
  if (!['COUPON', 'FULL_REDUCTION', 'ADD_ON_PURCHASE'].includes(form.kind)) return null;
  const ids = form.productIds
    .split(/[^0-9]+/)
    .map(Number)
    .filter((x) => x > 0);
  const scope = { ...(form.rules.scope ?? {}), product_ids: ids };
  return Object.fromEntries(Object.entries({ ...form.rules, scope }).filter(([, v]) => v !== null && v !== undefined && v !== ''));
}

async function submit() {
  if (!form.name.trim()) {
    ElMessage.warning('请填写活动名称');
    return;
  }
  const body: Record<string, any> = {
    name: form.name,
    starts_at: form.range?.[0] ?? null,
    ends_at: form.range?.[1] ?? null,
    budget_cents: form.budget_cents,
    rules: buildRules(),
  };
  if (kindMeta.value.items) {
    body.items = form.items.filter((i) => i.sku_id).map((i) => ({ sku_id: i.sku_id, promo_price_cents: i.promo_price_cents, stock: i.stock }));
  }
  if (!editId.value) body.kind = form.kind;
  saving.value = true;
  try {
    await saveCampaign(body, editId.value);
    ElMessage.success('已保存为草稿');
    visible.value = false;
    load();
  } catch (e) {
    handleSellerError(e, '保存失败');
  } finally {
    saving.value = false;
  }
}

async function changeStatus(c: Api.MarketAdmin.Campaign, to: 'activate' | 'end' | 'cancel') {
  const text = { activate: '启用后立即对买家生效', end: '结束后不再生效，已领的券到期前仍可用', cancel: '取消后不能恢复' }[to];
  try {
    await ElMessageBox.confirm(text, `确认${{ activate: '启用', end: '结束', cancel: '取消' }[to]}「${c.name}」？`, { type: 'warning' });
    await changeCampaignStatus(c.id, to);
    ElMessage.success('已更新');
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
        <h2>市场活动</h2>
        <p>限时折扣、组合活动、优惠券、满减、加价购（平台承担）。各类活动受对应开关控制，关闭时不能新建与启用。</p>
      </div>
      <div class="pp-head__actions">
        <ElButton :icon="Plus" type="primary" @click="open()">新建活动</ElButton>
        <ElButton :icon="Refresh" @click="load">刷新</ElButton>
      </div>
    </div>

    <div class="pp-card">
      <div class="ms-toolbar">
        <ElSelect v-model="query.kind" placeholder="类型" clearable @change="load">
          <ElOption v-for="(m, k) in KINDS" :key="k" :value="k" :label="m.label" />
        </ElSelect>
        <ElSelect v-model="query.status" placeholder="状态" clearable @change="load">
          <ElOption v-for="(m, k) in STATUS" :key="k" :value="k" :label="m.label" />
        </ElSelect>
      </div>
      <ElTable v-loading="loading" :data="rows" size="small">
        <ElTableColumn label="活动" min-width="200">
          <template #default="{ row }">
            <b>{{ row.name }}</b>
            <div class="ms-sub ms-mono">{{ row.code }}</div>
          </template>
        </ElTableColumn>
        <ElTableColumn label="类型" width="100">
          <template #default="{ row }">{{ KINDS[row.kind]?.label ?? row.kind }}</template>
        </ElTableColumn>
        <ElTableColumn label="时间" width="230">
          <template #default="{ row }">{{ formatDateTime(row.starts_at) }} ~ {{ formatDateTime(row.ends_at) }}</template>
        </ElTableColumn>
        <ElTableColumn label="预算 / 已用" width="170">
          <template #default="{ row }">{{ formatCents(row.budget_cents) }} / {{ formatCents(row.used_cents) }}</template>
        </ElTableColumn>
        <ElTableColumn label="已发券" width="80" prop="issued" />
        <ElTableColumn label="状态" width="90">
          <template #default="{ row }">
            <ElTag size="small" :type="STATUS[row.status]?.type ?? 'info'">{{ STATUS[row.status]?.label ?? row.status }}</ElTag>
          </template>
        </ElTableColumn>
        <ElTableColumn label="" width="200" fixed="right">
          <template #default="{ row }">
            <ElButton link type="primary" @click="open(row)">{{ row.status === 'DRAFT' ? '编辑' : '查看' }}</ElButton>
            <ElButton v-if="row.status === 'DRAFT'" link type="success" @click="changeStatus(row, 'activate')">启用</ElButton>
            <ElButton v-if="row.status === 'ACTIVE'" link type="warning" @click="changeStatus(row, 'end')">结束</ElButton>
            <ElButton v-if="['DRAFT', 'ACTIVE'].includes(row.status)" link type="danger" @click="changeStatus(row, 'cancel')">取消</ElButton>
          </template>
        </ElTableColumn>
      </ElTable>
      <div class="ms-pager">
        <ElPagination v-model:current-page="query.page" :page-size="query.per_page" :total="total" layout="total, prev, pager, next" @current-change="load" />
      </div>
    </div>

    <ElDialog v-model="visible" :title="editId ? (editable ? '编辑活动' : '查看活动') : '新建活动'" width="720px">
      <ElAlert v-if="!editable" type="info" :closable="false" show-icon title="只有草稿能改；进行中的活动请先结束。" class="mpr-alert" />
      <ElForm label-width="96px" :disabled="!editable">
        <ElFormItem label="类型" required>
          <ElSelect v-model="form.kind" :disabled="!!editId" @change="onKind">
            <ElOption v-for="(m, k) in KINDS" :key="k" :value="k" :label="`${m.label}（开关：${m.feature}）`" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="名称" required>
          <ElInput v-model="form.name" maxlength="128" />
        </ElFormItem>
        <ElFormItem label="活动时间">
          <ElDatePicker
            v-model="form.range"
            type="datetimerange"
            value-format="YYYY-MM-DD HH:mm:ss"
            start-placeholder="开始"
            end-placeholder="结束"
          />
        </ElFormItem>
        <ElFormItem label="预算">
          <MoneyInput v-model="form.budget_cents" />
        </ElFormItem>
        <template v-if="form.kind === 'COUPON'">
          <ElFormItem label="优惠方式" required>
            <ElSelect v-model="form.rules.type" class="mpr-w" @change="form.rules.value = null">
              <ElOption value="AMOUNT" label="减固定金额" />
              <ElOption value="PERCENT" label="按比例减" />
            </ElSelect>
          </ElFormItem>
          <ElFormItem v-if="form.rules.type === 'PERCENT'" label="减免比例" required>
            <ElInputNumber v-model="form.rules.value" :min="1" :max="99" :precision="0" />
            <span class="ms-sub">%（填 10 就是减 10%，相当于打九折）</span>
          </ElFormItem>
          <ElFormItem v-else label="减免金额" required><MoneyInput v-model="form.rules.value" /></ElFormItem>
          <ElFormItem v-if="form.rules.type === 'PERCENT'" label="最多减免"><MoneyInput v-model="form.rules.max_off_cents" placeholder="设了预算时必填" /></ElFormItem>
          <ElFormItem label="使用门槛"><MoneyInput v-model="form.rules.threshold_cents" placeholder="0 = 无门槛" /></ElFormItem>
          <ElFormItem label="发放总量"><ElInputNumber v-model="form.rules.total" :min="1" :precision="0" :controls="false" placeholder="空 = 不限" /></ElFormItem>
          <ElFormItem label="每企业限领"><ElInputNumber v-model="form.rules.per_company_limit" :min="1" :max="100" :precision="0" /></ElFormItem>
          <ElFormItem label="有效天数">
            <ElInputNumber v-model="form.rules.valid_days" :min="1" :max="3650" :precision="0" :controls="false" placeholder="空 = 到活动结束" />
            <span class="ms-sub">从领取那天算；活动结束后，已领的券到期前还能用</span>
          </ElFormItem>
        </template>
        <ElFormItem v-if="form.kind === 'FULL_REDUCTION'" label="满减档位" required>
          <div class="mpr-items">
            <div v-for="(t, idx) in form.rules.tiers ?? []" :key="idx" class="mpr-items__row">
              <span>满</span><MoneyInput v-model="t.threshold_cents" /><span>减</span><MoneyInput v-model="t.off_cents" />
              <ElButton link type="danger" @click="form.rules.tiers.splice(idx, 1)">移除</ElButton>
            </div>
            <ElButton size="small" @click="form.rules.tiers.push({ threshold_cents: null, off_cents: null })">加一档</ElButton>
            <div class="ms-sub">一件商品只享受一个满减活动，自动取最划算的；预算用完自动停。</div>
          </div>
        </ElFormItem>
        <ElFormItem v-if="form.kind === 'ADD_ON_PURCHASE'" label="使用门槛"><MoneyInput v-model="form.rules.threshold_cents" /></ElFormItem>
        <ElFormItem v-if="['COUPON', 'FULL_REDUCTION'].includes(form.kind)" label="适用商品">
          <ElInput v-model="form.productIds" placeholder="商品 ID，用逗号隔开；空 = 全部商品" />
        </ElFormItem>
        <ElFormItem v-if="kindMeta.items" label="活动商品">
          <div class="mpr-items">
            <div v-for="(it, idx) in form.items" :key="idx" class="mpr-items__row">
              <ElInputNumber v-model="it.sku_id" :min="1" :controls="false" placeholder="SKU ID" />
              <MoneyInput v-model="it.promo_price_cents" placeholder="活动价（元）" />
              <ElInputNumber v-model="it.stock" :min="0" :controls="false" placeholder="库存（空=不限）" />
              <ElButton link type="danger" @click="form.items.splice(idx, 1)">移除</ElButton>
            </div>
            <ElButton size="small" @click="form.items.push({ sku_id: undefined, promo_price_cents: null, stock: null })">加商品</ElButton>
            <div class="ms-sub">活动价不能高于标价；限时折扣至少要有一个商品才能启用。</div>
          </div>
        </ElFormItem>
      </ElForm>
      <template #footer>
        <ElButton @click="visible = false">关闭</ElButton>
        <ElButton v-if="editable" type="primary" :loading="saving" @click="submit">保存草稿</ElButton>
      </template>
    </ElDialog>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;

.mpr-w {
  width: 180px;
}

.mpr-alert {
  margin-bottom: 12px;
}

.mpr-items {
  display: flex;
  flex-direction: column;
  gap: 6px;
  width: 100%;

  &__row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 6px;
  }
}
</style>
