<script setup lang="ts">
import { computed } from 'vue';
import { ElAlert, ElTable, ElTableColumn, ElTag } from 'element-plus';
import { formatCents, formatDateTime } from '@/components/billing/billing-format';
import { PRICING_CODES, PRICING_MODES, RULE_FIELD_FALLBACK, labelOf, layerName } from './seller-dict';

/**
 * 定价校验结果展示（M2 §4.4 validate 回包）：允许区间、建议价、服务费拆解、预计到手、阻断 / 提示、决定规则（trace）。
 * 伙伴「定价助手」试算器、商品规格改价、平台「定价规则」试算器与伙伴视角、审核工作台「定价校验」共用。
 */
defineOptions({ name: 'PriceCheckPanel' });

const props = withDefaults(
  defineProps<{ result?: Api.MarketPartner.PricingValidateResp | null; showTrace?: boolean; compact?: boolean }>(),
  { result: null, showTrace: true, compact: false },
);

const r = computed(() => props.result);
const range = computed(() => {
  const v = r.value?.allowed?.price_range_cents;
  return Array.isArray(v) && v.length >= 2 ? `${formatCents(v[0])} ~ ${formatCents(v[1])}` : '—';
});
const modes = computed(() => (r.value?.allowed?.pricing_modes ?? []).map((m) => labelOf(PRICING_MODES, m)).join('、') || '—');
const pct = (bp?: number | null) => (bp === null || bp === undefined ? '—' : `${(bp / 100).toFixed(bp % 100 ? 2 : 0)}%`);
const signedPct = (bp?: number | null) => (!bp ? '0' : `${bp > 0 ? '+' : ''}${(bp / 100).toFixed(bp % 100 ? 2 : 0)}%`);
const fieldName = (code: string) => RULE_FIELD_FALLBACK.find((f) => f.code === code)?.label ?? code;
const quota = computed(() => r.value?.net?.change_quota);

function traceValue(v: unknown): string {
  if (v === null || v === undefined) return '—';
  if (typeof v === 'object') return JSON.stringify(v);
  return String(v);
}
</script>

<template>
  <div v-if="r" class="price-check" :class="{ 'is-compact': compact }">
    <ElAlert v-if="r.ok && !r.errors.length" type="success" :closable="false" show-icon title="价格符合当前规则" />
    <ElAlert
      v-for="(e, i) in r.errors"
      :key="`e${i}`"
      type="error"
      :closable="false"
      show-icon
      :title="e.msg || PRICING_CODES[e.code] || e.code"
      :description="e.field ? `字段：${e.field}` : undefined"
    />
    <ElAlert
      v-for="(w, i) in r.warnings"
      :key="`w${i}`"
      type="warning"
      :closable="false"
      show-icon
      :title="w.msg || PRICING_CODES[w.code] || w.code"
    />

    <dl class="price-check__kv">
      <div>
        <dt>允许区间</dt>
        <dd>{{ range }}</dd>
      </div>
      <div>
        <dt>建议价</dt>
        <dd>
          {{ formatCents(r.allowed.suggested_cents) }}
          <small v-if="r.allowed.suggested_basis">{{ r.allowed.suggested_basis }}</small>
        </dd>
      </div>
      <div>
        <dt>允许的定价模式</dt>
        <dd>{{ modes }}</dd>
      </div>
      <div v-if="r.allowed.promo_floor_cents !== undefined || r.allowed.discount_max_pct !== undefined">
        <dt>促销底线</dt>
        <dd>
          {{ formatCents(r.allowed.promo_floor_cents) }}
          <small v-if="r.allowed.discount_max_pct">最多 {{ r.allowed.discount_max_pct }}% 折扣</small>
        </dd>
      </div>
      <div v-if="r.fee">
        <dt>平台服务费</dt>
        <dd>
          {{ pct(r.fee.final_bp) }}
          <small>基础 {{ pct(r.fee.base_bp) }} · 等级 {{ signedPct(r.fee.ladder_bp) }} · 评分 {{ signedPct(r.fee.rating_bp) }} · 活动 {{ signedPct(r.fee.campaign_bp) }}</small>
        </dd>
      </div>
      <div v-if="r.net">
        <dt>预计到手（标价）</dt>
        <dd class="price-check__net">{{ formatCents(r.net.list_net_cents) }}</dd>
      </div>
      <div v-if="r.net && r.net.promo_net_cents !== undefined && r.net.promo_net_cents !== null">
        <dt>预计到手（促销）</dt>
        <dd class="price-check__net">{{ formatCents(r.net.promo_net_cents) }}</dd>
      </div>
      <div v-if="r.net && r.net.retention_cents">
        <dt>质保金留存</dt>
        <dd>{{ formatCents(r.net.retention_cents) }}</dd>
      </div>
      <div v-if="quota">
        <dt>改价额度（近 30 天）</dt>
        <dd>
          {{ quota.used_30d }} / {{ quota.max_30d }}
          <small v-if="quota.next_allowed_at">下次可改：{{ formatDateTime(quota.next_allowed_at) }}</small>
        </dd>
      </div>
    </dl>
    <p v-if="r.fee?.explain" class="price-check__explain">{{ r.fee.explain }}</p>
    <p class="price-check__note">到手 =（成交价 − 成本回收）×（1 − 服务费）− 质保金留存；实际以下单时的价格快照为准，改价不追溯已售订单。</p>

    <template v-if="showTrace && r.trace?.length">
      <div class="price-check__trace-title">决定规则（每个字段最终值来自哪条规则）</div>
      <ElTable :data="r.trace" size="small" border>
        <ElTableColumn label="字段" min-width="150">
          <template #default="{ row }">{{ fieldName(row.field) }}</template>
        </ElTableColumn>
        <ElTableColumn label="生效值" min-width="140">
          <template #default="{ row }">
            <span class="price-check__mono">{{ traceValue(row.value) }}</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="来源" min-width="160">
          <template #default="{ row }">
            {{ layerName(row.layer) }}
            <span class="price-check__mono">{{ row.rule }}</span>
          </template>
        </ElTableColumn>
        <ElTableColumn label="锁定" width="70">
          <template #default="{ row }">
            <ElTag v-if="row.locked" type="danger" size="small">锁定</ElTag>
          </template>
        </ElTableColumn>
      </ElTable>
    </template>
  </div>
</template>

<style scoped lang="scss">
.price-check {
  display: flex;
  flex-direction: column;
  gap: 8px;

  &__kv {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(180px, 1fr));
    gap: 10px 16px;
    margin: 4px 0 0;

    div {
      display: flex;
      flex-direction: column;
      gap: 2px;
    }

    dt {
      font-size: 12px;
      color: var(--el-text-color-secondary);
    }

    dd {
      margin: 0;
      font-size: 14px;
      font-weight: 500;
      color: var(--el-text-color-primary);

      small {
        display: block;
        font-size: 12px;
        font-weight: 400;
        color: var(--el-text-color-secondary);
      }
    }
  }

  &__net {
    color: var(--el-color-success) !important;
    font-size: 16px !important;
    font-weight: 700 !important;
  }

  &__explain,
  &__note {
    margin: 0;
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }

  &__trace-title {
    margin-top: 6px;
    font-size: 13px;
    font-weight: 600;
  }

  &__mono {
    font-family: var(--el-font-family-monospace, monospace);
    font-size: 12px;
  }
}
</style>
