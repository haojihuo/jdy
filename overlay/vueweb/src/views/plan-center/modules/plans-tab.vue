<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { useRoute } from 'vue-router';
import { ElButton, ElCollapseTransition, ElIcon, ElMessage, ElMessageBox, ElRadioButton, ElRadioGroup, ElSkeleton } from 'element-plus';
import { ArrowDown, Lock, MagicStick, Select } from '@element-plus/icons-vue';
import { applyBillingTrial } from '@/service/api/billing';
import {
  EDITION_META,
  EDITION_ORDER,
  FEATURE_NAMES,
  METER_GROUPS,
  billingErrorText,
  centsNumber,
  editionName,
  editionRank,
  formatQty,
  meterMeta,
} from '@/components/billing/billing-format';
import { usePlanCenter } from './context';

/**
 * 套餐：四个对外版本对比（内部无限版只在「当前就是它」时出现），月付 / 年付切换，
 * 点按钮 → 报价 → 下单 → 收银台。专业版试用 14 天每家一次，只有超级管理员能申请。
 */
defineOptions({ name: 'PlanCenterPlansTab' });

const route = useRoute();
const { overview, catalog, loadCatalog, openCheckout, superAdmin, reload } = usePlanCenter();

const loading = ref(false);
const error = ref('');
const cycle = ref<Api.Billing.Cycle>('MONTH');
const showCompare = ref(false);
const trialing = ref(false);

/** 卡片上列出的关键额度 */
const LEGACY_CARD_METERS = ['ai_points', 'max_employees', 'max_cube_systems', 'storage_mb', 'max_records', 'page_assist_runs'];
const LEGACY_CARD_FEATURES = ['f_page_assist', 'f_data_factory', 'f_docgen', 'f_message_push', 'f_weboffice', 'f_overage'];
/**
 * G2：统一点数模式（目录带 points_mode）下，卡片第一行是「每月送 N 点」（和点数钱包、开工冻结同一个数），
 * 老的「算力点」「页面助手运行次数」已折成点数，不再列；「余额续用」在点数模式下不适用，也不列
 */
const pointsMode = computed(() => Boolean(catalog.value?.points_mode));
const CARD_METERS = computed(() =>
  pointsMode.value ? ['points', 'max_employees', 'max_cube_systems', 'storage_mb', 'max_records'] : LEGACY_CARD_METERS,
);
const CARD_FEATURES = computed(() => (pointsMode.value ? LEGACY_CARD_FEATURES.filter((k) => k !== 'f_overage') : LEGACY_CARD_FEATURES));

onMounted(async () => {
  if (overview.value?.cycle) cycle.value = overview.value.cycle;
  loading.value = true;
  try {
    await loadCatalog();
  } catch (e) {
    error.value = billingErrorText(e, '套餐目录加载失败');
  } finally {
    loading.value = false;
  }
  if (highlight.value) {
    await nextTick();
    document.querySelector(`[data-edition="${highlight.value}"]`)?.scrollIntoView({ behavior: 'smooth', block: 'center' });
  }
});

const current = computed(() => String(overview.value?.edition ?? 'FREE'));
const status = computed(() => String(overview.value?.status ?? '').toUpperCase());
const isInternal = computed(() => current.value === 'INTERNAL' || overview.value?.exempt_reason === 'internal');
const locked = computed(() => isInternal.value || Boolean(overview.value?.exempt));
/** 试用中 / 已过期 / 免费版：买任何付费版都算「新开」，不算升级（没有可折算的剩余价值） */
const freshStart = computed(() => current.value === 'FREE' || ['TRIAL', 'EXPIRED'].includes(status.value));
const highlight = computed(() => String(route.query.edition ?? ''));

const editions = computed(() => {
  const list = catalog.value?.editions ?? [];
  return EDITION_ORDER.map((code) => list.find((e) => String(e.code) === code)).filter(Boolean) as Api.Billing.CatalogEdition[];
});

const yearlySaving = computed(() => {
  const pro = editions.value.find((e) => e.code === 'PRO') ?? editions.value.find((e) => e.code === 'BASIC');
  const m = pro?.prices?.MONTH;
  const y = pro?.prices?.YEAR;
  if (!m || !y) return 0;
  return Math.round((1 - y / (m * 12)) * 100);
});

