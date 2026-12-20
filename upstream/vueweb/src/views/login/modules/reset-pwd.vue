<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { Iphone, Lock } from '@element-plus/icons-vue';
import { fetchJdy2SmsResetPassword as fetchAuthResetPassword } from '@/service/api/jdy2-sms-auth'; // jdy2-sl: sms reset api
import { useForm, useFormRules } from '@/hooks/common/form';
import { useJdy2SmsCaptcha as useCaptcha } from '@/hooks/business/jdy2-sms-captcha'; // jdy2-sl: sms reset captcha

defineOptions({ name: 'ResetPwd' });

interface Props {
  /** 找回密码面板是否处于展示状态 */
  active?: boolean;
}

const props = withDefaults(defineProps<Props>(), {
  active: true,
});

const emit = defineEmits<{ back: [] }>();

const { formRef, validate } = useForm();
const { label, isCounting, loading, getCaptcha, stop } = useCaptcha();

interface FormModel {
  phone: string;
  code: string;
  password: string;
  confirmPassword: string;
}

const model = ref<FormModel>({
  phone: '',
  code: '',
  password: '',
  confirmPassword: '',
});

const submitting = ref(false);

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

type RuleRecord = Partial<Record<keyof FormModel, App.Global.FormRule[]>>;

const rules = computed<RuleRecord>(() => {
  const { formRules, createConfirmPwdRule } = useFormRules();

  return {
    phone: formRules.phone,
    code: formRules.code,
    password: formRules.pwd,
    confirmPassword: createConfirmPwdRule(model.value.password),
  };
});

function clearFormValidate() {
  nextTick(() => {
    formRef.value?.clearValidate();
  });
}

function resetFormFields() {
  model.value.phone = '';
  model.value.code = '';
  model.value.password = '';
  model.value.confirmPassword = '';
  stop();
}

watch(
  () => props.active,
  (active) => {
    if (active) {
      clearFormValidate();
      return;
    }
    resetFormFields();
  },
);

function smsAttemptsExceeded(error: unknown): boolean {
  const data = (error as { response?: { data?: { code?: string } } })?.response?.data;
  return data?.code === 'AUTH_SMS_ATTEMPTS_EXCEEDED' || data?.code === 'SMS_CODE_ATTEMPTS_EXCEEDED'; // jdy2-sl: attempts code
}

async function handleGetCaptcha() {
  await getCaptcha(model.value.phone, 'reset_password');
  if (isCounting.value) {
    model.value.code = '';
  }
}

async function handleSubmit() {
  await validate();
  submitting.value = true;
  try {
    await fetchAuthResetPassword({
      mobile: model.value.phone,
      code: model.value.code,
      password: model.value.password,
    });
    ElMessage.success('密码重置成功，请使用新密码登录');
    emit('back');
  } catch (error) {
    if (smsAttemptsExceeded(error)) {
      model.value.code = '';
      ElMessage.error('验证码错误次数过多，请重新获取验证码');
      return;
    }
    ElMessage.error(extractApiErrorMessage(error));
  } finally {
    submitting.value = false;
  }
}

function handleLoginLink() {
  emit('back');
}
</script>

<template>
  <div class="register-panel">
    <h2 class="register-panel__title">找回密码</h2>
    <p class="register-panel__subtitle register-panel__subtitle--desc">
      通过手机号验证码重置登录密码
    </p>

    <ElForm
      ref="formRef"
      class="login-module-form register-panel__form"
      :model="model"
      :rules="rules"
      size="large"
      :show-label="false"
      @keyup.enter="handleSubmit"
    >
      <ElFormItem prop="phone">
        <div class="login-field register-panel__field register-panel__phone-code-field">
          <span class="login-field-icon">
            <ElIcon><Iphone /></ElIcon>
          </span>
          <ElInput v-model="model.phone" placeholder="请输入手机号" />
          <button
            type="button"
            class="register-panel__code-btn"
            :disabled="isCounting || loading"
            @click="handleGetCaptcha"
          >
            {{ label }}
          </button>
        </div>
      </ElFormItem>

      <ElFormItem prop="code">
        <div class="login-field register-panel__field">
          <span class="login-field-icon">
            <svg
              class="register-panel__shield-icon"
              viewBox="0 0 24 24"
              fill="none"
              aria-hidden="true"
            >
              <path
                d="M12 3.5l7 3v5.5c0 4.2-2.8 7.9-7 9.5-4.2-1.6-7-5.3-7-9.5V6.5l7-3z"
                stroke="currentColor"
                stroke-width="1.5"
                stroke-linejoin="round"
              />
              <path
                d="M9.2 12.2l1.8 1.8 3.8-3.8"
                stroke="currentColor"
                stroke-width="1.5"
                stroke-linecap="round"
                stroke-linejoin="round"
              />
            </svg>
          </span>
          <ElInput v-model="model.code" placeholder="请输入验证码" />
        </div>
      </ElFormItem>

      <ElFormItem prop="password">
        <div class="login-field register-panel__field">
          <span class="login-field-icon">
            <ElIcon><Lock /></ElIcon>
          </span>
          <ElInput
            v-model="model.password"
            type="password"
            show-password
            placeholder="请输入新的密码"
          />
        </div>
      </ElFormItem>

      <ElFormItem prop="confirmPassword">
        <div class="login-field register-panel__field">
          <span class="login-field-icon">
            <ElIcon><Lock /></ElIcon>
          </span>
          <ElInput
            v-model="model.confirmPassword"
            type="password"
            show-password
            placeholder="请再次输入新的密码"
          />
        </div>
      </ElFormItem>

      <button
        type="button"
        class="register-panel__submit-btn"
        :disabled="submitting"
        @click="handleSubmit"
      >
        提交
      </button>
    </ElForm>

    <p class="register-panel__subtitle register-panel__footer">
      想起密码？
      <button type="button" class="register-panel__link" @click="handleLoginLink">返回登录</button>
    </p>
  </div>
</template>
