<script setup lang="ts">
import { computed, watch } from 'vue';
import type { VNode } from 'vue';
import { storeToRefs } from 'pinia';
import type { RouteKey } from '@elegant-router/types';
import { useAuthStore } from '@/store/modules/auth';
import { openPartnerCenter, openPendingApplication, openRejectedApplication, usePartnerEntry } from '@/components/partner/use-partner-entry'; // jdy2-partner: J avatar import
import { useSubscriptionStore } from '@/store/modules/subscription'; // jdy2-billing: E avatar import
import { useRouterPush } from '@/hooks/common/router';
import { useSvgIcon } from '@/hooks/common/icon';
import { resolveDisplayUserName } from '@/utils/display-user-name';
import { $t } from '@/locales';
import { isSupportMode } from '@/components/support-view/support-session'; // jdy2-admin: Y3 avatar import
import { exitSupportView } from '@/components/support-view/support-runtime';
import { isDelegateMode } from '@/components/delegation/delegate-session'; // jdy2-partner-F: avatar import
import { exitDelegation } from '@/components/delegation/delegate-runtime';

defineOptions({ name: 'UserAvatar' });

const authStore = useAuthStore();
const displayUserName = computed(() => resolveDisplayUserName(authStore.userInfo));
const { certificationStatus, wechatServiceAccess } = storeToRefs(authStore);
const { routerPushByKey, toLogin } = useRouterPush();
const { SvgIconVNode } = useSvgIcon();

// jdy2-partner: J avatar state —— 入口状态读 /api/v1/partner/me（60 秒缓存，和首页卡片共用一次请求）；
// partner-service 不可用时两项都不出（fail closed）
const partnerEntry = usePartnerEntry();
watch(
  () => [authStore.isLogin, authStore.userInfo.companyId],
  () => {
    if (authStore.isLogin) partnerEntry.load();
  },
  { immediate: true },
);

watch(
  () => authStore.isLogin,
  (loggedIn) => {
    if (loggedIn) {
      authStore.refreshCompanyCertMenu();
      authStore.refreshWechatServiceAccess();
    } else {
      certificationStatus.value = null;
      wechatServiceAccess.value = null;
    }
  },
  { immediate: true },
);

function loginOrRegister() {
  toLogin();
}

type DropdownKey = RouteKey | 'logout' | 'partner-pending' | 'partner-rejected';

type DropdownOption = {
  key: DropdownKey;
  label: string;
  /** 第二行小字 */
  hint?: string;
  icon?: () => VNode;
  divided?: boolean;
};

