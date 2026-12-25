<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import { useRouter } from 'vue-router';
import { ElAlert, ElButton, ElEmpty, ElSkeleton, ElTag } from 'element-plus';
import { Refresh } from '@element-plus/icons-vue';
import { formatCents, formatDate, formatDateTime, remainingDays } from '@/components/billing/billing-format';
import {
  PartnerStatusTag,
  SUBJECT_TYPES,
  handlePartnerError,
  membershipStatusMeta,
} from '@/components/partner';
import {
  fetchPartnerMe,
  fetchPartnerNotifications,
  fetchPartnerScoreSummary,
  fetchPartnerTodos,
  markPartnerNotificationRead,
} from '@/service/api/partner-core';
import { safeOpenUrl } from '@/utils/jdy2-safe-url';
import { useRouteStore } from '@/store/modules/route';
import { partnerPageDef, partnerStage } from '@/components/partner/partner-center-menu';
import { ORDER_STATUS } from '@/components/market-seller/seller-dict';
import { fetchPartnerSales } from '@/service/api/market-partner';
import { TIER_ACTIONS, TIER_TAG, type TierSummary, fetchMyTier, rateText } from '@/service/api/partner-tier';
import { type CommissionOverview, fetchCommissionOverview, yuan } from '@/service/api/partner-commission';

/**
 * 合作伙伴中心 · 概览（契约 §8 partner-center_overview；P6 B.3.1）：
 * 身份卡（状态、标记、到期、进行中的变更）、评分（E 包接口可用时）、待办、通知。
 * 申请提交后（APPLYING 起）网关就下发本页，所以入驻中的身份也在这里显示进度入口。
 * 服务商体系 V2（product/20 V6）：加「合作等级」卡（当前等级、有效推广组织数、距下一级还差几家、待生效降级）和
 * 「推广收益」卡（本月预估 / 待结算 / 已结算，数据来自 N2 的 /partner/commission/overview；接口未上线或关闭时显示占位）。
 * 菜单整理（product/62）：最上面是快捷入口，接着待办和收入，再是最近订单；入口只列左侧栏里有的页面，
 * 最近订单只在有「商品订单与货款」菜单时才读。
 * 合作伙伴身份免费、长期有效：不再显示到期 / 自动续费 / 钱包补缴。
 */
defineOptions({ name: 'PartnerCenterOverview' });

const router = useRouter();
const routeStore = useRouteStore();

const menuKeys = computed(
  () => routeStore.menus.find((m) => m.key === 'partner-center')?.children?.map((c) => c.key as string) ?? [],
);
/** 是否已入驻以身份数据为准（菜单慢或没取到时不会误显示成入驻中）；身份还没读到时先按菜单判断 */
const stage = computed(() => {
  if (!me.value) return partnerStage(routeStore.menus);
  return memberships.value.some((m) => m.status !== 'APPLYING' && m.status !== 'ONBOARDING') ? 'established' : 'onboarding';
});

/** 快捷入口：按最常办的事排，没有权限或没开放的不出现，最多 6 个 */
const QUICK_KEYS = ['promo', 'customers', 'earnings', 'market-products', 'market-sales', 'delegations', 'pool', 'profile', 'team', 'score'];
const quickLinks = computed(() =>
  stage.value === 'established'
    ? QUICK_KEYS.map((k) => `partner-center_${k}`)
        .filter((k) => menuKeys.value.includes(k))
        .slice(0, 6)
        .flatMap((k) => partnerPageDef(k) ?? [])
    : [],
);

function goPage(name: string) {
  router.push({ name: name as never }).catch(() => undefined);
}

/** 入驻中左侧栏只留「申请入驻 / 查看进度」，资料和团队这两页改从身份卡片进（有权限才显示，和原来的菜单一致） */
const canPrepare = computed(
  () =>
    stage.value === 'onboarding' &&
    routeStore.hasAuthoritativeMenuRoute('partner-center_profile') &&
    routeStore.hasAuthoritativeMenuRoute('partner-center_team'),
);

const canSeeSales = computed(() => menuKeys.value.includes('partner-center_market-sales'));
const orders = ref<Api.MarketPartner.SaleLine[]>([]);
/** 订单读不到（没开放 / 没权限 / 出错）时整块不显示，不打扰 */
const ordersReady = ref(false);