function priceOf(e: Api.Billing.CatalogEdition): { cents: number | null; cycle: Api.Billing.Cycle; only?: string } {
  const p = e.prices ?? {};
  const want = p[cycle.value];
  if (want !== undefined && want !== null) return { cents: want, cycle: cycle.value };
  const other: Api.Billing.Cycle = cycle.value === 'MONTH' ? 'YEAR' : 'MONTH';
  const alt = p[other];
  if (alt !== undefined && alt !== null) return { cents: alt, cycle: other, only: other === 'YEAR' ? '仅年付' : '仅月付' };
  return { cents: e.code === 'FREE' ? 0 : null, cycle: cycle.value };
}

interface CardAction {
  label: string;
  type?: Api.Billing.QuoteType;
  primary: boolean;
  note?: string;
}

function actionOf(e: Api.Billing.CatalogEdition): CardAction | null {
  if (locked.value) return null;
  const code = String(e.code);
  const rank = editionRank(code);
  const cur = editionRank(current.value);
  if (code === 'FREE') {
    return current.value === 'FREE' ? { label: '当前套餐', primary: false } : { label: '到期后自动回落', primary: false };
  }
  if (code === current.value) {
    if (status.value === 'TRIAL') return { label: '立即开通', type: 'NEW', primary: true, note: '试用结束后无缝续上' };
    return { label: status.value === 'EXPIRED' ? '重新开通' : '续费', type: status.value === 'EXPIRED' ? 'NEW' : 'RENEW', primary: true, note: '从原到期日顺延' };
  }
  if (rank > cur) {
    return freshStart.value
      ? { label: '立即开通', type: 'NEW', primary: true }
      : { label: '升级', type: 'UPGRADE', primary: true, note: '按剩余天数折算差价，立即生效' };
  }
  return { label: '降级', type: 'DOWNGRADE', primary: false, note: '本期到期后生效' };
}

function buy(e: Api.Billing.CatalogEdition) {
  const a = actionOf(e);
  if (!a?.type) return;
  const price = priceOf(e);
  if (price.cents === null) {
    ElMessage.warning('该版本暂未开放购买');
    return;
  }
  openCheckout({ quote: { type: a.type, sku_code: String(e.code), cycle: price.cycle } });
}

function meterLabel(key: string): string {
  if (key === 'points' && pointsMode.value) return '每月送 AI 点数';
  return meterMeta(key, catalog.value?.meters?.[key]).name;
}

function limitText(e: Api.Billing.CatalogEdition, key: string): string {
  if (key === 'points' && pointsMode.value) {
    const n = e.monthly_points ?? e.meters?.points;
    if (n === undefined || n === null) return '—';
    if (n < 0) return '不限';
    return n === 0 ? '不送' : `${n.toLocaleString('zh-CN')} 点`;
  }
  const v = e.meters?.[key];
  if (v === undefined || v === null) return '—';
  if (v === 0) return '不含';
  return formatQty(key, v, meterMeta(key, catalog.value?.meters?.[key]).unit);
}

function hasFeature(e: Api.Billing.CatalogEdition, key: string): boolean {
  return Boolean(Number(e.features?.[key] ?? 0));
}

function isUp(e: Api.Billing.CatalogEdition, key: string): boolean {
  const cur = editions.value.find((x) => x.code === current.value);
  const a = e.meters?.[key];
  const b = cur?.meters?.[key];
  if (a === undefined || b === undefined || e.code === current.value) return false;
  if (key === 'df_min_schedule_minutes') return a < b;
  return a < 0 ? b >= 0 : b >= 0 && a > b;
}

const canTrial = computed(
  () =>
    superAdmin.value &&
    !locked.value &&
    overview.value?.trial?.available !== false &&
    !overview.value?.trial?.used &&
    editionRank(current.value) < editionRank('PRO'),
);

