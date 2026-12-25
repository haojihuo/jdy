<script setup lang="ts">
import { computed } from 'vue';
import { ElButton, ElIcon, ElTag } from 'element-plus';
import { ArrowRight, Bell, Box, Calendar, Coin, InfoFilled, Medal, Top, WarningFilled } from '@element-plus/icons-vue';
import {
  CYCLE_NAMES,
  centsNumber,
  editionName,
  formatCents,
  formatDate,
  formatDateTime,
  remainingDays,
  subStatus,
} from '@/components/billing/billing-format';
import MeterBar from './meter-bar.vue';
import { usePlanCenter } from './context';
import { useReleaseStore } from '@/store/modules/data-release'; // jdy2-release: overview import
import ReleaseExportRow from '@/components/data-release/release-export-row.vue'; // jdy2-release: export row import

defineOptions({ name: 'PlanCenterOverviewTab' });

const { overview, finance, goTab, openRecharge } = usePlanCenter();

/** 概览上挑出来的常用项；其余在「用量」里 */
const KEY_METERS = ['ai_points', 'max_employees', 'max_cube_systems', 'storage_mb', 'max_records', 'page_assist_runs'];
/** G2：统一点数模式下 AI 用量看点数余额（上面单独一张卡），老的算力点 / 页面助手次数已折成点数 */
const POINTS_KEY_METERS = ['max_employees', 'max_cube_systems', 'storage_mb', 'max_records'];

const o = computed(() => overview.value!);
const pointsMode = computed(() => Boolean(o.value.points_mode) && Boolean(o.value.meters?.points));
/** 点数余额：和费用中心「点数」页、AI 工作台角标、开工冻结同一个数（billing meters.points） */
const pts = computed(() => {
  const m = o.value.meters?.points;
  if (!m) return null;
  const unlimited = m.limit < 0 || Boolean(o.value.exempt);
  const limit = Math.max(0, Number(m.limit ?? 0));
  const used = Math.max(0, Number(m.used ?? 0));
  return {
    unlimited,
    available: Math.max(0, Number(m.available ?? 0)),
    planLeft: Math.max(0, limit - used),
    planLimit: limit,
    packLeft: Math.max(0, Number(m.pack_remaining ?? 0)),
    held: Math.max(0, Number(m.reserved ?? 0)),
  };
});
const fmtPts = (n: number) => Math.round(n).toLocaleString('zh-CN');
const status = computed(() => subStatus(o.value.status));
const statusUpper = computed(() => String(o.value.status ?? '').toUpperCase());
const days = computed(() => remainingDays(o.value.expires_at));
/** 没有到期日或超过 10 年当长期 */
const longTerm = computed(() => !o.value.expires_at || (days.value !== null && days.value > 3650));
const isInternal = computed(() => o.value.edition === 'INTERNAL' || o.value.exempt_reason === 'internal');
const isFree = computed(() => o.value.edition === 'FREE');

const meters = computed(() =>
  (pointsMode.value ? POINTS_KEY_METERS : KEY_METERS).filter((k) => o.value.meters?.[k]).map((k) => ({ key: k, usage: o.value.meters[k] })),
);

const notice = computed<{ tone: 'warn' | 'bad' | 'info'; text: string } | null>(() => {
  if (o.value.exempt_reason === 'bridge') return { tone: 'info', text: '本企业的套餐由普惠智巡统一管理，津点云一期不单独计费。' };
  if (statusUpper.value === 'FROZEN') return { tone: 'bad', text: '企业套餐已冻结，数据只读。请联系平台恢复。' };
  const releaseStore = useReleaseStore(); // jdy2-release: 到期规则生效后不能再写「数据不会删除」
  if (releaseStore.banner && ['EXPIRED', 'GRACE'].includes(statusUpper.value)) return { tone: releaseStore.banner.tone === 'red' ? 'bad' : 'warn', text: releaseStore.banner.text };
  if (statusUpper.value === 'EXPIRED') return { tone: 'bad', text: '套餐已到期并回落到免费版：超出免费版的数据不会删除，但无法继续新增。续费后立即恢复。' };
  if (statusUpper.value === 'GRACE') {
    return { tone: 'warn', text: `套餐已到期，宽限期内照常可用（截止 ${formatDate(o.value.grace_ends_at)}），之后回落免费版。` };
  }
  if (!longTerm.value && !isFree.value && days.value !== null && days.value <= 15) {
    return { tone: 'warn', text: `${statusUpper.value === 'TRIAL' ? '试用' : '套餐'}将在 ${days.value} 天后到期，${finance.value ? '记得提前续费' : '请提醒超级管理员续费'}。` };
  }
  return null;
});