async function loadOrders() {
  ordersReady.value = false;
  if (!canSeeSales.value) return;
  try {
    orders.value = (await fetchPartnerSales({ page: 1, per_page: 5 })).items.slice(0, 5);
    ordersReady.value = true;
  } catch {
    orders.value = [];
  }
}

const loading = ref(true);
const me = ref<Api.PartnerCore.Me | null>(null);
const todos = ref<Api.PartnerCore.Todo[]>([]);
const notices = ref<Api.PartnerCore.Notification[]>([]);
const score = ref<{ score: number | null; tier?: string | null; tags?: string[]; tag_names?: string[] } | null>(null);
const tier = ref<TierSummary | null>(null);
const commission = ref<CommissionOverview | null>(null);
/** ok：有数据；off：平台未开启推广收益；pending：接口暂不可用（N2 未上线），显示占位 */
const commissionState = ref<'ok' | 'off' | 'pending'>('pending');
const tierProgress = computed(() => {
  const t = tier.value;
  if (!t?.tier || !t.next) return 100;
  const from = t.tier.min_effective_clients;
  const span = Math.max(1, t.next.min_effective_clients - from);
  return Math.min(100, Math.max(0, Math.round((((t.effective_clients ?? 0) - from) / span) * 100)));
});
const lastTierEvent = computed(() => (tier.value?.history ?? []).find((h) => h.action !== 'INIT') ?? null);
/** 标签显示名：后端 /partner/score/summary 同时给 tags（code）和 tag_names（显示名），优先显示名（R3 P2） */
const scoreTags = computed(() => (score.value?.tag_names?.length ? score.value.tag_names : (score.value?.tags ?? [])));

const OPEN = ['APPLYING', 'ONBOARDING', 'ACTIVE', 'GRACE', 'SUSPENDED', 'DEACTIVATED', 'EXITING'];
const memberships = computed(() => (me.value?.memberships ?? []).filter((m) => OPEN.includes(m.status)));

async function load() {
  loading.value = true;
  try {
    me.value = await fetchPartnerMe();
  } catch (e) {
    handlePartnerError(e, '伙伴信息加载失败');
  } finally {
    loading.value = false;
  }
  if (!me.value?.subject) return;
  loadOrders();
  // 待办、通知、评分互不依赖，失败只影响各自区域
  const [t, n, s, tr, c] = await Promise.allSettled([
    fetchPartnerTodos({ status: 'OPEN' }),
    fetchPartnerNotifications({ page: 1, per_page: 8 }),
    fetchPartnerScoreSummary(),
    fetchMyTier(),
    fetchCommissionOverview(),
  ]);
  todos.value = t.status === 'fulfilled' ? t.value : [];
  notices.value = n.status === 'fulfilled' ? n.value.items : [];
  score.value = s.status === 'fulfilled' ? s.value : null;
  tier.value = tr.status === 'fulfilled' && tr.value?.is_partner ? tr.value : null;
  commission.value = c.status === 'fulfilled' ? c.value : null;
  commissionState.value = !commission.value ? 'pending' : commission.value.enabled === false ? 'off' : 'ok';
}

onMounted(load);

/** 横幅：只挑最需要处理的一件事 */
const banner = computed(() => {
  const ms = memberships.value;
  const susp = ms.find((m) => m.status === 'SUSPENDED');
  if (susp)
    return {
      type: 'error' as const,
      text: `${susp.role_type_name} 已暂停：名录已隐藏、不能接新业务。续费后恢复${susp.suspend_ends_at ? `（${formatDate(susp.suspend_ends_at)} 前未续费将停用）` : ''}。`,
      id: susp.id,
    };
  const grace = ms.find((m) => m.status === 'GRACE');
  if (grace)
    return {
      type: 'warning' as const,
      text: `${grace.role_type_name} 已到期，宽限期至 ${formatDate(grace.grace_ends_at)}，期间照常可用，请尽快续费。`,
      id: grace.id,
    };
  const arrears = ms.find((m) => m.flags.includes('ARREARS'));
  if (arrears)
    return {
      type: 'warning' as const,
      text: `${arrears.role_type_name} 有待处理的违约账单，部分能力受限，请到「合作身份与等级」查看。`,
      id: arrears.id,
      view: true,
    };
  const dg = tier.value?.pending_downgrade;
  if (dg)
    return {
      type: 'warning' as const,
      text: `近 ${tier.value?.window_months ?? 12} 个月有效推广组织低于「${tier.value?.tier?.name ?? ''}」门槛，${formatDate(dg.effective_at)} 起将调整为「${dg.to_name}」。期间达标会自动取消。`,
      id: 0,
      tier: true,
    };
  return null;
});

