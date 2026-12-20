<script setup lang="ts">
/**
 * jdy2 overlay 新增文件（SL 包）：登录页「短信登录」页签。
 * 手机号 + 验证码 → /auth/sms/companies（可登录企业 + 一次性票据）→ 一家直接进 / 多家选择 → /auth/sms/login（client=pc）。
 * 由 27-sms-auth.mjs 挂进 views/login/index.vue；页签是否显示看 GET /auth/sms/options 的 sms_login。
 */
import { computed, nextTick, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { Iphone } from '@element-plus/icons-vue';
import type { AuthCompanyItem } from '@/service/api/auth';
import {
  fetchJdy2SmsCompanies,
  fetchJdy2SmsLogin,
  jdy2SmsErrorCode,
  jdy2SmsErrorMessage,
} from '@/service/api/jdy2-sms-auth';
import { useAuthStore } from '@/store/modules/auth';
import { useForm, useFormRules } from '@/hooks/common/form';
import { useJdy2SmsCaptcha } from '@/hooks/business/jdy2-sms-captcha';

defineOptions({ name: 'Jdy2SmsLogin' });

const props = withDefaults(defineProps<{ active?: boolean; channelReady?: boolean }>(), {
  active: true,
  channelReady: true,
});

const emit = defineEmits<{ stepChange: [step: 'form' | 'company'] }>();

const authStore = useAuthStore();
const { formRef, validate } = useForm();
const { label, isCounting, loading: codeLoading, getCaptcha, stop } = useJdy2SmsCaptcha();

const step = ref<'form' | 'company'>('form');
const submitting = ref(false);
const model = ref({ phone: '', code: '' });
const companyOptions = ref<AuthCompanyItem[]>([]);
const selectedCompanyId = ref<number | undefined>(undefined);
const ticket = ref('');

const rules = computed(() => {
  const { formRules } = useFormRules();
  return { phone: formRules.phone, code: formRules.code };
});

watch(step, (s) => emit('stepChange', s));

watch(
  () => props.active,
  (active) => {
    if (active) {
      nextTick(() => formRef.value?.clearValidate());
      return;
    }
    backToForm();
    model.value.code = '';
    stop();
  },
);

function companyLabel(item: AuthCompanyItem): string {
  const name = item.company_name?.trim();
  return name || `公司 #${item.company_id}`;
}

async function handleGetCode() {
  await getCaptcha(model.value.phone, 'login');
}

async function enter(companyId: number) {
  submitting.value = true;
  try {
    const result = await fetchJdy2SmsLogin(ticket.value, companyId);
    ticket.value = '';
    await authStore.loginByTokenAndEnter(
      { token: result.token, refreshToken: '' },
      { userId: String(result.user_id), companyId: result.company_id, userName: model.value.phone.trim() },
    );
  } catch (error) {
    ElMessage.error(jdy2SmsErrorMessage(error, '登录失败'));
    if (jdy2SmsErrorCode(error) === 'SMS_LOGIN_TICKET_INVALID') {
      backToForm();
    }
  } finally {
    submitting.value = false;
  }
}

async function handleSubmit() {
  if (submitting.value) return;
  await validate();
  submitting.value = true;
  let list: AuthCompanyItem[] = [];
  try {
    const result = await fetchJdy2SmsCompanies(model.value.phone, model.value.code);
    list = result.companies ?? [];
    ticket.value = result.sms_login_ticket;
    model.value.code = '';
    if (!list.length) {
      ElMessage.warning(
        (result.suspended_companies ?? []).length
          ? '所属企业已暂停服务，请联系管理员'
          : '该账号未加入任何企业，请使用账号密码登录后创建企业',
      );
      ticket.value = '';
      return;
    }
  } catch (error) {
    if (jdy2SmsErrorCode(error) === 'SMS_CODE_ATTEMPTS_EXCEEDED') model.value.code = '';
    ElMessage.error(jdy2SmsErrorMessage(error, '登录失败'));
    return;
  } finally {
    submitting.value = false;
  }

  if (list.length === 1 && list[0]) {
    await enter(list[0].company_id);
    return;
  }
  companyOptions.value = list;
  selectedCompanyId.value = list[0]?.company_id;
  step.value = 'company';
}

async function handleCompanyLogin() {
  if (selectedCompanyId.value === undefined || selectedCompanyId.value === null) {
    ElMessage.warning('请选择要进入的公司');
    return;
  }
  if (!ticket.value) {
    ElMessage.warning('登录已超时，请重新获取验证码');
    backToForm();
    return;
  }
  await enter(selectedCompanyId.value);
}

function backToForm() {
  step.value = 'form';
  ticket.value = '';
  companyOptions.value = [];
  selectedCompanyId.value = undefined;
}
</script>

<template>
  <div>
    <ElForm
      v-if="step === 'form'"
      ref="formRef"
      class="login-module-form"
      :model="model"
      :rules="rules"
      size="large"
      :show-label="false"
      @keyup.enter="handleSubmit"
    >
      <p v-if="!channelReady" class="jdy2-sms-login__notice">短信服务未开通</p>
      <ElFormItem prop="phone">
        <div class="login-field register-panel__phone-code-field">
          <span class="login-field-icon">
            <ElIcon><Iphone /></ElIcon>
          </span>
          <ElInput
            v-model="model.phone"
            :formatter="(value: string) => value.replace(/\s/g, '')"
            :parser="(value: string) => value.replace(/\s/g, '')"
            aria-label="手机号"
            placeholder="请输入手机号"
          />
          <button
            type="button"
            class="register-panel__code-btn"
            :disabled="isCounting || codeLoading"
            @click="handleGetCode"
          >
            {{ label }}
          </button>
        </div>
      </ElFormItem>
      <ElFormItem prop="code">
        <div class="login-field">
          <span class="login-field-icon">
            <svg viewBox="0 0 24 24" width="16" height="16" fill="none" aria-hidden="true">
              <path
                d="M12 3.5l7 3v5.5c0 4.2-2.8 7.9-7 9.5-4.2-1.6-7-5.3-7-9.5V6.5l7-3z"
                stroke="currentColor"
                stroke-width="1.5"
                stroke-linejoin="round"
              />
            </svg>
          </span>
          <ElInput v-model="model.code" maxlength="6" aria-label="短信验证码" placeholder="请输入 6 位短信验证码" />
        </div>
      </ElFormItem>
      <button
        type="button"
        class="login-primary-btn"
        :class="{ 'login-primary-btn--loading': submitting }"
        :disabled="submitting"
        @click="handleSubmit"
      >
        登录
      </button>
    </ElForm>

    <div v-else class="company-panel">
      <h2 class="company-panel__title">选择登录公司</h2>
      <p class="company-panel__subtitle">手机号 {{ model.phone }} 验证通过，请选择要进入的公司</p>
      <ElSelect v-model="selectedCompanyId" class="company-panel__select w-full" placeholder="请选择公司" filterable>
        <ElOption
          v-for="item in companyOptions"
          :key="item.company_id"
          :label="companyLabel(item)"
          :value="item.company_id"
        />
      </ElSelect>
      <button
        type="button"
        class="company-panel__primary-btn jdy2-sms-login__gap"
        :class="{ 'company-panel__primary-btn--loading': submitting || authStore.loginLoading }"
        :disabled="submitting || authStore.loginLoading"
        @click="handleCompanyLogin"
      >
        选择并登录
      </button>
      <button type="button" class="company-panel__back-btn" @click="backToForm">上一步</button>
    </div>
  </div>
</template>

<style scoped lang="scss">
.jdy2-sms-login__notice {
  margin: 0 0 12px;
  padding: 8px 12px;
  font-size: 13px;
  color: var(--el-color-warning-dark-2, #b88230);
  background: var(--el-color-warning-light-9, #fdf6ec);
  border-radius: 6px;
}

.jdy2-sms-login__gap {
  margin-top: 16px;
}
</style>
