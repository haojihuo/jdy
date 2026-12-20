/**
 * jdy2 overlay 新增文件（SL 包）：与上游 useCaptcha 同形状（label / isCounting / loading / getCaptcha / stop），
 * 但走 /api/v1/auth/sms/code（scene = login | reset_password）。找回密码面板 reset-pwd.vue 由 27-sms-auth.mjs 换成用它。
 * 冷却按服务器回的 resend_in；被频控时按 retry_after 倒计时。
 */
import { computed } from 'vue';
import { useCountDown, useLoading } from '@sa/hooks';
import { REG_PHONE } from '@/constants/reg';
import {
  type Jdy2SmsScene,
  fetchJdy2SmsCode,
  jdy2SmsErrorCode,
  jdy2SmsErrorMessage,
} from '@/service/api/jdy2-sms-auth';

export function useJdy2SmsCaptcha() {
  const { loading, startLoading, endLoading } = useLoading();
  const { count, start, stop, isCounting } = useCountDown(60);

  const label = computed(() => {
    if (isCounting.value) return `${count.value} 秒后重新获取`;
    if (loading.value) return '';
    return '获取验证码';
  });

  function isPhoneValid(phone: string) {
    if (phone.trim() === '') {
      window.$message?.warning?.('请输入手机号');
      return false;
    }
    if (!REG_PHONE.test(phone.trim())) {
      window.$message?.warning?.('手机号格式不正确');
      return false;
    }
    return true;
  }

  async function getCaptcha(phone: string, scene: Jdy2SmsScene) {
    if (!isPhoneValid(phone) || loading.value || isCounting.value) return;
    startLoading();
    try {
      const res = await fetchJdy2SmsCode(phone, scene);
      window.$message?.success?.(res?.message || '如该手机号已注册，将收到短信验证码');
      start(res?.resend_in && res.resend_in > 0 ? res.resend_in : 60);
    } catch (error) {
      window.$message?.error?.(jdy2SmsErrorMessage(error, '验证码发送失败'));
      const retry = Number(
        (error as { response?: { data?: { retry_after?: number } } })?.response?.data?.retry_after || 0,
      );
      if (jdy2SmsErrorCode(error) === 'SMS_TOO_FREQUENT' && retry > 0 && retry <= 300) {
        start(retry);
      }
    } finally {
      endLoading();
    }
  }

  return { label, start, stop, isCounting, loading, getCaptcha };
}
