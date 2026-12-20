import { computed, reactive, ref } from 'vue';
import { useRoute } from 'vue-router';
import { defineStore } from 'pinia';
import { useLoading } from '@sa/hooks';
import { REG_PHONE } from '@/constants/reg';
import { fetchAuthLogin, fetchAuthLogout, fetchAuthMe } from '@/service/api/auth';
import type { CertificationStatus } from '@/service/api/company-cert';
import { fetchCompanyCertMe } from '@/service/api/company-cert';
import { fetchFormDesignerMaintainAccess } from '@/service/api/form-designer';
import { fetchWeixinAccess } from '@/service/api/weixin';
import { handleHttpUnauthorized, isSessionExpiredHttpError } from '@/service/request/shared';
import { useRouterPush } from '@/hooks/common/router';
import { installJdy2Axios401Guard } from '@/service/request/jdy2-axios-401'; // jdy2-audit: Z-109 import
import { normalizeDisplayName, resolveDisplayUserName } from '@/utils/display-user-name';
import { localStg } from '@/utils/storage';
import { SetupStoreId } from '@/enum';
import { $t } from '@/locales';
import { disposeMessageService, initMessageService } from '@/views/message-service/modules/mqtt';
import { mqttClient } from '@/views/message-service/modules/mqtt/mqtt-client';
import { useMessageStore } from '@/views/message-service/stores/message';
import { useRouteStore } from '../route';
import { useSubscriptionStore } from '../subscription';
import { useSystemConfigListStore } from '../system-config-list';
import { useTabStore } from '../tab';
import { clearAuthStorage, getToken } from './shared';
import { exitSupportView } from '@/components/support-view/support-runtime'; // jdy2-admin: Y3 auth import
import { isSupportMode } from '@/components/support-view/support-session';
import { exitDelegation } from '@/components/delegation/delegate-runtime'; // jdy2-partner-F: auth import
import { isDelegateMode } from '@/components/delegation/delegate-session';

function extractAuthErrorMessage(error: unknown): string {
  const err = error as {
    response?: { data?: { message?: string; errors?: Record<string, string[]> } };
    message?: string;
  };
  const data = err?.response?.data;
  if (data?.errors) {
    const first = Object.values(data.errors).flat()[0];
    if (first) return first;
  }
  if (data?.message) return data.message;
  return err?.message || '登录失败';
}

interface AuthLoginParams {
  userName: string;
  password: string;
  companyId: number;
  redirect?: boolean;
}

interface LoginByTokenContext {
  userName?: string;
  userId?: string;
  companyId?: number;
}

// jdy2-audit: Z-109 axios 401 —— 会话失效改由请求层发现（见 jdy2-axios-401.ts），不再靠每次切路由查 /auth/me
installJdy2Axios401Guard();

