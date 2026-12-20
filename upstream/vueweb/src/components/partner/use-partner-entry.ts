import { computed, ref } from 'vue';
import { fetchPartnerMe } from '@/service/api/partner-core';
import { useAuthStore } from '@/store/modules/auth';
import { useSubscriptionStore } from '@/store/modules/subscription';
import { LIVE_STATUSES, OPEN_STATUSES } from './partner-dict';

/**
 * 入口状态（首页卡片、头像下拉共用；12 §1、P6 B.2.1）：
 *   - 已是伙伴（有未终结身份）            → 「伙伴状态」卡片 / 「合作伙伴中心」
 *   - 不是伙伴、企业超管、非平台企业       → 「成为合作伙伴」卡片 / 下拉项
 *   - 其他（普通成员、平台企业、读取失败） → 不显示
 * /partner/me 60 秒内复用一次结果（同一页面多个入口不重复请求）；切企业 / 重新登录后按 token + companyId 失效。
 */

const me = ref<Api.PartnerCore.Me | null>(null);
const loading = ref(false);
const failed = ref(false);
let inflight: Promise<void> | null = null;
let stamp = '';
let loadedAt = 0;

function sessionStamp(): string {
  const auth = useAuthStore();
  return `${auth.token ?? ''}:${auth.userInfo.companyId ?? ''}`;
}

export function loadPartnerEntry(force = false): Promise<void> {
  const s = sessionStamp();
  if (!force && s === stamp && Date.now() - loadedAt < 60_000 && me.value) return Promise.resolve();
  if (!force && inflight && s === stamp) return inflight;
  stamp = s;
  loading.value = true;
  inflight = fetchPartnerMe()
    .then((r) => {
      if (stamp !== s) return;
      me.value = r;
      failed.value = false;
      loadedAt = Date.now();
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

  return {
    me,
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
