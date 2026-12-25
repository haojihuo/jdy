import { computed, ref } from 'vue';
import { ElMessage } from 'element-plus';
import { router } from '@/router';
import { fetchPartnerMe } from '@/service/api/partner-core';
import { useAuthStore } from '@/store/modules/auth';
import { useSubscriptionStore } from '@/store/modules/subscription';
import { isDelegateMode } from '@/components/delegation/delegate-session';
import { isSupportMode } from '@/components/support-view/support-session';
import { LIVE_STATUSES, OPEN_STATUSES } from './partner-dict';
import { type PartnerPendingEntry, membershipSignature, pendingEntryOf, rejectionEntryOf } from './partner-pending';
import { partnerMenuReady, syncPartnerMenu } from './partner-menu-sync';

/**
 * 入口状态（首页卡片、头像下拉共用；12 §1、P6 B.2.1）：
 *   - 申请 / 入驻办理中（还没有生效身份） → 「继续入驻申请」/「查看入驻进度」，直接到那张申请（不进伙伴中心）
 *   - 被驳回、还没到能再申请的时间        → 「入驻未通过，×月×日以后可再申请」，点了看原因
 *   - 已是伙伴（有未终结身份）            → 「伙伴状态」卡片 / 「合作伙伴中心」
 *   - 不是伙伴、企业超管、非平台企业       → 「成为合作伙伴」卡片 / 下拉项
 *   - 其他（普通成员、平台企业、读取失败） → 不显示
 * 伙伴中心各页按网关下发的菜单放行，而菜单只在登录时拉一次：身份一变（或菜单对不上）这里就补拉一次菜单，
 * 否则入口显示了、点进去却是 403。
 * /partner/me 60 秒内复用一次结果（同一页面多个入口不重复请求）；切企业 / 重新登录后按 token + companyId 失效。
 */

const me = ref<Api.PartnerCore.Me | null>(null);
const loading = ref(false);
const failed = ref(false);
let inflight: Promise<void> | null = null;
let stamp = '';
let loadedAt = 0;
/** 上一次看到的身份状态；undefined = 这次会话还没读过 */
let lastSignature: string | undefined;
let lastMenuSyncAt = 0;
/** 菜单一直对不上（例如网关没拿到伙伴服务）时，最多这么久补拉一次，不要每次进首页都拉 */
const MENU_RETRY_MS = 20_000;

function sessionStamp(): string {
  const auth = useAuthStore();
  return `${auth.token ?? ''}:${auth.userInfo.companyId ?? ''}`;
}

export function loadPartnerEntry(force = false): Promise<void> {
  const s = sessionStamp();
  if (!force && s === stamp && Date.now() - loadedAt < 60_000 && me.value) return Promise.resolve();
  if (!force && inflight && s === stamp) return inflight;
  if (stamp !== s) {
    lastSignature = undefined;
    lastMenuSyncAt = 0;
  }
  stamp = s;
  loading.value = true;
  inflight = fetchPartnerMe()
    .then((r) => {
      if (stamp !== s) return;
      me.value = r;
      failed.value = false;
      loadedAt = Date.now();
      void keepMenuInStep(r);
    })
    .catch(() => {
      if (stamp !== s) return;
      // partner-service 没部署 / 不可用：入口全部不显示（fail closed），不打扰用户
      me.value = null;
      failed.value = true;
    })
    .finally(() => {
      if (stamp === s) {
        loading.value = false;
        inflight = null;
      }
    });
  return inflight;
}

/** 能不能进合作伙伴中心，按后端给的团队角色算（超管会带 SUPER_ADMIN），与菜单的下发条件一致 */
function centerExpected(r: Api.PartnerCore.Me): boolean {
  return (r.staff_roles?.length ?? 0) > 0 && r.memberships.some((m) => OPEN_STATUSES.includes(m.status));
}

