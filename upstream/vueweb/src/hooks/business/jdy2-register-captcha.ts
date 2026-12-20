/**
 * jdy2 overlay 新增文件（PR2 包）：注册面板的验证码按钮，与上游 useCaptcha 同形状（label / isCounting / loading / getCaptcha / stop），
 * 但走 /api/v1/auth/sms/code（scene=register，带推广票据）。register.vue 由 83-referral-capture-fe.mjs 换成用它。
 * getCaptcha 的第二个参数只为和上游调用写法兼容，忽略。
 */
import { computed } from 'vue';
import { useCountDown, useLoading } from '@sa/hooks';
import { REG_PHONE } from '@/constants/reg';
import { fetchJdy2RegisterCode } from '@/service/api/jdy2-register';
import { jdy2SmsErrorCode, jdy2SmsErrorMessage } from '@/service/api/jdy2-sms-auth';

export function useJdy2RegisterCaptcha() {
  const { loading, startLoading, endLoading } = useLoading();
  const { count, start, stop, isCounting } = useCountDown(60);

  const label = computed(() => {
    if (isCounting.value) return `${count.value} 秒后重新获取`;
    if (loading.value) return '';
    return '获取验证码';
  });

  async function getCaptcha(phone: string, _scene?: string) {
    if (phone.trim() === '') {
      window.$message?.warning?.('请输入手机号');
      return;
    }
    if (!REG_PHONE.test(phone.trim())) {
      window.$message?.warning?.('手机号格式不正确');
      return;
    }
    if (loading.value || isCounting.value) return;
    startLoading();
    try {
      const res = await fetchJdy2RegisterCode(phone);
      window.$message?.success?.(res?.message || '验证码已发送');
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