export const useAuthStore = defineStore(SetupStoreId.Auth, () => {
  const route = useRoute();
  const authStore = useAuthStore();
  const routeStore = useRouteStore();
  const tabStore = useTabStore();
  const subscriptionStore = useSubscriptionStore();
  const { toLogin, redirectFromLogin, routerPushByKey } = useRouterPush(false);
  const { loading: loginLoading, startLoading, endLoading } = useLoading();

  const token = ref(getToken());

  /** 头像下拉：企业认证菜单文案（未认证 / 审核中 / 企业信息） */
  const certificationStatus = ref<CertificationStatus | null>(null);

  /** 头像下拉：微信服务。edit 才显示；未查询完或无权限为 none / null。 */
  const wechatServiceAccess = ref<'edit' | 'none' | null>(null);
  const formDesignerMaintainAccess = ref<'edit' | 'none' | null>(null);

  const userInfo: Api.Auth.UserInfo = reactive({
    userId: '',
    userName: '',
    displayName: null,
    companyId: null,
    mobile: null,
    companyName: null,
    identity: null,
    isOwner: null,
    mustChangePassword: false,
  });

  /** Is login */
  const isLogin = computed(() => Boolean(token.value));

  /** Reset auth store */
  async function resetStore() {
    disposeMessageService();
    mqttClient.disconnect();
    // jdy2-audit: Z-109 reset —— 退出 / 掉线后下一次登录必须重新查身份、重建站内信会话
    jdy2ResetSessionMarks();
    useMessageStore().clearMessages();

    recordUserId();

    clearAuthStorage();

    authStore.$reset();

    // End session: do not carry previous page as login redirect (avoids landing on
    // platform-only routes after switching to a company account).
    if (!route.meta.constant) {
      await toLogin();
    }

    tabStore.resetTabs();
    useSystemConfigListStore().$reset();
    subscriptionStore.reset();
    routeStore.resetStore();
  }

  /** 调用后端登出并清本地会话 */
  async function logout() {
    // jdy2-admin: Y3 support logout —— 代查看标签页里「退出登录」= 结束代查看（只读 token 立即失效），不碰员工本人的登录
    if (isSupportMode()) {
      await exitSupportView(false);
      return;
    }
    // jdy2-partner-F: delegate logout —— 委托标签页里「退出登录」只退出委托（吊销委托 token、清 sessionStorage），不碰伙伴本人的登录
    if (isDelegateMode()) {
      await exitDelegation(false);
      return;
    }
    try {
      if (token.value || getToken()) {
        await fetchAuthLogout();
      }
    } catch {
      // 网络失败或 token 已失效时仍清本地
    }

    await resetStore();
  }

  /** Record the user ID of the previous login session Used to compare with the current user ID on next login */
  function recordUserId() {
    if (!userInfo.userId) {
      return;
    }

    localStg.set('lastLoginUserId', userInfo.userId);
  }

  /**
   * 登录成功后初始化业务路由并进入工作台；若须改密则跳转改密页。
   * 调用前应已 resetTabs，这里补上新会话的首页标签。
   */
  async function enterWorkbench(needRedirect = true) {
    if (!routeStore.isInitAuthRoute) {
      await routeStore.initAuthRoute();
    } else {
      await routeStore.refreshAuthoritativeMenu();
    }

    tabStore.initHomeTab();

    if (userInfo.mustChangePassword) {
      await routerPushByKey('user-center_change-password', { query: { forced: '1' } });
      return;
    }

    await redirectFromLogin(needRedirect);
  }

  function showLoginSuccessNotification() {
    window.$notification?.success({
      title: $t('page.login.common.loginSuccess'),
      message: $t('page.login.common.welcomeBack', {
        userName: resolveDisplayUserName(userInfo),
      }),
      duration: 4500,
    });
  }

  /**
   * 写入 Token、同步 /me 后进入工作台（选公司登录 / 建企登录共用）
   *
   * Always lands on the workbench (ignores `?redirect=`), so a previous platform
   * page cannot reopen under a company session.
   */
  async function loginByTokenAndEnter(
    loginToken: Api.Auth.LoginToken,
    context?: LoginByTokenContext,
    _options?: { redirect?: boolean },
  ): Promise<boolean> {
    const success = await loginByToken(loginToken, context);
    if (!success) return false;

    // 同账号换企业也要丢掉上一会话标签和上一企业的菜单授权。
    routeStore.invalidateMenuAuthorization();
    tabStore.resetTabs();

    await enterWorkbench(false);
    if (!userInfo.mustChangePassword) {
      showLoginSuccessNotification();
    }
    if (userInfo.userId.trim()) {
      jdy2InitMessageServiceOnce(userInfo.userId, userInfo.companyId); // jdy2-audit: Z-109 once
    }
    return true;
  }

  /**
   * 第二步：选定 company_id 后登录
   */
  async function login(params: AuthLoginParams): Promise<boolean> {
    const { userName, password, companyId, redirect = true } = params;
    startLoading();
    let success = false;
    try {
      const result = await fetchAuthLogin(userName, password, companyId);
      success = await loginByTokenAndEnter(
        { token: result.token, refreshToken: '' },
        {
          userName,
          userId: String(result.user_id),
          companyId: result.company_id,
        },
        { redirect },
      );

      if (success) {
        // notification handled in loginByTokenAndEnter
      }
    } catch (error) {
      window.$message?.error(extractAuthErrorMessage(error));
    } finally {
      endLoading();
    }
    return success;
  }

  async function loginByToken(loginToken: Api.Auth.LoginToken, context?: LoginByTokenContext) {
    const { userName, userId, companyId } = context ?? {};
    localStg.set('token', loginToken.token);
    if (loginToken.refreshToken) {
      localStg.set('refreshToken', loginToken.refreshToken);
    } else {
      localStg.remove('refreshToken');
    }
    if (companyId !== undefined && companyId !== null) {
      localStg.set('companyId', companyId);
    }

    token.value = loginToken.token;
    Object.assign(userInfo, {
      userId: userId || '',
      userName: userName?.trim() || '',
      displayName: null,
      companyId: companyId ?? null,
    });

    return getUserInfo();
  }

  function applyMeToUserInfo(me: Awaited<ReturnType<typeof fetchAuthMe>>) {
    const syncedCompanyId = me.company_id ?? localStg.get('companyId') ?? null;

    Object.assign(userInfo, {
      userId: String(me.user_id),
      userName: me.username?.trim() || userInfo.userName,
      displayName: normalizeDisplayName(me.display_name),
      companyId: syncedCompanyId,
      mobile: me.mobile ?? null,
      companyName: me.company_name ?? null,
      identity: me.identity ?? null,
      isOwner: me.is_owner ?? null,
      mustChangePassword: Boolean(me.must_change_password),
    });

    if (me.company_id !== null && me.company_id !== undefined) {
      localStg.set('companyId', me.company_id);
    }
  }

  function applyLocalUserInfoFallback() {
    const storedCompanyId = localStg.get('companyId');
    Object.assign(userInfo, {
      userId: userInfo.userId || localStg.get('lastLoginUserId') || '',
      userName: userInfo.userName,
      companyId: storedCompanyId ?? null,
    });
  }

  /** 修改密码等场景预填手机号：优先 mobile，否则回退登录账号（若为手机号格式） */
  function resolveAccountMobile(): string {
    if (userInfo.mobile) return userInfo.mobile;
    const name = userInfo.userName?.trim() || '';
    return REG_PHONE.test(name) ? name : '';
  }

  async function getUserInfo() {
    if (!token.value) return false;

    try {
      const me = await fetchAuthMe();
      applyMeToUserInfo(me);
      return true;
    } catch (error) {
      if (isSessionExpiredHttpError(error)) {
        await handleHttpUnauthorized(error);
        return false;
      }

      applyLocalUserInfoFallback();
      return true;
    }
  }

  /** 企业主数据名称变更后，同步顶栏会话展示（避免仅刷新认证页、不刷新 /auth/me） */
  async function refreshSessionIfCompanyNameChanged(nextCompanyName: string | null | undefined) {
    const normalizedNext = nextCompanyName?.trim() || '';
    const normalizedCurrent = userInfo.companyName?.trim() || '';
    if (normalizedNext !== '' && normalizedNext !== normalizedCurrent) {
      await getUserInfo();
    }
  }

  /** 已有 /company-cert/me 响应时同步菜单状态与顶栏企业名，避免重复请求 */
  async function syncCompanyCertSessionFromMe(me: {
    certification_status: CertificationStatus;
    company_name: string;
  }) {
    certificationStatus.value = me.certification_status;
    await refreshSessionIfCompanyNameChanged(me.company_name);
  }

  /** 查询当前用户能否维护表单设计器。失败时按无权限处理。 */
  async function refreshFormDesignerMaintainAccess(): Promise<'edit' | 'none' | null> {
    if (!token.value) {
      formDesignerMaintainAccess.value = null;
      return null;
    }

    try {
      const result = await fetchFormDesignerMaintainAccess();
      formDesignerMaintainAccess.value = result.access === 'edit' ? 'edit' : 'none';
      return formDesignerMaintainAccess.value;
    } catch {
      formDesignerMaintainAccess.value = 'none';
      return 'none';
    }
  }

  /** 查询当前用户能否使用微信服务。失败时按无权限处理，下拉不显示。 */
  async function refreshWechatServiceAccess(): Promise<'edit' | 'none' | null> {
    if (!token.value) {
      wechatServiceAccess.value = null;
      return null;
    }

    try {
      const result = await fetchWeixinAccess();
      wechatServiceAccess.value = result.access === 'edit' ? 'edit' : 'none';
      return wechatServiceAccess.value;
    } catch {
      wechatServiceAccess.value = 'none';
      return 'none';
    }
  }

  /** 拉取企业认证状态，并必要时刷新顶栏企业名 */
  async function refreshCompanyCertMenu() {
    if (!token.value) {
      certificationStatus.value = null;
      return null;
    }

    try {
      const me = await fetchCompanyCertMe();
      certificationStatus.value = me.certification_status;
      await refreshSessionIfCompanyNameChanged(me.company_name);
      return me;
    } catch {
      certificationStatus.value = null;
      return null;
    }
  }

  // jdy2-audit: Z-109 raw —— 上游原来的 initUserInfo，现在只由下面带节流的 initUserInfo 调用
  async function jdy2InitUserInfoRaw() {
    const hasToken = getToken();

    if (hasToken) {
      token.value = hasToken;
      const success = await getUserInfo();
      if (success && userInfo.userId.trim()) {
        jdy2InitMessageServiceOnce(userInfo.userId, userInfo.companyId); // jdy2-audit: Z-109 once
      }
      if (success && userInfo.companyId) {
        await subscriptionStore.refresh();
      }
    }
  }

  // jdy2-audit: Z-109 throttle
  // 路由守卫每次切页都会调 initUserInfo()。身份、订阅在几分钟内不会变，没必要每点一次菜单就问一遍后端。
  // 判据是「token 没变 + 已经有 userId + 距上次成功不到 5 分钟」：
  //   - 首次进入：还没有记录，会查；
  //   - 切企业 / 重新登录：token 变了，会查；
  //   - 超过 5 分钟：会查（成员被改名、被要求改密等变化最迟 5 分钟后生效）；
  //   - token 失效：由请求层的 401 处理负责跳登录，不靠这里。
  const JDY2_ME_TTL_MS = 5 * 60 * 1000;
  let jdy2MeAt = 0;
  let jdy2MeToken = '';
  let jdy2MeInflight: Promise<void> | null = null;
  let jdy2MessageSessionKey = '';

  function jdy2ResetSessionMarks() {
    jdy2MeAt = 0;
    jdy2MeToken = '';
    jdy2MessageSessionKey = '';
  }

  /** 站内信会话只在「用户 + 企业」变了才重建；重建会丢弃在途刷新并重打一次角标 */
  function jdy2InitMessageServiceOnce(userId: string, companyId?: string | number | null) {
    const key = `${userId}|${companyId ?? ''}`;
    if (key === jdy2MessageSessionKey) return;
    jdy2MessageSessionKey = key;
    initMessageService(userId, companyId);
  }

  async function initUserInfo() {
    const current = getToken();
    if (!current) return;
    const fresh =
      jdy2MeToken === current &&
      userInfo.userId.trim() !== '' &&
      Date.now() - jdy2MeAt < JDY2_ME_TTL_MS;
    if (fresh) {
      if (token.value !== current) token.value = current;
      return;
    }
    if (!jdy2MeInflight) {
      jdy2MeInflight = jdy2InitUserInfoRaw()
        .then(() => {
          // 只有确实拿到了身份、且期间没有换 token（没被登出 / 没切企业）才记为「刚查过」
          if (getToken() === current && userInfo.userId.trim() !== '') {
            jdy2MeAt = Date.now();
            jdy2MeToken = current;
          }
        })
        .finally(() => {
          jdy2MeInflight = null;
        });
    }
    await jdy2MeInflight;
  }

  return {
    token,
    certificationStatus,
    wechatServiceAccess,
    formDesignerMaintainAccess,
    userInfo,
    isLogin,
    loginLoading,
    resetStore,
    logout,
    login,
    loginByToken,
    loginByTokenAndEnter,
    getUserInfo,
    refreshSessionIfCompanyNameChanged,
    syncCompanyCertSessionFromMe,
    refreshCompanyCertMenu,
    refreshWechatServiceAccess,
    refreshFormDesignerMaintainAccess,
    resolveAccountMobile,
    initUserInfo,
  };
});