async function startTrial() {
  try {
    await ElMessageBox.confirm('专业版试用 14 天，每家企业只能申请一次。试用到期后自动回到当前版本，数据不受影响。', '申请专业版试用', {
      confirmButtonText: '开始试用',
      cancelButtonText: '取消',
      type: 'info',
    });
  } catch {
    return;
  }
  trialing.value = true;
  try {
    await applyBillingTrial();
    ElMessage.success('专业版试用已开通，有效期 14 天');
    await reload();
  } catch (e) {
    ElMessage.error(billingErrorText(e, '试用申请失败'));
  } finally {
    trialing.value = false;
  }
}

/** 完整对比表的行 */
const compareRows = computed(() => [
  ...METER_GROUPS.map((g, i) => ({
    group: g.title,
    rows: (i === 0 && pointsMode.value ? ['points', ...g.keys] : g.keys)
      .filter((k) => editions.value.some((e) => e.meters?.[k] !== undefined))
      .map((k) => ({ key: k, name: meterLabel(k), kind: 'meter' as const })),
  })),
  {
    group: '功能',
    rows: Object.keys(FEATURE_NAMES)
      .filter((k) => !(pointsMode.value && k === 'f_overage'))
      .filter((k) => editions.value.some((e) => e.features?.[k] !== undefined))
      .map((k) => ({ key: k, name: catalog.value?.features?.[k]?.name ?? FEATURE_NAMES[k], kind: 'feature' as const })),
  },
]);

watch(highlight, (v) => {
  if (v) document.querySelector(`[data-edition="${v}"]`)?.scrollIntoView({ behavior: 'smooth', block: 'center' });
});
</script>

<template>
  <div class="pl">
    <section v-if="isInternal" class="pl-internal">
      <div>
        <h3>当前：{{ editionName('INTERNAL', overview?.edition_name) }}</h3>
        <p>由平台指派，全部额度不限、长期有效，无需购买或续费。下面的版本仅供参考。</p>
      </div>
    </section>

    <div class="pl-bar">
      <ElRadioGroup v-model="cycle" size="default">
        <ElRadioButton value="MONTH">月付</ElRadioButton>
        <ElRadioButton value="YEAR">年付<em v-if="yearlySaving > 0" class="pl-save">省 {{ yearlySaving }}%</em></ElRadioButton>
      </ElRadioGroup>
      <ElButton v-if="canTrial" type="primary" plain round :icon="MagicStick" :loading="trialing" @click="startTrial">
        免费试用专业版 14 天
      </ElButton>
    </div>

    <ElSkeleton v-if="loading && !catalog" :rows="6" animated />
    <div v-else-if="error && !catalog" class="pl-empty">{{ error }}</div>

    <template v-else>
      <div class="pl-grid">
        <article
          v-for="e in editions"
          :key="e.code"
          :data-edition="e.code"
          class="pl-card"
          :class="{
            'is-current': e.code === current,
            'is-recommended': e.recommended || (e.code === 'PRO' && !editions.some((x) => x.recommended)),
            'is-highlight': highlight === e.code,
          }"
        >
          <span v-if="e.code === current" class="pl-card__ribbon is-current">当前</span>
          <span v-else-if="e.recommended || (e.code === 'PRO' && !editions.some((x) => x.recommended))" class="pl-card__ribbon">推荐</span>
          <h3>{{ e.name || editionName(String(e.code)) }}</h3>
          <p class="pl-card__desc">{{ e.description || EDITION_META[String(e.code)]?.tagline }}</p>

          <div class="pl-card__price">
            <template v-if="priceOf(e).cents === 0">
              <strong>免费</strong>
            </template>
            <template v-else-if="priceOf(e).cents !== null">
              <em>¥</em><strong>{{ centsNumber(priceOf(e).cents).replace(/\.00$/, '') }}</strong>
              <small>/ {{ priceOf(e).cycle === 'YEAR' ? '年' : '月' }}</small>
              <span v-if="priceOf(e).only" class="pl-card__only">{{ priceOf(e).only }}</span>
            </template>
            <template v-else>
              <strong class="is-muted">暂未开放</strong>
            </template>
          </div>

          <template v-if="actionOf(e)">
            <ElButton
              v-if="actionOf(e)?.type"
              :type="actionOf(e)?.primary ? 'primary' : 'default'"
              round
              class="pl-card__btn"
              @click="buy(e)"
            >
              {{ actionOf(e)?.label }}
            </ElButton>
            <div v-else class="pl-card__state">{{ actionOf(e)?.label }}</div>
            <div class="pl-card__note">{{ actionOf(e)?.note || '' }}</div>
          </template>

          <ul class="pl-card__list">
            <li v-for="k in CARD_METERS" :key="k">
              <span>{{ meterLabel(k) }}</span>
              <b :class="{ 'is-up': isUp(e, k), 'is-none': e.meters?.[k] === 0 }">{{ limitText(e, k) }}</b>
            </li>
          </ul>
          <ul class="pl-card__feats">
            <li v-for="k in CARD_FEATURES" :key="k" :class="{ 'is-off': !hasFeature(e, k) }">
              <ElIcon><Select v-if="hasFeature(e, k)" /><Lock v-else /></ElIcon>
              {{ catalog?.features?.[k]?.name ?? FEATURE_NAMES[k] }}
            </li>
          </ul>
        </article>
      </div>

      <div class="pl-compare">
        <button type="button" class="pl-compare__toggle" @click="showCompare = !showCompare">
          {{ showCompare ? '收起完整对比' : '查看完整对比' }}
          <ElIcon :class="{ 'is-open': showCompare }"><ArrowDown /></ElIcon>
        </button>
        <ElCollapseTransition>
          <div v-show="showCompare" class="pl-table-wrap">
            <table class="pl-table">
              <thead>
                <tr>
                  <th>项目</th>
                  <th v-for="e in editions" :key="e.code" :class="{ 'is-current': e.code === current }">{{ e.name || editionName(String(e.code)) }}</th>
                </tr>
              </thead>
              <tbody v-for="g in compareRows" :key="g.group">
                <tr class="pl-table__group">
                  <td :colspan="editions.length + 1">{{ g.group }}</td>
                </tr>
                <tr v-for="r in g.rows" :key="r.key">
                  <td>{{ r.name }}</td>
                  <td v-for="e in editions" :key="e.code" :class="{ 'is-current': e.code === current }">
                    <template v-if="r.kind === 'meter'">{{ limitText(e, r.key) }}</template>
                    <ElIcon v-else-if="hasFeature(e, r.key)" class="is-yes"><Select /></ElIcon>
                    <span v-else class="is-no">—</span>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </ElCollapseTransition>
      </div>
      <p class="pl-foot">价格含税与否、开票事宜以合同为准；一期暂不开具发票。升级立即生效并按剩余天数折算差价，降级在本期到期后生效。</p>
    </template>
  </div>