const wallet = computed(() => o.value.wallet ?? null);
const lowBalance = computed(() => {
  const w = wallet.value;
  if (!w || !w.low_balance_cents) return false;
  return w.cash_cents + w.gift_cents < w.low_balance_cents;
});

const overageText = computed(() => {
  if (isInternal.value) return '内部无限版不受额度限制';
  if (pointsMode.value) return 'AI 等扣点功能按动作扣点数；点数用完后暂停，买点数包后立即恢复（可在「点数」页开自动续点）';
  return o.value.overage_policy === 'BALANCE' || o.value.overage_enabled
    ? '额度用完后从钱包余额按量扣费（余额续用）'
    : '额度用完后暂停对应功能，下月 1 日或购买资源包后恢复';
});
</script>

<template>
  <div class="ov">
    <ReleaseExportRow />
    <div v-if="notice" class="ov-notice" :class="`is-${notice.tone}`">
      <ElIcon><WarningFilled v-if="notice.tone !== 'info'" /><InfoFilled v-else /></ElIcon>
      <span>{{ notice.text }}</span>
      <ElButton v-if="finance && notice.tone !== 'info'" size="small" round type="primary" @click="goTab('plans')">去续费</ElButton>
    </div>

    <div class="ov-top" :class="{ 'is-single': !finance || !wallet }">
      <!-- 当前套餐 -->
      <section class="ov-hero">
        <ElIcon class="ov-hero__watermark"><Medal /></ElIcon>
        <div class="ov-hero__eyebrow">当前套餐</div>
        <h2 class="ov-hero__name">
          {{ editionName(o.edition, o.edition_name) }}
          <ElTag :type="status.tone" size="small" effect="dark" round>{{ status.label }}</ElTag>
        </h2>
        <dl class="ov-hero__facts">
          <div>
            <dt><ElIcon><Calendar /></ElIcon>到期日期</dt>
            <dd>{{ longTerm ? '长期有效' : formatDate(o.expires_at) }}</dd>
          </div>
          <div v-if="!longTerm && days !== null">
            <dt>剩余</dt>
            <dd><strong>{{ days }}</strong> 天</dd>
          </div>
          <div v-if="o.cycle">
            <dt>周期</dt>
            <dd>{{ CYCLE_NAMES[o.cycle] ?? o.cycle }}</dd>
          </div>
        </dl>
        <p v-if="o.pending_change" class="ov-hero__pending">
          已预约：{{ formatDate(o.pending_change.effective_at) }} 起改为{{ editionName(o.pending_change.edition, o.pending_change.edition_name) }}
        </p>
        <div v-if="finance && !isInternal && !o.exempt" class="ov-hero__actions">
          <ElButton class="ov-hero__btn" round :icon="Top" @click="goTab('plans')">{{ isFree ? '升级套餐' : '续费 / 升级' }}</ElButton>
          <ElButton v-if="!isFree" class="ov-hero__btn is-ghost" round :icon="Box" @click="goTab('packs')">买资源包</ElButton>
        </div>
        <p v-else-if="!finance" class="ov-hero__hint">如需升级套餐、购买资源包或充值，请联系企业超级管理员。</p>
      </section>

      <!-- 钱包（仅财务权限） -->
      <section v-if="finance && wallet" class="ov-wallet">
        <div class="ov-wallet__head">
          <span><ElIcon><Coin /></ElIcon>账户余额</span>
          <ElButton link type="primary" @click="goTab('wallet')">明细<ElIcon><ArrowRight /></ElIcon></ElButton>
        </div>
        <div class="ov-wallet__total">
          <em>¥</em>{{ centsNumber(wallet.cash_cents + wallet.gift_cents) }}
        </div>
        <div class="ov-wallet__split">
          <span>现金 {{ formatCents(wallet.cash_cents) }}</span>
          <span>赠送金 {{ formatCents(wallet.gift_cents) }}</span>
          <span v-if="wallet.pending_cents">待扣 {{ formatCents(wallet.pending_cents) }}</span>
        </div>
        <p v-if="lowBalance" class="ov-wallet__low">余额低于提醒金额 {{ formatCents(wallet.low_balance_cents) }}</p>
        <ElButton type="primary" round class="ov-wallet__btn" @click="openRecharge()">充值</ElButton>
      </section>
    </div>

    <!-- G2：统一点数余额（点数模式才有） -->
    <section v-if="pointsMode && pts" class="ov-card ov-points">
      <div class="ov-card__head">
        <h3>AI 点数</h3>
        <ElButton link type="primary" @click="goTab('points')">点数明细<ElIcon><ArrowRight /></ElIcon></ElButton>
      </div>
      <div class="ov-points__body">
        <div class="ov-points__now">
          <span>现在可用</span>
          <strong>{{ pts.unlimited ? '不限' : fmtPts(pts.available) }}</strong>
          <small v-if="!pts.unlimited">点</small>
        </div>
        <ul v-if="!pts.unlimited" class="ov-points__split">
          <li>本月套餐赠送还剩 {{ fmtPts(pts.planLeft) }} / {{ fmtPts(pts.planLimit) }} 点</li>
          <li>买的点 {{ fmtPts(pts.packLeft) }} 点</li>
          <li v-if="pts.held > 0">冻结中 {{ fmtPts(pts.held) }} 点</li>
        </ul>
        <ElButton v-if="finance && !pts.unlimited" round type="primary" plain @click="goTab('points')">买点数</ElButton>
      </div>
    </section>

    <!-- 常用额度 -->
    <section class="ov-card">
      <div class="ov-card__head">
        <h3>本月用量</h3>
        <ElButton link type="primary" @click="goTab('usage')">全部用量<ElIcon><ArrowRight /></ElIcon></ElButton>
      </div>
      <div class="ov-meters">
        <MeterBar v-for="m in meters" :key="m.key" :meter-key="m.key" :usage="m.usage" />
      </div>
      <p class="ov-card__foot">超额策略：{{ overageText }}</p>
    </section>

    <!-- 提醒 -->
    <section v-if="o.alerts?.length" class="ov-card">
      <div class="ov-card__head">
        <h3><ElIcon><Bell /></ElIcon> 提醒</h3>
      </div>
      <ul class="ov-alerts">
        <li v-for="a in o.alerts" :key="a.id" :class="`is-${a.level ?? 'info'}`">
          <strong v-if="a.title">{{ a.title }}</strong>
          <span>{{ a.message }}</span>
          <time>{{ formatDateTime(a.created_at) }}</time>
        </li>
      </ul>
    </section>
  </div>