function daysLeft(m: Api.PartnerCore.Membership) {
  return m.status === 'ACTIVE' ? remainingDays(m.expires_at) : null;
}

function goMemberships(id?: number) {
  router.push({ name: 'partner-center_memberships' as never, query: id ? { membership: String(id) } : {} });
}

function goEarnings() {
  router.push({ name: 'partner-center_earnings' as never }).catch(() => undefined);
}

function goJoin(purpose?: string) {
  router.push({ name: 'partner-join' as never, query: purpose ? { purpose } : {} });
}

function goFlow(m: Api.PartnerCore.Membership) {
  router.push({
    name: 'partner-join' as never,
    query: { membership: String(m.id), ...(m.current_flow_instance_no ? { instance: m.current_flow_instance_no } : {}) },
  });
}

function goScore() {
  router.push({ name: 'partner-center_score' as never }).catch(() => undefined);
}

function openLink(link?: string | null) {
  if (!link) return;
  if (link.startsWith('/')) router.push(link).catch(() => undefined);
  else safeOpenUrl(link);
}

async function openNotice(n: Api.PartnerCore.Notification) {
  if (!n.read_at) {
    markPartnerNotificationRead(n.id)
      .then(() => {
        n.read_at = new Date().toISOString();
      })
      .catch(() => undefined);
  }
  openLink(n.link);
}

function overdue(t: Api.PartnerCore.Todo) {
  return Boolean(t.due_at && Date.parse(t.due_at.replace(' ', 'T')) < Date.now());
}
</script>

