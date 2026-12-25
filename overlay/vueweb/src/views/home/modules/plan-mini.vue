<script setup lang="ts">
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { ElIcon, ElSkeleton } from 'element-plus';
import { ArrowRight, Coin, Grid, User } from '@element-plus/icons-vue';
import type { PlanCenterOverview } from '@/service/api/plan-center';
import type { AiQuotaSummary } from '@/service/api/ai-quota';
import { formatPoints } from '@/service/api/ai-quota';
import { useRouteStore } from '@/store/modules/route';

/**
 * 套餐与用量卡片：展示套餐状态、到期日、本月 AI 额度 / 成员席位 / CUBE 系统数值与简洁进度条。
 */
defineOptions({ name: 'HomePlanMini' });

const props = defineProps<{
  overview: PlanCenterOverview | null;
  quota: AiQuotaSummary | null;
  loading: boolean;
}>();

const router = useRouter();

const UNLIMITED_AT = 1_000_000_000;

const sub = computed(() => props.overview?.subscription ?? null);
const plan = computed(() => props.overview?.current_plan ?? null);
const isPlatform = computed(() => Boolean(props.overview?.is_platform));

const routeStore = useRouteStore();
/**
 * 复核 R3-08：「套餐中心」入口只给真能进去的人看。
 * 套餐中心路由要求服务端菜单下发 plan-center（requiresServerMenu），网关对平台企业成员不下发，
 * 原来平台企业的人点了直接落到 403。这里用与路由守卫同一口径（权威菜单里有 plan-center），
 * 并对平台企业（套餐概览的 is_platform）一律隐藏。
 */
const canOpenPlanCenter = computed(
  () => !isPlatform.value && routeStore.hasAuthoritativeMenuRoute('plan-center'),
);

const STATUS: Record<string, { label: string; tone: 'ok' | 'warn' | 'bad' }> = {
  active: { label: '服务中', tone: 'ok' },
  grace: { label: '宽限期', tone: 'warn' },
  expired: { label: '已到期', tone: 'bad' },
  frozen: { label: '已冻结', tone: 'bad' },
};

const status = computed(() => STATUS[sub.value?.status ?? ''] ?? { label: '服务中', tone: 'ok' as const });

function fmtDate(v: string | null | undefined) {
  if (!v) return '长期';
  return v.match(/^(\d{4}-\d{2}-\d{2})/)?.[1] ?? v;
}

function limitText(key: 'max_employees' | 'max_cube_systems') {
  const limit = plan.value?.quotas[key] ?? 0;
  return limit >= UNLIMITED_AT ? '不限' : String(limit);
}

function usedText(key: 'max_employees' | 'max_cube_systems') {
  const used = props.overview?.usage[key];
  return used === null || used === undefined ? '—' : String(used);
}

interface Row {
  key: string;
  label: string;
  used: string;
  limit: string;
  percent: number;
  visualWidth: number;
  icon: typeof Coin;
}

/**
 * G2：统一点数模式（q.points_mode，数据来自 /billing/points/overview）：显示「现在可用 / 本月共有」点数，
 * 和费用中心「点数」页、AI 工作台角标同一个数；只有真不限（内部无限版等）才写「不限」
 */
function buildPointsRow(q: AiQuotaSummary): Row {
  const available = Math.max(0, Number(q.available ?? q.remaining ?? 0));
  const total = Math.max(0, Number(q.limit ?? 0));
  const left = total > 0 ? Math.round((available / total) * 100) : 0;
  return {
    key: 'ai',
    label: 'AI 点数（可用 / 本月共有）',
    used: q.unlimited ? '不限' : `${formatPoints(available)} 点`,
    limit: q.unlimited ? '不限' : `${formatPoints(total)} 点`,
    percent: q.unlimited ? 0 : Math.max(0, Math.min(100, q.percent)),
    visualWidth: q.unlimited ? 100 : Math.max(available > 0 ? 4 : 0, Math.min(100, left)),
    icon: Coin,
  };
}

function buildAiRow(q: AiQuotaSummary): Row {
  if (q.points_mode) return buildPointsRow(q);
  const limitUnlimited = q.unlimited || !q.enforced;
  const visual = limitUnlimited
    ? Math.min(65, Math.max(12, Math.round(Math.log10((q.used || 1) + 1) * 28)))
    : Math.max(4, q.percent);
  return {
    key: 'ai',
    label: '本月算力点', // jdy2-billing: E plan-mini points
    used: `${formatPoints(q.used)} 点`,
    limit: limitUnlimited ? '不限' : `${formatPoints(q.limit)} 点`,
    percent: limitUnlimited ? 0 : q.percent,
    visualWidth: visual,
    icon: Coin,
  };
}

function buildPlanRow(key: 'max_employees' | 'max_cube_systems'): Row {
  const limit = plan.value?.quotas[key] ?? 0;
  const used = props.overview?.usage[key] ?? null;
  const unlimited = limit >= UNLIMITED_AT;
  const percent = used !== null && !unlimited && limit > 0 ? Math.min(100, Math.round((used / limit) * 100)) : 0;
  const visual = unlimited
    ? Math.min(55, Math.max(10, 12 + Number(used ?? 0) * 2))
    : Math.max(percent, used ? 6 : 0);
  return {
    key,
    label: key === 'max_employees' ? '成员席位' : 'CUBE 系统',
    used: usedText(key),
    limit: limitText(key),
    percent,
    visualWidth: visual,
    icon: key === 'max_employees' ? User : Grid,
  };
}

