import { computed, onMounted, reactive, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { ElMessage, ElMessageBox } from 'element-plus';
import { bindWechatByOAuthCode, fetchAuthMe, unbindWechat } from '@/service/api/auth';
import { fetchOssFileAccessUrl } from '@/service/api/oss';
import { fetchWeixinMemberBindStatus, unbindWeixinMemberBind } from '@/service/api/weixin';
import { resolveDisplayUserName } from '@/utils/display-user-name';
import { clearWechatBindCallbackQuery, consumeWechatBindCallback } from '@/utils/wechat-oauth';

function extractApiErrorMessage(error: unknown, fallback: string): string {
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
  return err?.message || fallback;
}

export function usePersonalProfile(defaultAvatar: string) {
  const route = useRoute();
  const router = useRouter();
  const loading = ref(false);
  const bindingWechat = ref(false);
  const unbindingWechat = ref(false);
  const wechatBindDialogVisible = ref(false);
  const weixinOaBindDialogVisible = ref(false);
  const unbindingWeixinOa = ref(false);

  const userInfo = reactive({
    name: '',
    role: '企业成员',
    phone: '',
    organization: '',
    accountStatus: '正常',
    wechatBound: false,
    weixinOaBound: false,
    weixinOaMemberName: '',
    avatar: defaultAvatar,
  });

  const maskedPhone = computed(() => {
    const phone = userInfo.phone;
    if (phone.length < 7) return phone;
    return `${phone.slice(0, 3)}****${phone.slice(-4)}`;
  });

  const isAccountActive = computed(() => userInfo.accountStatus === '正常');

  async function loadProfile() {
    loading.value = true;
    try {
      const me = await fetchAuthMe();
      userInfo.name = resolveDisplayUserName({
        displayName: me.display_name,
        userName: me.username,
        mobile: me.mobile,
      });
      userInfo.role = me.identity || '企业成员';
      userInfo.phone = me.mobile || '';
      userInfo.organization = me.company_name || '—';
      userInfo.wechatBound = Boolean(me.wechat_bound);

      if (me.avatar_file_id) {
        try {
          userInfo.avatar = await fetchOssFileAccessUrl(me.avatar_file_id);
        } catch {
          userInfo.avatar = defaultAvatar;
        }
      } else {
        userInfo.avatar = defaultAvatar;
      }

      try {
        const oa = await fetchWeixinMemberBindStatus();
        userInfo.weixinOaBound = Boolean(oa.bound);
        userInfo.weixinOaMemberName = oa.member_name || '';
      } catch {
        userInfo.weixinOaBound = false;
        userInfo.weixinOaMemberName = '';
      }
    } catch (error) {
      const message = error instanceof Error ? error.message : '加载个人信息失败';
      ElMessage.error(message);
    } finally {
      loading.value = false;
    }
  }

  function handleBindWeixinOa() {
    if (userInfo.weixinOaBound) return;
    weixinOaBindDialogVisible.value = true;
  }

  async function handleUnbindWeixinOa() {
    if (!userInfo.weixinOaBound) return;

    try {
      await ElMessageBox.confirm(
        '解绑后，接收/推送消息将不再显示你的企业姓名（不影响扫码登录绑定）。确定解绑吗？',
        '解绑企业服务号',
        {
          confirmButtonText: '确定解绑',
          cancelButtonText: '取消',
          type: 'warning',
        },
      );
    } catch {
      return;
    }

    unbindingWeixinOa.value = true;
    try {
      await unbindWeixinMemberBind();
      ElMessage.success('企业服务号已解绑');
      await loadProfile();
    } catch (error) {
      ElMessage.error(extractApiErrorMessage(error, '解绑企业服务号失败'));
    } finally {
      unbindingWeixinOa.value = false;
    }
  }

  async function completeWeixinOaBind() {
    weixinOaBindDialogVisible.value = false;
    await loadProfile();
  }

  function handleBindWechat() {
    if (userInfo.wechatBound) {
      return;
    }

    wechatBindDialogVisible.value = true;
  }

  async function handleUnbindWechat() {
    if (!userInfo.wechatBound) {
      return;
    }

    try {
      await ElMessageBox.confirm(
        '解绑后将无法使用微信扫码登录，确定要解绑当前微信吗？',
        '解绑微信',
        {
          confirmButtonText: '确定解绑',
          cancelButtonText: '取消',
          type: 'warning',
        },
      );
    } catch {
      return;
    }

    unbindingWechat.value = true;
    try {
      await unbindWechat();
      ElMessage.success('微信解绑成功');
      await loadProfile();
    } catch (error) {
      ElMessage.error(extractApiErrorMessage(error, '微信解绑失败'));
    } finally {
      unbindingWechat.value = false;
    }
  }

  async function completeWechatBind(
    code: string,
    channel: 'oa' | 'open_platform' = 'open_platform',
  ) {
    bindingWechat.value = true;
    try {
      await bindWechatByOAuthCode(code, channel);
      ElMessage.success('微信绑定成功');
      wechatBindDialogVisible.value = false;
      await loadProfile();
    } catch (error) {
      ElMessage.error(extractApiErrorMessage(error, '微信绑定失败'));
    } finally {
      bindingWechat.value = false;
    }
  }

  async function handleWechatOAuthCallback() {
    let payload: { code: string } | null = null;
    try {
      payload = consumeWechatBindCallback(new URLSearchParams(window.location.search));
    } catch (error) {
      clearWechatBindCallbackQuery(router);
      const message = error instanceof Error ? error.message : '微信授权失败';
      ElMessage.error(message);
      return;
    }

    if (!payload) {
      return;
    }

    await completeWechatBind(payload.code, 'open_platform');
    clearWechatBindCallbackQuery(router);
  }

  onMounted(async () => {
    await loadProfile();
    if (route.query.code && route.query.state) {
      await handleWechatOAuthCallback();
    }
  });

  return {
    loading,
    bindingWechat,
    unbindingWechat,
    wechatBindDialogVisible,
    weixinOaBindDialogVisible,
    unbindingWeixinOa,
    userInfo,
    maskedPhone,
    isAccountActive,
    loadProfile,
    handleBindWechat,
    handleUnbindWechat,
    completeWechatBind,
    handleBindWeixinOa,
    handleUnbindWeixinOa,
    completeWeixinOaBind,
  };
}
