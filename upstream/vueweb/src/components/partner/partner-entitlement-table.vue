<script setup lang="ts">
import { computed } from 'vue';
import { ElProgress, ElTable, ElTableColumn, ElTag, ElTooltip } from 'element-plus';
import { formatQty, meterMeta } from '@/components/billing/billing-format';
import { COMBINE_MODES, ENTITLEMENT_TYPE_NAMES, PARTNER_ENTITLEMENT_KEYS } from './partner-dict';

/**
 * 权益表：伙伴专属 p_*（B 类，partner-service 计数）+ 企业租户资源加成（A 类，billing 计量项，带合并方式）。
 *
 *   套餐对比 / 配置预览：<PartnerEntitlementTable :items="plan.entitlements" />
 *   身份权益用量：      <PartnerEntitlementTable :usage="membership.entitlements" />
 *
 * - p_* 的名称、类型、单位优先用 entitlementKeys（接口字典），没有就用 partner-dict 兜底；
 * - A 类的名称、单位用 meters（billing 计量项）或 billing-format 的 METER_META；
 * - 数值 -1 = 不限，BOOL 显示「有 / 无」；A 类展示合并方式（相加 / 取大 / 覆盖……），说明「与企业套餐怎么叠加」。
 */
defineOptions({ name: 'PartnerEntitlementTable' });

const props = withDefaults(
  defineProps<{
    items?: Api.PartnerCore.PlanEntitlement[] | null;
    usage?: Api.PartnerCore.EntitlementUsage[] | null;
    entitlementKeys?: Api.PartnerCore.EntitlementKey[] | null;
    meters?: { key: string; name: string; unit?: string; type?: string }[] | null;
    /** 只显示某一类 */
    only?: 'PARTNER' | 'BILLING' | null;
    size?: 'small' | 'default' | 'large';
    emptyText?: string;
  }>(),
  { items: null, usage: null, entitlementKeys: null, meters: null, only: null, size: 'small', emptyText: '没有配置权益' },
);

interface Row {
  key: string;
  source: 'PARTNER' | 'BILLING';
  name: string;
  typeName: string;
  value: unknown;
  valueText: string;
  mode?: Api.PartnerCore.CombineMode | null;
  used?: number | null;
  percent?: number | null;
}

function pKey(key: string) {
  return props.entitlementKeys?.find((k) => k.key === key) ?? PARTNER_ENTITLEMENT_KEYS.find((k) => k.key === key);
}

function meterInfo(key: string) {
  const hit = props.meters?.find((m) => m.key === key);
  return meterMeta(key, hit ? { name: hit.name, unit: hit.unit } : undefined);
}

function enumLabel(key: string, v: unknown): string {
  const opts = pKey(key)?.enum_options;
  if (Array.isArray(opts)) {
    for (const o of opts) {
      if (typeof o === 'string' && o === v) return o;
      if (o && typeof o === 'object' && (o as { value: string }).value === v) return (o as { label: string }).label;
    }
  }
  return String(v);
}

function valueText(source: 'PARTNER' | 'BILLING', key: string, v: unknown, mode?: string | null): string {
  if (v === null || v === undefined || v === '') return '—';
  if (typeof v === 'boolean') return v ? '有' : '无';
  if (source === 'PARTNER') {
    const meta = pKey(key);
    if (meta?.type === 'BOOL') return Number(v) ? '有' : '无';
    if (meta?.type === 'ENUM') return enumLabel(key, v);
    const n = Number(v);
    if (!Number.isFinite(n)) return String(v);
    if (n < 0) return '不限';
    return `${n.toLocaleString('zh-CN')}${meta?.unit ? ` ${meta.unit}` : ''}`;
  }
  if (key.startsWith('f_') || mode === 'OR') return Number(v) ? '开通' : '不开通';
  const n = Number(v);
  if (!Number.isFinite(n)) return String(v);
  const m = meterInfo(key);
  const qty = formatQty(key, n, m.unit);
  return mode === 'ADD' && n > 0 ? `+${qty}` : qty;
}

function sourceOf(key: string, declared?: string | null): 'PARTNER' | 'BILLING' {
  if (declared === 'PARTNER' || declared === 'BILLING') return declared;
  return key.startsWith('p_') ? 'PARTNER' : 'BILLING';
}