<template>
  <div class="pp-page">
    <header class="pp-head">
      <div>
        <h2>{{ stage === 'established' ? '伙伴首页' : '入驻进度' }}</h2>
        <p v-if="me?.subject">
          {{ me.subject.name }} · {{ SUBJECT_TYPES[me.subject.subject_type] ?? me.subject.subject_type }}
          <template v-if="me.subject.first_joined_at"> · {{ formatDate(me.subject.first_joined_at) }} 入驻</template>
        </p>
      </div>
      <div class="pp-head__actions">
        <ElButton :icon="Refresh" :loading="loading" @click="load">刷新</ElButton>
      </div>
    </header>

    <ElSkeleton v-if="loading && !me" :rows="6" animated />

    <section v-else-if="!me?.subject" class="pp-card">
      <ElEmpty description="当前企业还不是合作伙伴">
        <ElButton type="primary" @click="goJoin()">成为合作伙伴</ElButton>
      </ElEmpty>
    </section>

    <template v-else>
      <ElAlert v-if="banner" :type="banner.type" :closable="false" show-icon>
        <template #title>
          <span>{{ banner.text }}</span>
          <ElButton v-if="banner.view" link type="primary" class="ml-8px" @click="goMemberships(banner.id)">去查看</ElButton>
          <ElButton v-else-if="!banner.tier" link type="primary" class="ml-8px" @click="goMemberships(banner.id)">去续费</ElButton>
        </template>
      </ElAlert>

      <nav v-if="quickLinks.length" class="ov-quick" aria-label="快捷入口">
        <button v-for="q in quickLinks" :key="q.key" type="button" @click="goPage(q.key)">
          <SvgIcon :local-icon="q.localIcon" class="ov-quick__icon" />
          <span>
            <strong>{{ q.title }}</strong>
            <small>{{ q.desc }}</small>
          </span>
        </button>
      </nav>

      <div :class="{ 'pp-split': stage === 'established' }">
        <section class="pp-card">
          <div class="pp-card__head">
            <h3 class="pp-card__title">
              待办
              <ElTag v-if="todos.length" type="danger" size="small" round>{{ todos.length }}</ElTag>
            </h3>
          </div>
          <ElEmpty v-if="!todos.length" :image-size="64" description="暂无待办" />
          <ul v-else class="ov-list">
            <li v-for="t in todos" :key="t.id" :class="{ 'is-link': Boolean(t.link) }" @click="openLink(t.link)">
              <span class="ov-list__title">{{ t.title }}</span>
              <small :class="{ 'is-overdue': overdue(t) }">
                {{ t.due_at ? `${overdue(t) ? '已超时' : '截止'} ${formatDateTime(t.due_at)}` : formatDateTime(t.created_at) }}
              </small>
            </li>
          </ul>
        </section>
        <section v-if="stage === 'established'" class="pp-card ov-comm">
          <div class="pp-card__head">
            <h3 class="pp-card__title">推广收益</h3>
            <ElButton v-if="commissionState === 'ok' && menuKeys.includes('partner-center_earnings')" link type="primary" @click="goEarnings">查看明细</ElButton>
          </div>
          <div class="ov-comm__grid">
            <div>
              <small>本月预估佣金</small>
              <strong>{{ commissionState === 'ok' ? yuan(commission?.month_estimate_cents) : '—' }}</strong>
            </div>
            <div>
              <small>待结算</small>
              <strong>{{ commissionState === 'ok' ? yuan(commission?.pending_settlement_cents) : '—' }}</strong>
            </div>
            <div>
              <small>已结算</small>
              <strong>{{ commissionState === 'ok' ? yuan(commission?.settled_cents) : '—' }}</strong>
            </div>
          </div>
          <p v-if="commissionState === 'pending'" class="pp-muted">推广收益数据暂未开通，开通后在这里显示。</p>
          <p v-else-if="commissionState === 'off'" class="pp-muted">平台暂未开启推广收益。</p>
        </section>
      </div>

      <div v-if="tier || ordersReady" :class="{ 'pp-split': tier && ordersReady }">
        <section v-if="tier" class="pp-card ov-tier">
          <div class="pp-card__head">
            <h3 class="pp-card__title">
              合作等级
              <ElTag v-if="tier.tier" :type="TIER_TAG[tier.tier.code] ?? 'info'" effect="dark" round>{{ tier.tier.name }}</ElTag>
              <ElTag v-if="tier.floor_tier_code" size="small" effect="plain">平台指定保底</ElTag>
            </h3>
          </div>
          <div class="ov-tier__num">
            <strong>{{ tier.effective_clients ?? 0 }}</strong>
            <span>家有效推广组织（近 {{ tier.window_months ?? 12 }} 个月）</span>
          </div>
          <div class="ov-tier__bar"><i :style="{ width: `${tierProgress}%` }" /></div>
          <p class="pp-muted ov-tier__gap">
            <template v-if="tier.next">再推广 <b>{{ tier.next.gap }}</b> 家有效组织晋级「{{ tier.next.name }}」（门槛 {{ tier.next.min_effective_clients }} 家）</template>
            <template v-else>已是最高等级</template>
          </p>
          <dl v-if="tier.tier" class="pp-kv">
            <div>
              <dt>首购分成</dt>
              <dd>{{ rateText(tier.tier.first_rate_bp) }}</dd>
            </div>
            <div>
              <dt>续费分成</dt>
              <dd>{{ rateText(tier.tier.renew_rate_bp) }}</dd>
            </div>
            <div>
              <dt>应用分成</dt>
              <dd>{{ rateText(tier.tier.app_rate_bp) }}</dd>
            </div>
          </dl>
          <p v-if="lastTierEvent" class="pp-muted ov-tier__last">
            最近变动：{{ TIER_ACTIONS[lastTierEvent.action] ?? lastTierEvent.action }} · {{ formatDate(lastTierEvent.effective_at || lastTierEvent.created_at) }}
          </p>
        </section>

        <section v-if="ordersReady" class="pp-card">
          <div class="pp-card__head">
            <h3 class="pp-card__title">最近订单</h3>
            <ElButton link type="primary" @click="goPage('partner-center_market-sales')">全部订单</ElButton>
          </div>
          <ElEmpty v-if="!orders.length" :image-size="64" description="还没有订单" />
          <ul v-else class="ov-list">
            <li v-for="o in orders" :key="`${o.order_no}-${o.line_no}`">
              <span class="ov-list__title">{{ o.product_title || o.order_no }}</span>
              <small>
                {{ ORDER_STATUS[String(o.status ?? '')]?.label ?? o.status ?? '' }}
                · {{ formatCents(o.amount_cents ?? 0) }}
                <template v-if="o.paid_at"> · {{ formatDate(o.paid_at) }}</template>
              </small>
            </li>
          </ul>
        </section>
      </div>

      <div class="pp-grid">
        <article v-for="m in memberships" :key="m.id" class="pp-card ov-ms">
          <div class="pp-card__head">
            <h3 class="pp-card__title">
              {{ m.role_type_name }}
              <small v-if="m.plan_name">{{ m.plan_name }}</small>
            </h3>
            <PartnerStatusTag :status="m.status" :flags="m.flags" />
          </div>
          <dl class="pp-kv">
            <div>
              <dt>到期</dt>
              <dd>
                <template v-if="!m.expires_at && m.activated_at">长期有效</template>
                <template v-else>
                  {{ formatDate(m.expires_at) }}
                  <small v-if="daysLeft(m) !== null" class="pp-muted">（{{ daysLeft(m) }} 天）</small>
                </template>
              </dd>
            </div>
            <div v-if="m.status === 'GRACE'">
              <dt>宽限至</dt>
              <dd>{{ formatDate(m.grace_ends_at) }}</dd>
            </div>
            <div v-if="m.status === 'SUSPENDED'">
              <dt>暂停至</dt>
              <dd>{{ formatDate(m.suspend_ends_at) }}</dd>
            </div>
            <div v-if="m.expires_at">
              <dt>自动续费</dt>
              <dd>{{ m.auto_renew ? '已开启' : '未开启' }}</dd>
            </div>
          </dl>
          <p v-if="m.pending_change" class="ov-ms__change">
            已排期：{{ m.pending_change.type === 'DOWNGRADE' ? '降级' : '变更' }}到「{{ m.pending_change.to_plan_name || m.pending_change.to_plan_code }}」
            <template v-if="m.pending_change.effective_at">，{{ formatDate(m.pending_change.effective_at) }} 生效</template>
          </p>
          <p class="pp-muted ov-ms__desc">{{ membershipStatusMeta(m.status).desc }}</p>
          <div class="pp-actions">
            <ElButton v-if="m.status === 'APPLYING' || m.status === 'ONBOARDING'" type="primary" size="small" @click="goFlow(m)">
              查看入驻进度
            </ElButton>
            <ElButton v-else size="small" @click="goMemberships(m.id)">合作身份与等级</ElButton>
            <template v-if="m.status === 'APPLYING' || m.status === 'ONBOARDING'">
              <ElButton v-if="canPrepare" size="small" @click="goPage('partner-center_profile')">先填资料与主页</ElButton>
              <ElButton v-if="canPrepare" size="small" @click="goPage('partner-center_team')">先加团队成员</ElButton>
            </template>
          </div>
        </article>
      </div>

      <div>
        <div class="ov-side">
          <section v-if="score && score.score !== null" class="pp-card ov-score" @click="goScore">
            <div class="pp-card__head">
              <h3 class="pp-card__title">我的评分</h3>
              <span class="pp-muted">查看拆解</span>
            </div>
            <div class="ov-score__num">
              <strong>{{ score.score }}</strong>
              <span v-if="score.tier">{{ score.tier }}</span>
            </div>
            <div v-if="scoreTags.length" class="ov-score__tags">
              <ElTag v-for="tag in scoreTags" :key="tag" size="small" effect="plain">{{ tag }}</ElTag>
            </div>
          </section>

          <section class="pp-card">
            <div class="pp-card__head">
              <h3 class="pp-card__title">通知</h3>
            </div>
            <ElEmpty v-if="!notices.length" :image-size="64" description="暂无通知" />
            <ul v-else class="ov-list">
              <li v-for="n in notices" :key="n.id" class="is-link" :class="{ 'is-unread': !n.read_at }" @click="openNotice(n)">
                <span class="ov-list__title">{{ n.title }}</span>
                <small>{{ formatDateTime(n.created_at) }}</small>
              </li>
            </ul>
          </section>
        </div>
      </div>
    </template>
  </div>