const rows = computed<Row[]>(() => {
  const out: Row[] = [];
  if (props.quota) out.push(buildAiRow(props.quota));
  if (plan.value) {
    out.push(buildPlanRow('max_employees'), buildPlanRow('max_cube_systems'));
  }
  return out;
});

function tone(p: number) {
  if (p >= 100) return 'is-bad';
  if (p >= 80) return 'is-warn';
  return '';
}

function go() {
  router.push({ name: 'plan-center' as never });
}
</script>

<template>
  <section class="pm">
    <header class="pm__head">
      <h2 class="pm__title">套餐与用量</h2>
      <button v-if="canOpenPlanCenter" type="button" class="pm__more" @click="go">
        <span>费用中心</span><!-- jdy2-billing: E plan-mini entry -->
        <ElIcon :size="13"><ArrowRight /></ElIcon>
      </button>
    </header>

    <ElSkeleton v-if="loading && !overview" :rows="3" animated />

    <template v-else>
      <div class="pm__plan">
        <strong>{{ isPlatform ? '平台企业' : sub?.plan_name || '未订阅' }}</strong>
        <span v-if="!isPlatform" class="pm__status" :class="`is-${status.tone}`">{{ status.label }}</span>
        <small v-if="!isPlatform">到期 {{ fmtDate(sub?.expires_at) }}</small>
      </div>

      <div v-if="isPlatform" class="pm__platform">平台企业不受套餐额度限制。</div>

      <ul v-else class="pm__rows">
        <li v-for="r in rows" :key="r.key" class="pm__row">
          <div class="pm__row-top">
            <span class="pm__row-label">
              <ElIcon class="pm__row-icon" :size="15">
                <component :is="r.icon" />
              </ElIcon>
              <span>{{ r.label }}</span>
            </span>
            <b class="pm__row-val">
              {{ r.used }} <i>/ {{ r.limit }}</i>
            </b>
          </div>
          <div class="pm__bar" :class="tone(r.percent)">
            <i :style="{ width: `${r.visualWidth}%` }" />
          </div>
        </li>
      </ul>
    </template>
  </section>
</template>

<style scoped lang="scss">
.pm {
  display: flex;
  flex-direction: column;
  padding: 22px 24px;
  border-radius: 12px;
  border: 1px solid #e6ebf5;
  background: #ffffff;
  box-shadow: 0 1px 4px rgba(15, 23, 42, 0.03);

  &__head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 14px;
  }

  &__title {
    margin: 0;
    font-size: 16px;
    font-weight: 600;
    color: #1e293b;
  }

  &__more {
    display: inline-flex;
    align-items: center;
    gap: 3px;
    padding: 0;
    border: 0;
    background: transparent;
    font-size: 13px;
    font-weight: 500;
    color: #4f46e5;
    cursor: pointer;

    &:hover {
      color: #4338ca;
    }
  }

  &__plan {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 8px;
    margin-bottom: 16px;

    strong {
      font-size: 17px;
      font-weight: 700;
      color: #1e293b;
    }

    small {
      font-size: 12px;
      color: #64748b;
    }
  }

  &__status {
    padding: 2px 8px;
    border-radius: 6px;
    font-size: 11px;
    font-weight: 600;

    &.is-ok {
      color: #047857; /* 审计 Z-181：浅绿底上 #059669 不足 4.5:1 */
      background: #ecfdf5;
    }

    &.is-warn {
      color: #b45309;
      background: #fffbeb;
    }

    &.is-bad {
      color: #b91c1c; /* 审计 Z-181：浅红底上 #dc2626 不足 4.5:1 */
      background: #fef2f2;
    }
  }

  &__platform {
    padding: 14px;
    border-radius: 10px;
    background: #f8fafc;
    font-size: 13px;
    color: #64748b;
  }

  &__rows {
    display: flex;
    flex-direction: column;
    gap: 14px;
    margin: 0;
    padding: 0;
    list-style: none;
  }

  &__row-top {
    display: flex;
    align-items: center;
    justify-content: space-between;
    margin-bottom: 7px;
    font-size: 13px;
  }

  &__row-label {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    color: #475569;
  }

  &__row-icon {
    color: #64748b;
  }

  &__row-val {
    font-weight: 700;
    color: #1e293b;
    font-variant-numeric: tabular-nums;

    i {
      font-style: normal;
      font-weight: 400;
      color: #64748b; /* 审计 Z-181：slate-400 在白底只有 2.56:1，提到 slate-500（4.76:1） */
    }
  }

  &__bar {
    height: 6px;
    overflow: hidden;
    border-radius: 999px;
    background: #eef2f8;

    i {
      display: block;
      height: 100%;
      border-radius: 999px;
      background: linear-gradient(90deg, #4f46e5, #6366f1);
      transition: width 0.25s ease;
    }

    &.is-warn i {
      background: #f59e0b;
    }

    &.is-bad i {
      background: #ef4444;
    }
  }
}
</style>
