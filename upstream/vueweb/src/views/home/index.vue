<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue';
import {
  fetchMyApprovalTasks,
  fetchMyCcTasks,
  fetchMyInitiatedInstances,
} from '@/service/api/approval-runtime';
import { fetchStudioSessions } from '@/service/api/ai-studio';
import { fetchInsightSystems } from '@/service/api/ai-insight';
import { fetchAiAclMe } from '@/service/api/ai-system';
import { fetchAiQuota } from '@/service/api/ai-quota';
// 下面三行原来由 patches.d 75/77/79 打进来；首页改成分角色布局后直接写在 overlay 里，行尾 marker 让补丁识别为「已打过」
import { fetchHomePlanOverview as fetchPlanCenterOverview } from '@/service/api/billing'; // jdy2-billing: E home card（先读 billing 概览，失败回落老接口）
import PartnerHomeCard from '@/components/partner/partner-home-card.vue'; // jdy2-partner: J home import
import MarketHomeCard from '@/components/market/market-home-card.vue'; // jdy2-market: MF1 home import
import type { AiStudioSessionSummary } from '@/service/api/ai-studio';
import type { AiInsightSystem } from '@/service/api/ai-insight';
import type { AiQuotaSummary } from '@/service/api/ai-quota';
import type { PlanCenterOverview } from '@/service/api/plan-center';
import { useSystemConfigListStore } from '@/store/modules/system-config-list';
import { useAuthStore } from '@/store/modules/auth';
import ApprovalApps from './modules/approval-apps.vue';
import type { ApprovalCounts } from './modules/approval-apps.vue';
import HeroLaunch from './modules/hero-launch.vue';
import MySystems from './modules/my-systems.vue';
import InsightEntry from './modules/insight-entry.vue';
import PlanMini from './modules/plan-mini.vue';
import Announcements from './modules/announcements.vue';
import EmployeeGreet from './modules/employee-greet.vue';
import { fetchHomeTodoCount } from './modules/todo-count';
import { type ApprovalCountKind, fetchApprovalKindCount } from './modules/approval-kind-count';

/**
 * 首页 = 工作台（jdy2 overlay 覆盖上游 home/index.vue）。
 *
 * 按角色分三种布局（原型 product/prototype/首页-分角色原型.html）：
 *   超级管理员：AI 横幅 / 审批四格 / 我的系统 | 套餐与用量 / AI 问数 | 合作伙伴 / 推荐应用 | 公告
 *   管理员：    AI 横幅 / 审批四格 / 我的系统 | AI 问数 / 推荐应用 | 公告（不看套餐、合作伙伴）
 *   员工：      问候条 / 审批四格 / 我的系统（只读）| 公告 / AI 问数（有可问的系统才显示）
 * 角色取 /auth/me 的 identity（中文标签「企业超级管理员 / 管理员 / 企业成员」，也兼容英文枚举）和 is_owner。
 * 这里只决定首页摆什么；各页面能不能进仍由服务端菜单和接口权限说了算。
 * 自己取数、可能不渲染的卡片（合作伙伴、推荐应用）所在格子空了会被 CSS 收起，不留空白。
 */
defineOptions({ name: 'HomeWorkbench' });

const systemListStore = useSystemConfigListStore();
const authStore = useAuthStore();

type HomeRole = 'owner' | 'admin' | 'staff';
const role = computed<HomeRole>(() => {
  const { identity, isOwner } = authStore.userInfo;
  if (Boolean(isOwner) || identity === '企业超级管理员' || identity === 'super_admin') return 'owner';
  if (identity === '管理员' || identity === 'admin') return 'admin';
  return 'staff';
});
const isStaff = computed(() => role.value === 'staff');

const approvalCounts = reactive<ApprovalCounts>({
  todo: null,
  initiated: null,
  done: null,
  cc: null,
});

