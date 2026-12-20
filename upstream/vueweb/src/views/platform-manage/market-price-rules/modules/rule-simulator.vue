<script setup lang="ts">
import { reactive, ref } from 'vue';
import {
  ElButton,
  ElEmpty,
  ElForm,
  ElFormItem,
  ElInputNumber,
  ElOption,
  ElRadioButton,
  ElRadioGroup,
  ElSelect,
  ElTable,
  ElTableColumn,
  ElTag,
} from 'element-plus';
import {
  MoneyInput,
  PRICING_MODES,
  PRODUCT_TYPES,
  PriceCheckPanel,
  handleSellerError,
  layerName,
  optionsOf,
} from '@/components/market-seller';
import { previewPartnerPolicy, simulatePricing } from '@/service/api/market-admin';

/**
 * 试算器 + 伙伴视角预览（M2 §4.6）。
 * 试算：选真实商品，或虚拟组合（类型 + 类目 + 伙伴等级 + 角色套餐 + 评分 + 地区）+ 价格 → ResolvedPolicy、trace、佣金拆解、到手。
 * 伙伴视角：选一个伙伴，看他在「定价助手 → 我的定价规则」里会看到什么（以可读文字列出字段、来源层、是否锁定）。
 */
defineOptions({ name: 'MarketRuleSimulator' });

const props = defineProps<{ mode: 'simulate' | 'preview'; categories: Api.MarketAdmin.Category[] }>();

const sim = reactive({
  target: 'virtual' as 'product' | 'virtual',
  product_id: null as number | null,
  product_type: 'APP_SYSTEM',
  category_id: null as number | null,
  partner_level: '',
  plan_id: null as number | null,
  score: 80,
  region: '',
  pricing_mode: 'ONE_TIME',
  price_cents: 398000 as number | null,
  promo_price_cents: null as number | null,
});
const simLoading = ref(false);
const simResult = ref<(Api.MarketPartner.PricingValidateResp & { policy?: Record<string, any> }) | null>(null);

async function runSim() {
  simLoading.value = true;
  try {
    const body: Record<string, any> = { pricing_mode: sim.pricing_mode, price_cents: sim.price_cents ?? 0 };
    if (sim.promo_price_cents) body.promo = { price_cents: sim.promo_price_cents };
    if (sim.target === 'product') body.product_id = sim.product_id;
    else
      body.virtual = {
        product_type: sim.product_type,
        category_id: sim.category_id,
        partner_level: sim.partner_level || null,
        plan_id: sim.plan_id,
        score: sim.score,
        region: sim.region || null,
      };
    const r = await simulatePricing(body);
    simResult.value = { ...r, errors: r?.errors ?? [], warnings: r?.warnings ?? [], allowed: r?.allowed ?? {} };
  } catch (e) {
    handleSellerError(e, '试算失败');
  } finally {
    simLoading.value = false;
  }
}

function exportSim() {
  if (!simResult.value) return;
  const blob = new Blob([JSON.stringify({ input: sim, result: simResult.value }, null, 2)], { type: 'application/json' });
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = `pricing-simulate-${Date.now()}.json`;
  a.click();
  URL.revokeObjectURL(a.href);
}

const pv = reactive({ partner_id: null as number | null, product_type: '', category_id: null as number | null });
const pvLoading = ref(false);
const pvFields = ref<Api.MarketPartner.PolicyField[]>([]);
const pvDone = ref(false);

async function runPreview() {
  if (!pv.partner_id) return;
  pvLoading.value = true;
  try {
    const r = await previewPartnerPolicy({
      partner_id: pv.partner_id,
      product_type: pv.product_type || undefined,
      category_id: pv.category_id ?? undefined,
    });
    pvFields.value = Array.isArray(r?.fields) ? r.fields : [];
    pvDone.value = true;
  } catch (e) {
    handleSellerError(e, '预览失败');
  } finally {
    pvLoading.value = false;
  }
}

function text(v: any) {
  if (v === null || v === undefined) return '—';
  return typeof v === 'object' ? JSON.stringify(v) : String(v);
}
</script>