</template>

<style scoped lang="scss">
@use './pc.scss' as *;

.ov {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.ov-notice {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 10px 16px;
  border-radius: 12px;
  font-size: 13px;

  span {
    flex: 1;
  }

  &.is-warn {
    background: var(--el-color-warning-light-9);
    color: var(--el-color-warning-dark-2);
  }

  &.is-bad {
    background: var(--el-color-danger-light-9);
    color: var(--el-color-danger);
  }

  &.is-info {
    background: var(--el-color-primary-light-9);
    color: var(--el-color-primary);
  }
}

.ov-top {
  display: grid;
  grid-template-columns: minmax(0, 1.6fr) minmax(0, 1fr);
  gap: 16px;

  &.is-single {
    grid-template-columns: minmax(0, 1fr);
  }
}

.ov-hero {
  position: relative;
  overflow: hidden;
  padding: 24px 28px;
  border-radius: 18px;
  background: linear-gradient(135deg, #4d6bfe 0%, #7c5cff 100%);
  color: #fff;
  box-shadow: 0 16px 36px -20px rgb(77 107 254 / 70%);

  &__watermark {
    position: absolute;
    right: -10px;
    bottom: -24px;
    font-size: 150px;
    opacity: 0.12;
  }

  &__eyebrow {
    font-size: 12px;
    opacity: 0.85;
  }

  &__name {
    display: flex;
    align-items: center;
    gap: 10px;
    margin: 6px 0 14px;
    font-size: 26px;
    font-weight: 700;
  }

  &__facts {
    display: flex;
    flex-wrap: wrap;
    gap: 28px;
    margin: 0;

    dt {
      display: flex;
      align-items: center;
      gap: 4px;
      font-size: 12px;
      opacity: 0.8;
    }

    dd {
      margin: 4px 0 0;
      font-size: 15px;
      font-weight: 600;

      strong {
        font-size: 20px;
      }
    }
  }

  &__pending,
  &__hint {
    position: relative;
    margin: 14px 0 0;
    font-size: 12px;
    opacity: 0.9;
  }

  &__actions {
    position: relative;
    display: flex;
    gap: 10px;
    margin-top: 18px;
  }

  &__btn {
    border: 0;
    background: #fff;
    color: #4d6bfe;
    font-weight: 600;

    &.is-ghost {
      border: 1px solid rgb(255 255 255 / 60%);
      background: transparent;
      color: #fff;
    }
  }
}

.ov-wallet {
  @include pc-card;

  display: flex;
  flex-direction: column;
  padding: 20px 22px;

  &__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    font-size: 13px;
    color: var(--el-text-color-secondary);

    span {
      display: inline-flex;
      align-items: center;
      gap: 6px;
    }
  }

  &__total {
    margin: 10px 0 6px;
    font-size: 30px;
    font-weight: 700;
    color: var(--el-text-color-primary);

    em {
      margin-right: 2px;
      font-size: 16px;
      font-style: normal;
    }
  }

  &__split {
    display: flex;
    flex-wrap: wrap;
    gap: 6px 16px;
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }

  &__low {
    margin: 8px 0 0;
    font-size: 12px;
    color: var(--el-color-warning);
  }

  &__btn {
    align-self: flex-start;
    margin-top: auto;
    padding-left: 24px;
    padding-right: 24px;
  }
}

.ov-card {
  @include pc-card;

  padding: 18px 22px;

  &__head {
    @include pc-section-head;

    h3 {
      display: inline-flex;
      align-items: center;
      gap: 6px;
    }
  }

  &__foot {
    margin: 10px 0 0;
    padding-top: 10px;
    border-top: 1px dashed var(--el-border-color-lighter);
    font-size: 12px;
    color: var(--el-text-color-secondary);
  }
}

.ov-points__body {
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: 12px 32px;
}

.ov-points__now {
  display: flex;
  align-items: baseline;
  gap: 6px;

  span {
    font-size: 13px;
    color: var(--el-text-color-secondary);
  }

  strong {
    font-size: 28px;
    font-weight: 700;
    color: var(--el-text-color-primary);
  }

  small {
    font-size: 13px;
    color: var(--el-text-color-secondary);
  }
}

.ov-points__split {
  display: flex;
  flex: 1;
  flex-wrap: wrap;
  gap: 4px 20px;
  margin: 0;
  padding: 0;
  list-style: none;
  font-size: 12px;
  color: var(--el-text-color-secondary);
}

.ov-meters {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 4px 28px;
}

.ov-alerts {
  margin: 0;
  padding: 0;
  list-style: none;

  li {
    display: flex;
    align-items: baseline;
    gap: 10px;
    padding: 8px 0;
    border-bottom: 1px solid var(--el-border-color-extra-light);
    font-size: 13px;

    &:last-child {
      border-bottom: 0;
    }

    strong {
      flex-shrink: 0;
    }

    span {
      flex: 1;
      color: var(--el-text-color-regular);
    }

    time {
      flex-shrink: 0;
      font-size: 12px;
      color: var(--el-text-color-secondary);
    }

    &.is-warning strong,
    &.is-danger strong {
      color: var(--el-color-warning);
    }
  }
}

@media (max-width: 960px) {
  .ov-top {
    grid-template-columns: minmax(0, 1fr);
  }

  .ov-meters {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
}

@media (max-width: 600px) {
  .ov-meters {
    grid-template-columns: minmax(0, 1fr);
  }
}
</style>