</template>

<style scoped lang="scss">
@use './pc.scss' as *;

.pl-internal {
  @include pc-card;

  margin-bottom: 16px;
  padding: 18px 22px;
  border-color: var(--el-color-primary-light-7);
  background: var(--el-color-primary-light-9);

  h3 {
    margin: 0 0 4px;
    font-size: 15px;
  }

  p {
    margin: 0;
    font-size: 13px;
    color: var(--el-text-color-secondary);
  }
}

.pl-bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 12px;
  margin-bottom: 16px;
  flex-wrap: wrap;
}

.pl-save {
  margin-left: 6px;
  padding: 0 5px;
  border-radius: 4px;
  background: var(--el-color-danger);
  color: #fff;
  font-size: 11px;
  font-style: normal;
}

.pl-empty {
  @include pc-empty;
}

.pl-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 16px;
}

.pl-card {
  @include pc-card;

  position: relative;
  display: flex;
  flex-direction: column;
  padding: 22px 20px 18px;
  overflow: hidden;
  transition:
    transform 0.15s,
    box-shadow 0.15s;

  &:hover {
    transform: translateY(-2px);
  }

  &.is-recommended {
    border-color: var(--el-color-primary-light-5);
  }

  &.is-current {
    border-color: var(--el-color-primary);
    box-shadow: 0 0 0 1px var(--el-color-primary) inset;
  }

  &.is-highlight {
    box-shadow: 0 0 0 3px var(--el-color-warning-light-5);
  }

  &__ribbon {
    position: absolute;
    top: 14px;
    right: -30px;
    width: 110px;
    padding: 2px 0;
    transform: rotate(45deg);
    background: var(--el-color-danger);
    color: #fff;
    font-size: 12px;
    text-align: center;

    &.is-current {
      background: var(--el-color-primary);
    }
  }

  h3 {
    margin: 0;
    font-size: 17px;
    font-weight: 700;
  }

  &__desc {
    min-height: 36px;
    margin: 6px 0 14px;
    font-size: 12px;
    line-height: 1.5;
    color: var(--el-text-color-secondary);
  }

  &__price {
    display: flex;
    align-items: baseline;
    gap: 2px;
    margin-bottom: 14px;

    em {
      font-size: 15px;
      font-style: normal;
      color: var(--el-text-color-primary);
    }

    strong {
      font-size: 28px;
      font-weight: 700;
      color: var(--el-text-color-primary);

      &.is-muted {
        font-size: 18px;
        color: var(--el-text-color-secondary);
      }
    }

    small {
      margin-left: 2px;
      color: var(--el-text-color-secondary);
    }
  }

  &__only {
    margin-left: 6px;
    padding: 0 6px;
    border-radius: 4px;
    background: var(--el-fill-color);
    color: var(--el-text-color-secondary);
    font-size: 11px;
  }

  &__btn {
    width: 100%;
  }

  &__state {
    height: 32px;
    line-height: 32px;
    border-radius: 16px;
    background: var(--el-fill-color-light);
    color: var(--el-text-color-secondary);
    font-size: 13px;
    text-align: center;
  }

  &__note {
    min-height: 18px;
    margin-top: 6px;
    font-size: 11px;
    color: var(--el-text-color-secondary);
    text-align: center;
  }

  &__list {
    margin: 12px 0 0;
    padding: 12px 0 0;
    border-top: 1px dashed var(--el-border-color-lighter);
    list-style: none;

    li {
      display: flex;
      justify-content: space-between;
      padding: 4px 0;
      font-size: 13px;
      color: var(--el-text-color-regular);
    }

    b {
      font-weight: 600;

      &.is-up {
        color: var(--el-color-success);
      }

      &.is-none {
        color: var(--el-text-color-placeholder);
        font-weight: 400;
      }
    }
  }

  &__feats {
    margin: 10px 0 0;
    padding: 0;
    list-style: none;

    li {
      display: flex;
      align-items: center;
      gap: 6px;
      padding: 3px 0;
      font-size: 13px;
      color: var(--el-text-color-regular);

      .el-icon {
        color: var(--el-color-success);
      }

      &.is-off {
        color: var(--el-text-color-placeholder);

        .el-icon {
          color: var(--el-text-color-placeholder);
        }
      }
    }
  }
}

