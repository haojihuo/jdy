import { computed } from 'vue';
import { useCountDown, useLoading } from '@sa/hooks';
import { REG_PHONE } from '@/constants/reg';
import { type AuthSmsScene, fetchAuthSendSms } from '@/service/api/auth';
import { $t } from '@/locales';

function extractApiErrorMessage(err: unknown): string {
  const e = err as {
    response?: { data?: { message?: string; errors?: Record<string, string[]> } };
    message?: string;
  };
  const data = e?.response?.data;
  if (data?.errors) {
    const first = Object.values(data.errors).flat()[0];
    if (first) return first;
  }
  if (data?.message) return data.message;
  return e?.message || '请求失败';
}

export function useCaptcha() {
  const { loading, startLoading, endLoading } = useLoading();
  const { count, start, stop, isCounting } = useCountDown(60);

  const label = computed(() => {
    let text = $t('page.login.codeLogin.getCode');

    const countingLabel = $t('page.login.codeLogin.reGetCode', { time: count.value });

    if (loading.value) {
      text = '';
    }

    if (isCounting.value) {
      text = countingLabel;
    }

    return text;
  });

  function isPhoneValid(phone: string) {
    if (phone.trim() === '') {
      window.$message?.warning?.($t('form.phone.required'));

      return false;
    }

    if (!REG_PHONE.test(phone)) {
      window.$message?.warning?.($t('form.phone.invalid'));

      return false;
    }

    return true;
  }

  async function getCaptcha(phone: string, scene: AuthSmsScene) {
    const valid = isPhoneValid(phone);

    if (!valid || loading.value || isCounting.value) {
      return;
    }

    startLoading();

    try {
      await fetchAuthSendSms({ mobile: phone, scene });
      window.$message?.success?.($t('page.login.codeLogin.sendCodeSuccess'));
      start();
    } catch (error) {
      window.$message?.error?.(extractApiErrorMessage(error));
    } finally {
      endLoading();
    }
  }

  return {
    label,
    start,
    stop,
    isCounting,
    loading,
    getCaptcha,
  };
}