const options = computed(() => {
  // jdy2-admin: Y3 avatar options —— 代查看只留「结束代查看」
  if (isSupportMode()) {
    return [{ label: '结束代查看', key: 'logout', icon: SvgIconVNode({ localIcon: 'user-logout', fontSize: 18 }) }] as DropdownOption[];
  }
  // jdy2-partner-F: avatar options —— 委托模式只留「退出委托」：个人中心、企业认证、费用中心、改密、伙伴中心都属于伙伴本人
  if (isDelegateMode()) {
    return [{ label: '退出委托', key: 'logout', icon: SvgIconVNode({ localIcon: 'user-logout', fontSize: 18 }) }] as DropdownOption[];
  }
  const opts: DropdownOption[] = [
    // 管理后台入口暂时隐藏，保留配置供后续恢复。
    // {
    //   label: $t('common.adminBackend'),
    //   key: 'user-center_admin-backend',
    //   icon: SvgIconVNode({ localIcon: 'user-admin-backend', fontSize: 18 }),
    // },
    {
      label: $t('common.userCenter'),
      key: 'user-center_personal-center',
      icon: SvgIconVNode({ localIcon: 'user-center', fontSize: 18 }),
    },
    {
      label: $t('common.enterpriseCert'),
      key: 'user-center_enterprise-cert',
      icon: SvgIconVNode({ localIcon: 'user-enterprise-cert', fontSize: 18 }),
    },
  ];

  if (wechatServiceAccess.value === 'edit') {
    opts.push({
      label: $t('common.wechatService'),
      key: 'user-center_wechat-service',
      icon: SvgIconVNode({ localIcon: 'wechat', fontSize: 18 }),
    });
  }

  // jdy2-billing: E avatar entry —— 契约 D7：右上角头像下拉加「费用中心」；平台企业不计费，不出这一项
  if (!useSubscriptionStore().snapshot.is_platform) {
    opts.push({
      label: '费用中心',
      key: 'plan-center',
      icon: SvgIconVNode({ localIcon: 'menu-package-config', fontSize: 18 }),
    });
  }

  // jdy2-partner: J avatar entry —— 12 §1、P6 B.2.1：伙伴 → 合作伙伴中心；超管且还不是伙伴（非平台企业）→ 成为合作伙伴
  // 申请 / 入驻办理中先给「继续入驻申请」：这时去伙伴中心办不了事，菜单没跟上还会 403
  if (partnerEntry.pendingEntry.value) {
    opts.push({
      label: partnerEntry.pendingEntry.value.label,
      key: 'partner-pending',
      icon: SvgIconVNode({ localIcon: 'menu-product-listing', fontSize: 18 }),
    });
  } else if (partnerEntry.canEnterCenter.value) {
    opts.push({
      label: '合作伙伴中心',
      key: 'partner-center_overview' as DropdownKey,
      icon: SvgIconVNode({ localIcon: 'menu-product-listing', fontSize: 18 }),
    });
  } else if (partnerEntry.rejectionEntry.value?.cooling) {
    // 被驳回后还不能申请：提前说清日期和原因，不要点进去才报错
    const r = partnerEntry.rejectionEntry.value;
    opts.push({
      label: `入驻未通过，${r.until}以后可再申请`,
      hint: `原因：${r.reason}`,
      key: 'partner-rejected',
      icon: SvgIconVNode({ localIcon: 'menu-product-listing', fontSize: 18 }),
    });
  } else if (partnerEntry.canApply.value) {
    opts.push({
      label: '成为合作伙伴',
      key: 'partner-join' as DropdownKey,
      icon: SvgIconVNode({ localIcon: 'menu-product-listing', fontSize: 18 }),
    });
  }

  // jdy2-admin: X2 avatar entry —— A3 §2.6：个人中心「我的登录记录」（所有成员；网关只查本人）
  opts.push({
    label: '我的登录记录',
    key: 'user-center_my-login',
    icon: SvgIconVNode({ localIcon: 'user-center', fontSize: 18 }),
  });

  opts.push(
    {
      label: $t('common.changePassword'),
      key: 'user-center_change-password',
      icon: SvgIconVNode({ localIcon: 'user-change-password', fontSize: 18 }),
    },
    {
      label: $t('common.logout'),
      key: 'logout',
      icon: SvgIconVNode({ localIcon: 'user-logout', fontSize: 18 }),
      divided: true,
    },
  );

  return opts;
});

function logout() {
  // jdy2-admin: Y3 avatar logout
  if (isSupportMode()) {
    exitSupportView();
    return;
  }
  // jdy2-partner-F: avatar logout —— 委托模式用「退出委托」确认框（文案不同），不弹「确认退出登录」
  if (isDelegateMode()) {
    exitDelegation();
    return;
  }
  window.$messageBox
    ?.confirm($t('common.logoutConfirm'), $t('common.tip'), {
      confirmButtonText: $t('common.confirm'),
      cancelButtonText: $t('common.cancel'),
      type: 'warning',
    })
    .then(() => {
      authStore.logout().catch(() => undefined);
    });
}

function handleDropdown(key: DropdownKey) {
  if (key === 'logout') {
    logout();
    return;
  }
  // jdy2-partner: J avatar go
  if (key === 'partner-pending') {
    openPendingApplication(partnerEntry.pendingEntry.value);
    return;
  }
  if (key === 'partner-rejected') {
    openRejectedApplication(partnerEntry.rejectionEntry.value?.no ?? '');
    return;
  }
  if (key === ('partner-center_overview' as DropdownKey)) {
    openPartnerCenter();
    return;
  }

  routerPushByKey(key);
}
</script>

<template>
  <ElButton v-if="!authStore.isLogin" text @click="loginOrRegister">
    {{ $t('page.login.common.loginOrRegister') }}
  </ElButton>

  <ElDropdown class="px-14px" trigger="click" @command="handleDropdown">
    <template #dropdown>
      <ElDropdownMenu>
        <ElDropdownItem
          v-for="{ key, label, hint, icon, divided } in options"
          :key="key"
          class="mx-4px my-1px rounded-6px"
          :icon="icon"
          :command="key"
          :divided="divided"
        >
          <span v-if="hint" class="max-w-260px flex flex-col leading-20px">
            <span class="whitespace-normal">{{ label }}</span>
            <span class="truncate text-12px opacity-70" :title="hint">{{ hint }}</span>
          </span>
          <template v-else>{{ label }}</template>
        </ElDropdownItem>
      </ElDropdownMenu>
    </template>
    <div class="flex items-center">
      <SvgIcon local-icon="user-center" class="mr-5px text-icon-large" />
      <span class="text-16px font-medium">{{ displayUserName }}</span>
    </div>
  </ElDropdown>
</template>