</template>

<style scoped lang="scss">
@use '@/components/partner/partner-page.scss';

.ov-ms {
  display: flex;
  flex-direction: column;

  &__change {
    margin: 10px 0 0;
    padding: 6px 10px;
    border-radius: 6px;
    font-size: 12px;
    color: var(--el-color-warning-dark-2);
    background: var(--el-color-warning-light-9);
  }

  &__desc {
    margin: 10px 0 0;
  }

  .pp-actions {
    margin-top: auto;
    padding-top: 12px;
  }
}

.ov-quick {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
  gap: 12px;

  button {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 14px 16px;
    border: 1px solid var(--el-border-color-lighter);
    border-radius: 12px;
    background: var(--el-bg-color);
    text-align: left;
    cursor: pointer;

    &:hover,
    &:focus-visible {
      border-color: var(--el-color-primary);
    }
  }

  &__icon {
    flex: none;
    font-size: 22px;
    color: var(--el-color-primary);
  }

  strong {
    display: block;
    font-size: 14px;
    font-weight: 600;
    color: var(--el-text-color-primary);
  }

  small {
    display: block;
    margin-top: 2px;
    font-size: 12px;
    line-height: 1.4;
    color: var(--el-text-color-secondary);
  }

  // 手机宽度：两列、只留名字，不把待办挤到下一屏
  @media (max-width: 639px) {
    grid-template-columns: repeat(2, minmax(0, 1fr));

    button {
      padding: 12px;
    }

    small {
      display: none;
    }
  }
}