const rows = computed<Row[]>(() => {
  const out: Row[] = [];
  if (props.items) {
    for (const it of props.items) {
      const source = sourceOf(it.key, it.source);
      out.push({
        key: it.key,
        source,
        name: source === 'PARTNER' ? pKey(it.key)?.name ?? it.key : meterInfo(it.key).name,
        typeName: source === 'PARTNER' ? ENTITLEMENT_TYPE_NAMES[pKey(it.key)?.type ?? ''] ?? '' : '',
        value: it.value,
        valueText: valueText(source, it.key, it.value, it.combine_mode),
        mode: source === 'BILLING' ? it.combine_mode ?? 'ADD' : null,
      });
    }
  } else if (props.usage) {
    for (const u of props.usage) {
      const source = sourceOf(u.key);
      const limit = typeof u.limit === 'number' ? u.limit : null;
      const used = typeof u.used === 'number' ? u.used : null;
      out.push({
        key: u.key,
        source,
        name: u.name || (source === 'PARTNER' ? pKey(u.key)?.name ?? u.key : meterInfo(u.key).name),
        typeName: source === 'PARTNER' ? ENTITLEMENT_TYPE_NAMES[u.type ?? pKey(u.key)?.type ?? ''] ?? '' : '',
        value: u.limit,
        valueText: valueText(source, u.key, u.limit),
        used,
        percent: limit !== null && limit > 0 && used !== null ? Math.min(100, Math.round((used / limit) * 100)) : null,
      });
    }
  }
  return props.only ? out.filter((r) => r.source === props.only) : out;
});

const partnerRows = computed(() => rows.value.filter((r) => r.source === 'PARTNER'));
const billingRows = computed(() => rows.value.filter((r) => r.source === 'BILLING'));
const showUsage = computed(() => Boolean(props.usage && !props.items));

function tone(p: number | null | undefined) {
  if (p === null || p === undefined) return undefined;
  if (p >= 100) return 'exception';
  if (p >= 80) return 'warning';
  return 'success';
}
</script>

<template>
  <div class="partner-ent-table">
    <p v-if="!rows.length" class="pet-empty">{{ emptyText }}</p>

    <section v-if="partnerRows.length">
      <h4 class="pet-title">伙伴专属权益</h4>
      <ElTable :data="partnerRows" :size="size" border>
        <ElTableColumn label="权益" min-width="180">
          <template #default="{ row }">
            <span>{{ row.name }}</span>
            <small v-if="row.typeName" class="pet-sub">{{ row.typeName }}</small>
          </template>
        </ElTableColumn>
        <ElTableColumn :label="showUsage ? '上限' : '值'" min-width="120">
          <template #default="{ row }">
            <strong :class="{ 'pet-off': row.valueText === '无' }">{{ row.valueText }}</strong>
          </template>
        </ElTableColumn>
        <ElTableColumn v-if="showUsage" label="已用" min-width="160">
          <template #default="{ row }">
            <template v-if="row.used !== null && row.used !== undefined">
              <span>{{ row.used }}</span>
              <ElProgress
                v-if="row.percent !== null && row.percent !== undefined"
                :percentage="row.percent"
                :status="tone(row.percent)"
                :stroke-width="6"
                :show-text="false"
                class="pet-progress"
              />
            </template>
            <span v-else class="pet-sub">—</span>
          </template>
        </ElTableColumn>
      </ElTable>
    </section>

    <section v-if="billingRows.length">
      <h4 class="pet-title">
        企业资源加成
        <small>作用于本企业租户，与企业套餐按合并方式叠加</small>
      </h4>
      <ElTable :data="billingRows" :size="size" border>
        <ElTableColumn label="计量项" min-width="180">
          <template #default="{ row }">
            <span>{{ row.name }}</span>
            <small class="pet-sub">{{ row.key }}</small>
          </template>
        </ElTableColumn>
        <ElTableColumn :label="showUsage ? '有效上限' : '加成'" min-width="120">
          <template #default="{ row }">
            <strong>{{ row.valueText }}</strong>
          </template>
        </ElTableColumn>
        <ElTableColumn v-if="!showUsage" label="合并方式" width="120">
          <template #default="{ row }">
            <ElTooltip v-if="row.mode" :content="COMBINE_MODES[row.mode as Api.PartnerCore.CombineMode]?.desc" placement="top">
              <ElTag size="small" type="info">{{ COMBINE_MODES[row.mode as Api.PartnerCore.CombineMode]?.label ?? row.mode }}</ElTag>
            </ElTooltip>
          </template>
        </ElTableColumn>
        <ElTableColumn v-else label="已用" min-width="120">
          <template #default="{ row }">{{ row.used ?? '—' }}</template>
        </ElTableColumn>
      </ElTable>
    </section>
  </div>
</template>

<style scoped lang="scss">
.partner-ent-table {
  display: flex;
  flex-direction: column;
  gap: 14px;
}

.pet-title {
  display: flex;
  align-items: baseline;
  gap: 8px;
  margin: 0 0 8px;
  font-size: 14px;
  font-weight: 600;
  color: var(--el-text-color-primary);

  small {
    font-size: 12px;
    font-weight: 400;
    color: var(--el-text-color-secondary);
  }
}

.pet-sub {
  margin-left: 6px;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.pet-off {
  font-weight: 400;
  color: var(--el-text-color-placeholder);
}

.pet-progress {
  margin-top: 4px;
}

.pet-empty {
  margin: 0;
  padding: 16px 0;
  text-align: center;
  color: var(--el-text-color-secondary);
}
</style>