.pl-compare {
  margin-top: 20px;

  &__toggle {
    display: inline-flex;
    align-items: center;
    gap: 4px;
    border: 0;
    background: none;
    color: var(--el-color-primary);
    font-size: 13px;
    cursor: pointer;

    .el-icon {
      transition: transform 0.2s;

      &.is-open {
        transform: rotate(180deg);
      }
    }
  }
}

.pl-table-wrap {
  @include pc-card;

  margin-top: 12px;
  overflow-x: auto;
}

.pl-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 13px;

  th,
  td {
    padding: 9px 14px;
    border-bottom: 1px solid var(--el-border-color-extra-light);
    text-align: center;
    white-space: nowrap;

    &:first-child {
      text-align: left;
      color: var(--el-text-color-regular);
    }

    &.is-current {
      background: var(--el-color-primary-light-9);
    }
  }

  th {
    font-weight: 600;
    background: var(--el-fill-color-lighter);
  }

  &__group td {
    background: var(--el-fill-color-lighter);
    color: var(--el-text-color-secondary) !important;
    font-size: 12px;
    font-weight: 600;
    text-align: left;
  }

  .is-yes {
    color: var(--el-color-success);
  }

  .is-no {
    color: var(--el-text-color-placeholder);
  }
}

.pl-foot {
  margin: 14px 0 0;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

@media (max-width: 1100px) {
  .pl-grid {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 600px) {
  .pl-grid {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
