import { computed, onMounted, ref, watch } from 'vue';
import { useRouter } from 'vue-router';
import { ElMessage } from 'element-plus';
import type { FormRules } from 'element-plus';
import { useLoading } from '@sa/hooks';
import { fetchAuthChangePassword, fetchAuthChangePasswordByCurrent } from '@/service/api/auth';
import { useAuthStore } from '@/store/modules/auth';
import { useCaptcha } from '@/hooks/business/captcha';
import { useForm, useFormRules } from '@/hooks/common/form';
import { $t } from '@/locales';
import { fetchJdy2SmsOptions } from '@/service/api/jdy2-sms-auth'; // jdy2-g3: sms options import
import { jdy2PasswordProblem } from '@/utils/jdy2-password-policy'; // jdy2-f2: weak password import
const jdy2PasswordPolicyRule = {
  trigger: 'blur' as const,
  validator: (_rule: unknown, value: unknown, callback: (error?: Error) => void) => {
    const problem = value ? jdy2PasswordProblem(String(value)) : null;
    if (problem) callback(new Error(problem));
    else callback();
  },
};

export type PasswordStrength = 'none' | 'weak' | 'medium' | 'strong';

export interface ChangePasswordModel {
  phone: string;
  code: string;
  currentPassword: string;
  password: string;
  confirmPassword: string;
}

function maskPhone(phone: string) {
  if (phone.length < 7) return phone;
  return `${phone.slice(0, 3)}****${phone.slice(-4)}`;
}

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

export function getPasswordStrength(password: string): PasswordStrength {
  if (!password) return 'none';
  if (password.length < 6) return 'weak';
  if (password.length <= 10) return 'medium';
  return 'strong';
}

export function useChangePassword() {
  const router = useRouter();
  const authStore = useAuthStore();
  const { formRef, validate } = useForm();
  const { formRules, createConfirmPwdRule } = useFormRules();
  const { label, isCounting, loading: sendingCode, getCaptcha, stop } = useCaptcha();
  const { loading: submitting, startLoading: startSubmit, endLoading: endSubmit } = useLoading();

  const codeSent = ref(false);

  const model = ref<ChangePasswordModel>({
    phone: '',
    code: '',
    currentPassword: '',
    password: '',
    confirmPassword: '',
  });

  const isForcedMode = computed(() => authStore.userInfo.mustChangePassword);

  // jdy2-g3: use current password —— 短信通道没开时，平时改密也用「当前密码 + 新密码」（后端同一判断，见 PasswordChangeFallback）
  const jdy2NoSms = ref(false);
  fetchJdy2SmsOptions()
    .then((o) => {
      jdy2NoSms.value = !o.channel_ready;
    })
    .catch(() => undefined);
  const jdy2UseCurrent = computed(() => isForcedMode.value || jdy2NoSms.value);

  const maskedPhone = computed(() => maskPhone(model.value.phone));

  const passwordStrength = computed(() => getPasswordStrength(model.value.password));

  const codeButtonLabel = computed(() => {
    if (sendingCode.value) return '';
    if (isCounting.value) return label.value;
    return '获取验证码';
  });

  const codeCountdownLabel = computed(() => {
    if (isCounting.value) {
      const match = label.value.match(/(\d+)/);
      return match ? `${match[1]}s` : label.value;
    }
    return '';
  });

  const rules = computed<FormRules<ChangePasswordModel>>(() => {
    const base: FormRules<ChangePasswordModel> = {
      password: [...formRules.pwd, jdy2PasswordPolicyRule], // jdy2-f2: weak password rule
      confirmPassword: createConfirmPwdRule(computed(() => model.value.password)),
    };

    if (jdy2UseCurrent.value) { // jdy2-g3: rules current
      base.currentPassword = isForcedMode.value ? formRules.pwd : [{ required: true, message: '请输入当前密码', trigger: 'blur' }];
      return base;
    }

    return {
      ...base,
      code: formRules.code,
    };
  });

  watch(
    () => model.value.password,
    () => {
      if (model.value.confirmPassword) {
        formRef.value?.validateField('confirmPassword').catch(() => undefined);
      }
    },
  );

  async function initAccountPhone() {
    await authStore.getUserInfo();
    model.value.phone = authStore.resolveAccountMobile();
  }

  onMounted(() => {
    initAccountPhone().catch(() => undefined);
  });

  async function handleSendCode() {
    if (!model.value.phone || isCounting.value || sendingCode.value || jdy2UseCurrent.value) return; // jdy2-g3: send code guard

    await getCaptcha(model.value.phone, 'change_password');
    if (isCounting.value) {
      codeSent.value = true;
    }
  }

  async function handleSubmit() {
    await validate();

    startSubmit();
    try {
      if (isForcedMode.value) {
        await fetchAuthChangePasswordByCurrent({
          current_password: model.value.currentPassword,
          password: model.value.password,
        });
        await authStore.getUserInfo();
        ElMessage.success('密码修改成功，请使用新密码登录');
        stop();
        await router.push('/');
        return;
      }

      // jdy2-g3: submit by current —— 没有短信：用当前密码改，改完和短信改密一样退出重新登录
      if (jdy2NoSms.value) {
        await fetchAuthChangePasswordByCurrent({
          current_password: model.value.currentPassword,
          password: model.value.password,
        });
        ElMessage.success('密码已修改，请用新密码重新登录');
        stop();
        await authStore.logout();
        return;
      }

      await fetchAuthChangePassword({
        mobile: model.value.phone,
        code: model.value.code,
        password: model.value.password,
      });
      ElMessage.success($t('page.userCenter.changePassword.success'));
      stop();
      await authStore.logout();
    } catch (error) {
      ElMessage.error(extractApiErrorMessage(error));
    } finally {
      endSubmit();
    }
  }

  function handleCancel() {
    if (isForcedMode.value) return;
    stop();
    router.back();
  }

  return {
    formRef,
    model,
    rules,
    maskedPhone,
    passwordStrength,
    codeSent,
    codeButtonLabel,
    codeCountdownLabel,
    isCounting,
    sendingCode,
    submitting,
    isForcedMode,
    jdy2UseCurrent, // jdy2-g3: expose
    jdy2NoSms,
    handleSendCode,
    handleSubmit,
    handleCancel,
  };
}