.ov-tier {
  &__num {
    display: flex;
    align-items: baseline;
    gap: 8px;

    strong {
      font-size: 32px;
      font-weight: 700;
      color: var(--el-color-primary);
    }

    span {
      font-size: 13px;
      color: var(--el-text-color-regular);
    }
  }

  &__bar {
    height: 6px;
    margin: 10px 0 6px;
    overflow: hidden;
    border-radius: 3px;
    background: var(--el-fill-color);

    i {
      display: block;
      height: 100%;
      border-radius: 3px;
      background: var(--el-color-primary);
    }
  }

  &__gap,
  &__last {
    margin: 0 0 10px;
    font-size: 13px;
  }
}

.ov-comm {
  &__grid {
    display: grid;
    grid-template-columns: repeat(3, minmax(0, 1fr));
    gap: 12px;
    margin-bottom: 8px;

    @media (max-width: 639px) {
      grid-template-columns: 1fr;
      gap: 8px;
    }

    div {
      padding: 12px;
      border-radius: 8px;
      background: var(--el-fill-color-lighter);
    }

    small {
      display: block;
      font-size: 12px;
      color: var(--el-text-color-secondary);
    }

    strong {
      display: block;
      margin-top: 6px;
      font-size: 20px;
      font-weight: 700;
      color: var(--el-text-color-primary);
    }
  }
}

.pp-split > * {
  min-width: 0;
}

.ov-side {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.ov-list {
  margin: 0;
  padding: 0;
  list-style: none;

  li {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 10px 4px;
    border-bottom: 1px dashed var(--el-border-color-lighter);

    &:last-child {
      border-bottom: 0;
    }

    &.is-link {
      cursor: pointer;

      &:hover .ov-list__title {
        color: var(--el-color-primary);
      }
    }

    &.is-unread .ov-list__title::before {
      content: '';
      display: inline-block;
      width: 6px;
      height: 6px;
      margin-right: 6px;
      border-radius: 50%;
      background: var(--el-color-danger);
      vertical-align: middle;
    }

    small {
      flex: none;
      font-size: 12px;
      color: var(--el-text-color-secondary);

      &.is-overdue {
        color: var(--el-color-danger);
      }
    }
  }

  &__title {
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    font-size: 14px;
    color: var(--el-text-color-primary);
  }
}

.ov-score {
  cursor: pointer;

  &__num {
    display: flex;
    align-items: baseline;
    gap: 10px;

    strong {
      font-size: 36px;
      font-weight: 700;
      color: var(--el-color-primary);
    }

    span {
      font-size: 14px;
      color: var(--el-text-color-regular);
    }
  }

  &__tags {
    display: flex;
    flex-wrap: wrap;
    gap: 6px;
    margin-top: 8px;
  }
}
</style>