const generating = ref<AiStudioSessionSummary[] | null>(null);
const insightSystems = ref<AiInsightSystem[] | null>(null);
const quota = ref<AiQuotaSummary | null>(null);
const overview = ref<PlanCenterOverview | null>(null);
const systemsLoading = ref(true);
const insightLoading = ref(true);
const planLoading = ref(true);

const heroRef = ref<InstanceType<typeof HeroLaunch> | null>(null);

const systems = computed(() => systemListStore.accessibleItems);
const systemCount = computed(() => (systemsLoading.value && !systems.value.length ? null : systems.value.length));
const generatingCount = computed(() => (generating.value === null ? null : generating.value.length));

/**
 * 有没有 AI 工作台 / AI 问数的权限（/acl/me 任何成员都能读）。没有的成员不去请求 AI 会话 / AI 问数接口，
 * 免得每次进首页控制台两条 403 AI_FORBIDDEN（FD8 E02 F-15 / E03 P2-2）。取不到按「有」处理，和原来一样去请求。
 * R1：分开看「AI 生成系统」「AI 问数」两项（管理员权限配置 → AI 应用权限）；没有的不显示对应入口。
 */
type AiHomeAccess = { studio: boolean; studioEdit: boolean; insight: boolean };
const aiAccess = ref<AiHomeAccess>({ studio: true, studioEdit: true, insight: true });
let aiReadPromise: Promise<AiHomeAccess> | null = null;
function loadAiAccess(): Promise<AiHomeAccess> {
  aiReadPromise ??= fetchAiAclMe()
    .then((me) => {
      const apps = me?.apps;
      const read = me?.can?.read !== false;
      const access: AiHomeAccess = apps
        ? { studio: apps.studio !== 'none', studioEdit: apps.studio === 'edit', insight: apps.insight !== 'none' }
        : { studio: read, studioEdit: me?.can?.write !== false, insight: read };
      aiAccess.value = access;
      return access;
    })
    .catch(() => aiAccess.value);
  return aiReadPromise;
}
function canReadAi(): Promise<boolean> {
  return loadAiAccess().then((a) => a.studio);
}

/** 还在工作台里、没发布也没归档的会话 */
const GENERATING_PHASES = new Set(['drafting', 'clarified', 'outlined', 'generating', 'needs_fix', 'ready']);

/** 真实条数优先（列表接口最多 200 条，FD8 E03 P2-6）；后端不支持时退回「拉列表数条数」 */
function countWithFallback(kind: ApprovalCountKind, fallback: () => Promise<unknown[]>): Promise<number> {
  return fetchApprovalKindCount(kind).then((n) =>
    n !== null
      ? n
      : fallback()
          .then((list) => list.length)
          .catch(() => 0),
  );
}

async function loadApprovalCounts() {
  fetchHomeTodoCount().then((n) => {
    approvalCounts.todo = n;
  });
  countWithFallback('initiated', () => fetchMyInitiatedInstances()).then((n) => {
    approvalCounts.initiated = n;
  });
  countWithFallback('done', () => fetchMyApprovalTasks({ status: 'done', taskType: 'approve' })).then((n) => {
    approvalCounts.done = n;
  });
  countWithFallback('cc', () => fetchMyCcTasks()).then((n) => {
    approvalCounts.cc = n;
  });
}

async function loadSystems() {
  systemsLoading.value = true;
  try {
    if (!systemListStore.accessibleItems.length) await systemListStore.fetchAccessibleList();
  } catch {
    // 侧栏菜单同源，这里失败不单独提示
  }
  try {
    if (isStaff.value || !(await canReadAi())) {
      generating.value = [];
      return;
    }
    const all = await fetchStudioSessions();
    generating.value = all.filter((s) => GENERATING_PHASES.has(s.phase) && !s.target_system_app_id);
  } catch {
    generating.value = [];
  } finally {
    systemsLoading.value = false;
  }
}

async function loadInsight() {
  insightLoading.value = true;
  try {
    insightSystems.value = (await loadAiAccess()).insight ? await fetchInsightSystems() : [];
  } catch {
    insightSystems.value = [];
  } finally {
    insightLoading.value = false;
  }
}