<template>
  <div v-if="props.mode === 'simulate'" class="pp-split">
    <div class="pp-card">
      <h3 class="pp-card__title">输入</h3>
      <ElForm label-width="90px">
        <ElFormItem label="对象">
          <ElRadioGroup v-model="sim.target">
            <ElRadioButton value="virtual">虚拟商品</ElRadioButton>
            <ElRadioButton value="product">真实商品</ElRadioButton>
          </ElRadioGroup>
        </ElFormItem>
        <ElFormItem v-if="sim.target === 'product'" label="商品 ID">
          <ElInputNumber v-model="sim.product_id" :min="1" controls-position="right" />
        </ElFormItem>
        <template v-else>
          <ElFormItem label="商品类型">
            <ElSelect v-model="sim.product_type">
              <ElOption v-for="o in optionsOf(PRODUCT_TYPES)" :key="o.value" :value="o.value" :label="o.label" />
            </ElSelect>
          </ElFormItem>
          <ElFormItem label="类目">
            <ElSelect v-model="sim.category_id" clearable filterable>
              <ElOption v-for="c in categories.filter((x) => x.kind !== 'FRONT')" :key="c.id" :value="c.id" :label="c.name" />
            </ElSelect>
          </ElFormItem>
          <ElFormItem label="伙伴等级">
            <ElSelect v-model="sim.partner_level" clearable filterable allow-create placeholder="如 CERTIFIED / GOLD">
              <ElOption value="CERTIFIED" label="认证" />
              <ElOption value="GOLD" label="金牌" />
              <ElOption value="STRATEGIC" label="战略" />
            </ElSelect>
          </ElFormItem>
          <ElFormItem label="伙伴套餐">
            <ElInputNumber v-model="sim.plan_id" :min="1" controls-position="right" placeholder="套餐 id" />
          </ElFormItem>
          <ElFormItem label="伙伴评分">
            <ElInputNumber v-model="sim.score" :min="0" :max="100" controls-position="right" />
          </ElFormItem>
          <ElFormItem label="买家地区">
            <ElSelect v-model="sim.region" clearable filterable allow-create placeholder="地区编码（J 组）" />
          </ElFormItem>
        </template>
        <ElFormItem label="定价模式">
          <ElSelect v-model="sim.pricing_mode">
            <ElOption v-for="o in optionsOf(PRICING_MODES)" :key="o.value" :value="o.value" :label="o.label" />
          </ElSelect>
        </ElFormItem>
        <ElFormItem label="标价">
          <MoneyInput v-model="sim.price_cents" />
        </ElFormItem>
        <ElFormItem label="促销价">
          <MoneyInput v-model="sim.promo_price_cents" placeholder="可不填" />
        </ElFormItem>
        <ElFormItem>
          <ElButton type="primary" :loading="simLoading" @click="runSim">试算</ElButton>
          <ElButton :disabled="!simResult" @click="exportSim">导出</ElButton>
        </ElFormItem>
      </ElForm>
    </div>
    <div class="pp-card">
      <h3 class="pp-card__title">结果</h3>
      <ElEmpty v-if="!simResult" description="填好左边点「试算」" :image-size="64" />
      <PriceCheckPanel v-else :result="simResult" />
    </div>
  </div>

  <div v-else class="pp-card">
    <div class="ms-toolbar">
      <ElInputNumber v-model="pv.partner_id" :min="1" controls-position="right" placeholder="伙伴主体 ID" />
      <ElSelect v-model="pv.product_type" clearable placeholder="商品类型">
        <ElOption v-for="o in optionsOf(PRODUCT_TYPES)" :key="o.value" :value="o.value" :label="o.label" />
      </ElSelect>
      <ElSelect v-model="pv.category_id" clearable filterable placeholder="类目">
        <ElOption v-for="c in categories.filter((x) => x.kind !== 'FRONT')" :key="c.id" :value="c.id" :label="c.name" />
      </ElSelect>
      <ElButton type="primary" :loading="pvLoading" :disabled="!pv.partner_id" @click="runPreview">预览</ElButton>
    </div>
    <ElEmpty v-if="!pvDone" description="输入伙伴，查看他在「定价助手」里会看到的规则" :image-size="64" />
    <ElTable v-else :data="pvFields" size="small" border>
      <ElTableColumn label="规则项" min-width="180">
        <template #default="{ row }">{{ row.label || row.field }}</template>
      </ElTableColumn>
      <ElTableColumn label="伙伴看到的说明" min-width="260">
        <template #default="{ row }">{{ row.text || text(row.value) }}</template>
      </ElTableColumn>
      <ElTableColumn label="来源" width="160">
        <template #default="{ row }">{{ layerName(row.layer) }} <span class="ms-sub">{{ row.rule }}</span></template>
      </ElTableColumn>
      <ElTableColumn label="锁定" width="70">
        <template #default="{ row }"><ElTag v-if="row.locked" type="danger" size="small">锁定</ElTag></template>
      </ElTableColumn>
    </ElTable>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss' as *;
@use '@/components/market-seller/seller.scss' as *;
</style>