/** 身份状态变了，或菜单和身份对不上 → 补拉一次菜单。代查看 / 委托会话的菜单是另裁的，不碰 */
async function keepMenuInStep(r: Api.PartnerCore.Me): Promise<void> {
  if (isDelegateMode() || isSupportMode()) return;
  const signature = membershipSignature(r);
  const changed = lastSignature !== undefined && lastSignature !== signature;
  lastSignature = signature;
  const mismatch = centerExpected(r) !== partnerMenuReady();
  if (!changed && (!mismatch || Date.now() - lastMenuSyncAt < MENU_RETRY_MS)) return;
  lastMenuSyncAt = Date.now();
  await syncPartnerMenu();
}

/** 发起申请、提交、撤回之后调：重读伙伴状态；身份有变化时菜单会跟着补拉 */
export function syncPartnerEntry(): Promise<void> {
  return loadPartnerEntry(true);
}

/** 去伙伴中心之前调：菜单还没跟上就先补拉；仍没有时说明原因并返回 false，不把人送到 403 页 */
export async function ensurePartnerMenu(): Promise<boolean> {
  if (partnerMenuReady()) return true;
  lastMenuSyncAt = Date.now();
  await syncPartnerMenu();
  if (partnerMenuReady()) return true;
  ElMessage.warning('合作伙伴中心的菜单正在更新，请一分钟后再试');
  return false;
}

export async function openPartnerCenter(): Promise<void> {
  if (!(await ensurePartnerMenu())) return;
  await router.push({ name: 'partner-center_overview' as never }).catch(() => undefined);
}

/** 回到办理中的那张申请；没有申请号（流程还没生成）就到「我的申请」。申请页不看菜单，任何时候都能打开 */
export async function openPendingApplication(entry: PartnerPendingEntry | null): Promise<void> {
  const query = entry?.no ? { no: entry.no } : { tab: 'mine' };
  await router.push({ name: 'partner-join' as never, query }).catch(() => undefined);
}

/** 打开被驳回的那张申请，看原因 */
export async function openRejectedApplication(no: string): Promise<void> {
  await router.push({ name: 'partner-join' as never, query: { no } }).catch(() => undefined);
}

export function usePartnerEntry() {
  const auth = useAuthStore();
  const subscription = useSubscriptionStore();

  const isSuperAdmin = computed(
    () => auth.userInfo.identity === 'super_admin' || auth.userInfo.isOwner === true,
  );
  const isPlatform = computed(() => Boolean(subscription.snapshot.is_platform) || Boolean(me.value?.is_platform));
  const openMemberships = computed(() => (me.value?.memberships ?? []).filter((m) => OPEN_STATUSES.includes(m.status)));
  const liveMemberships = computed(() => openMemberships.value.filter((m) => LIVE_STATUSES.includes(m.status)));
  const isPartner = computed(() => openMemberships.value.length > 0);
  const expelled = computed(() =>
    Boolean(me.value?.subject?.status === 'BLACKLISTED') ||
    (me.value?.memberships ?? []).some((m) => m.flags.includes('EXPELLED')),
  );
  /** 能不能看到「成为合作伙伴」：服务端 can_apply 优先，没给就按「超管 + 非平台 + 未清退」 */
  const canApply = computed(() => {
    if (!me.value || isPartner.value || isPlatform.value || expelled.value) return false;
    if (typeof me.value.can_apply === 'boolean') return me.value.can_apply;
    return isSuperAdmin.value;
  });
  /** 能不能进合作伙伴中心：是伙伴，且是超管或在伙伴团队里 */
  const canEnterCenter = computed(
    () => isPartner.value && (isSuperAdmin.value || (me.value?.staff_roles?.length ?? 0) > 0),
  );

  /** 申请 / 入驻办理中的入口；不在办理中，或这个人看不了申请，为 null */
  const pendingEntry = computed(() => pendingEntryOf(me.value));
  /** 上次入驻申请被驳回：原因、何时可再申请 */
  const rejectionEntry = computed(() => rejectionEntryOf(me.value));

  return {
    me,
    pendingEntry,
    rejectionEntry,
    loading,
    failed,
    isPartner,
    isPlatform,
    isSuperAdmin,
    canApply,
    canEnterCenter,
    openMemberships,
    liveMemberships,
    reload: () => loadPartnerEntry(true),
    load: loadPartnerEntry,
  };
}