async function loadPlan() {
  planLoading.value = true;
  const [q, o] = await Promise.allSettled([fetchAiQuota(), fetchPlanCenterOverview()]);
  quota.value = q.status === 'fulfilled' ? q.value : null;
  overview.value = o.status === 'fulfilled' ? o.value : null;
  planLoading.value = false;
}

/** 员工只有真有可问的系统时才显示 AI 问数卡片 */
const showInsight = computed(() => aiAccess.value.insight && (!isStaff.value || (insightSystems.value?.length ?? 0) > 0));

onMounted(() => {
  loadApprovalCounts();
  loadSystems();
  loadInsight();
  if (role.value === 'owner') loadPlan();
});
</script>

<template>
  <div class="home" :class="`home--${role}`">
    <EmployeeGreet v-if="isStaff || !aiAccess.studioEdit" :todo-count="approvalCounts.todo" />
    <HeroLaunch
      v-else
      ref="heroRef"
      :system-count="systemCount"
      :todo-count="approvalCounts.todo"
      :generating-count="generatingCount"
    />

    <ApprovalApps :todo-count="approvalCounts.todo" :counts="approvalCounts" />
    <!-- jdy2-partner: J home card —— 合作伙伴卡片只在超级管理员布局里（见下方第二行右侧） -->
    <!-- jdy2-market: MF1 home card —— 推荐应用只在超管 / 管理员布局里（见下方第三行左侧） -->

    <!-- 超级管理员 -->
    <template v-if="role === 'owner'">
      <div class="home__split">
        <MySystems class="home__left" :readonly="!aiAccess.studioEdit" :systems="systems" :generating="generating" :loading="systemsLoading" @launch="heroRef?.focus()" />
        <PlanMini class="home__right" :overview="overview" :quota="quota" :loading="planLoading" />
      </div>
      <div class="home__split">
        <InsightEntry v-if="aiAccess.insight" class="home__left" :systems="insightSystems" :loading="insightLoading" />
        <div class="home__right home__slot"><PartnerHomeCard /></div>
      </div>
      <div class="home__split">
        <div class="home__left home__slot"><MarketHomeCard /></div>
        <Announcements class="home__right" />
      </div>
    </template>

    <!-- 管理员 -->
    <template v-else-if="role === 'admin'">
      <div class="home__split">
        <MySystems class="home__left" :readonly="!aiAccess.studioEdit" :systems="systems" :generating="generating" :loading="systemsLoading" @launch="heroRef?.focus()" />
        <InsightEntry v-if="aiAccess.insight" class="home__right" :systems="insightSystems" :loading="insightLoading" />
      </div>
      <div class="home__split">
        <div class="home__left home__slot"><MarketHomeCard /></div>
        <Announcements class="home__right" />
      </div>
    </template>

    <!-- 员工 -->
    <template v-else>
      <div class="home__split">
        <MySystems class="home__left" readonly :systems="systems" :generating="null" :loading="systemsLoading" />
        <Announcements class="home__right" />
      </div>
      <InsightEntry v-if="showInsight" :systems="insightSystems" :loading="insightLoading" />
    </template>
  </div>
</template>

<style scoped lang="scss">
.home {
  display: flex;
  flex-direction: column;
  gap: 20px;
  padding-bottom: 20px;

  &__split {
    display: grid;
    grid-template-columns: minmax(0, 7fr) minmax(0, 5fr);
    gap: 20px;
    align-items: stretch;

    @media (max-width: 1100px) {
      grid-template-columns: 1fr;
    }
  }

  &__left,
  &__right {
    min-width: 0;
    height: 100%;
  }

  /* 自己取数的卡片（合作伙伴 / 推荐应用）不渲染时，格子收起，另一张卡占满整行 */
  &__slot:empty {
    display: none;
  }

  &__split:has(> .home__slot:empty) {
    grid-template-columns: 1fr;
  }

  &__slot > :deep(*) {
    height: 100%;
  }
}
</style>
