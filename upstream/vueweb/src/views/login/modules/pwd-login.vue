<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import { Lock, User } from '@element-plus/icons-vue';
import {
  type AuthCompanyItem,
  fetchAuthCompanies,
  fetchAuthCreateEnterprise,
  fetchAuthPreloginSession,
  generateEnterpriseCode,
} from '@/service/api/auth';
import { useAuthStore } from '@/store/modules/auth';
import { useForm, useFormRules } from '@/hooks/common/form';
import { localStg } from '@/utils/storage';
import { $t } from '@/locales';
import { type CompanyNameInvalidReason, validateCompanyName } from './company-name';

defineOptions({ name: 'PwdLogin' });

interface RegisterGuide {
  mobile: string;
  password: string;
}

interface Props {
  /** 账号登录面板是否处于展示状态（父级 v-show 切换时可传入） */
  active?: boolean;
  /** 注册成功后带入的账号，用于引导创建企业 */
  registerGuide?: RegisterGuide | null;
}

const props = withDefaults(defineProps<Props>(), {
  active: true,
  registerGuide: null,
});

const emit = defineEmits<{
  titleChange: [title: string];
  switchPanel: [panel: 'register' | 'reset-pwd'];
  registerGuideConsumed: [];
}>();

type LoginStep = 'credentials' | 'company';
type CompanyView = 'select' | 'create' | 'suspended';

const LOGIN_REMEMBER_ACCOUNT_KEY = 'login_remember_account';
const LOGIN_REMEMBER_MOBILE_KEY = 'login_remember_mobile';

const authStore = useAuthStore();
const { formRef, validate } = useForm();

interface CredentialsModel {
  userName: string;
  password: string;
}

interface CompanyModel {
  companyId: number | undefined;
}

const loginStep = ref<LoginStep>('credentials');
const companyView = ref<CompanyView>('select');
const companiesLoading = ref(false);
const createCompanyLoading = ref(false);
const companyOptions = ref<AuthCompanyItem[]>([]);
const suspendedCompanies = ref<AuthCompanyItem[]>([]);
const newCompanyName = ref('');
const createCompanyNameError = ref('');
const rememberAccount = ref(false);
const isInitializing = ref(true);
const appliedRegisterGuideKey = ref('');

const credentialsModel = ref<CredentialsModel>({
  userName: '',
  password: '',
});

const companyModel = ref<CompanyModel>({
  companyId: undefined,
});

const credentialsRules = computed<Record<keyof CredentialsModel, App.Global.FormRule[]>>(() => {
  const { formRules } = useFormRules();
  return {
    userName: formRules.loginAccount,
    password: formRules.pwd,
  };
});

const companyRules = computed<Record<keyof CompanyModel, App.Global.FormRule[]>>(() => ({
  companyId: [
    {
      required: true,
      message: $t('page.login.pwdLogin.selectCompanyRequired'),
      trigger: ['change', 'blur'],
    },
  ],
}));

const stepTitle = computed(() =>
  loginStep.value === 'credentials' ? $t('page.login.pwdLogin.title') : '',
);

watch(
  stepTitle,
  (title) => {
    emit('titleChange', title);
  },
  { immediate: true },
);

function clearCredentialsValidate() {
  if (loginStep.value !== 'credentials') return;
  nextTick(() => {
    formRef.value?.clearValidate();
  });
}

watch(
  () => props.active,
  (active) => {
    if (active) {
      if (props.registerGuide) {
        applyRegisterGuide(props.registerGuide).catch(() => undefined);
        return;
      }
      clearCredentialsValidate();
    }
  },
);

watch(
  () => props.registerGuide,
  (guide) => {
    if (guide && props.active) {
      applyRegisterGuide(guide).catch(() => undefined);
    }
  },
);

watch(loginStep, (step) => {
  if (step === 'credentials') {
    clearCredentialsValidate();
  }
});

watch(newCompanyName, () => {
  createCompanyNameError.value = '';
});

watch(
  () => credentialsModel.value.userName,
  () => {
    if (isInitializing.value) return;
    credentialsModel.value.password = '';
    formRef.value?.clearValidate('password');
  },
);

function handleUserNameInput() {
  formRef.value?.clearValidate('userName');
}

function handlePasswordInput() {
  formRef.value?.clearValidate('password');
}

onMounted(() => {
  const savedRemember = localStorage.getItem(LOGIN_REMEMBER_ACCOUNT_KEY) === '1';
  const savedMobile =
    localStorage.getItem(LOGIN_REMEMBER_MOBILE_KEY) ??
    localStorage.getItem('login_remember_username');

  rememberAccount.value = savedRemember;

  if (savedRemember && savedMobile) {
    credentialsModel.value.userName = savedMobile;
  }

  nextTick(() => {
    isInitializing.value = false;
  });
});

function persistRememberAccount() {
  if (rememberAccount.value) {
    localStorage.setItem(LOGIN_REMEMBER_ACCOUNT_KEY, '1');
    localStorage.setItem(LOGIN_REMEMBER_MOBILE_KEY, credentialsModel.value.userName);
    localStorage.removeItem('login_remember_username');
    return;
  }
  localStorage.removeItem(LOGIN_REMEMBER_ACCOUNT_KEY);
  localStorage.removeItem(LOGIN_REMEMBER_MOBILE_KEY);
  localStorage.removeItem('login_remember_username');
}

function companyLabel(item: AuthCompanyItem): string {
  const name = item.company_name?.trim();
  if (name) return name;
  return `公司 #${item.company_id}`;
}

function extractApiErrorMessage(error: unknown): string {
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
  return err?.message || '请求失败';
}

async function applyRegisterGuide(guide: RegisterGuide) {
  const guideKey = `${guide.mobile}:${guide.password}`;
  if (appliedRegisterGuideKey.value === guideKey) {
    return;
  }
  appliedRegisterGuideKey.value = guideKey;

  loginStep.value = 'credentials';
  companyView.value = 'select';
  companyOptions.value = [];
  companyModel.value.companyId = undefined;
  newCompanyName.value = '';

  isInitializing.value = true;
  credentialsModel.value.userName = guide.mobile;
  credentialsModel.value.password = guide.password;
  rememberAccount.value = false;

  await nextTick();
  isInitializing.value = false;

  ElMessage.success($t('page.login.register.successCreateEnterprise'));
  emit('registerGuideConsumed');
  await handleCredentialsSubmit({ fromRegisterGuide: true });
}

async function handleCredentialsSubmit(options?: { fromRegisterGuide?: boolean }) {
  await validate();
  companiesLoading.value = true;
  try {
    const result = await fetchAuthCompanies(
      credentialsModel.value.userName,
      credentialsModel.value.password,
    );
    const list = result.companies ?? [];
    const suspended = result.suspended_companies ?? [];
    companyOptions.value = list;
    suspendedCompanies.value = suspended;
    if (!list.length) {
      companyModel.value.companyId = undefined;
      newCompanyName.value = '';
      if (suspended.length > 0) {
        companyView.value = 'suspended';
        loginStep.value = 'company';
        return;
      }
      companyView.value = 'create';
      loginStep.value = 'company';
      if (!options?.fromRegisterGuide) {
        ElMessage.info($t('page.login.pwdLogin.noCompanyAvailable'));
      }
      return;
    }
    companyModel.value.companyId = list[0]?.company_id;
    companyView.value = 'select';
    newCompanyName.value = '';
    loginStep.value = 'company';
  } catch (error) {
    ElMessage.error(extractApiErrorMessage(error));
  } finally {
    companiesLoading.value = false;
  }
}

async function handleCompanySubmit() {
  await validate();
  const companyId = companyModel.value.companyId;
  if (companyId === undefined || companyId === null) {
    ElMessage.warning($t('page.login.pwdLogin.selectCompanyRequired'));
    return;
  }
  const success = await authStore.login({
    userName: credentialsModel.value.userName,
    password: credentialsModel.value.password,
    companyId,
  });

  if (success) {
    persistRememberAccount();
  }
}

async function handleSubmit() {
  if (loginStep.value === 'credentials') {
    await handleCredentialsSubmit();
  }
}

function handleShowCreateCompany() {
  companyView.value = 'create';
  newCompanyName.value = '';
}

function handleBackToSelectCompany() {
  companyView.value = 'select';
  newCompanyName.value = '';
}

function handleBackToCredentials() {
  loginStep.value = 'credentials';
  companyView.value = 'select';
  companyOptions.value = [];
  companyModel.value.companyId = undefined;
  newCompanyName.value = '';
}

function createCompanyNameErrorText(reason: CompanyNameInvalidReason) {
  if (reason === 'empty') return $t('page.login.pwdLogin.createCompanyNameRequired');
  if (reason === 'too_long') return $t('page.login.pwdLogin.createCompanyNameTooLong');
  return $t('page.login.pwdLogin.createCompanyNameInvalid');
}

async function handleCreateCompanySubmit() {
  if (createCompanyLoading.value || authStore.loginLoading) {
    return;
  }

  createCompanyLoading.value = true;
  try {
    const validation = validateCompanyName(newCompanyName.value);
    if (!validation.ok) {
      createCompanyNameError.value = createCompanyNameErrorText(validation.reason);
      return;
    }
    const name = validation.name;

    const account = credentialsModel.value.userName.trim();
    const password = credentialsModel.value.password;

    const prelogin = await fetchAuthPreloginSession(account, password);
    localStg.set('token', prelogin.token);

    const result = await fetchAuthCreateEnterprise({
      name,
      code: generateEnterpriseCode(name),
    });

    if (result.provision_status && result.provision_status !== 'ready') {
      ElMessage.warning(
        $t('page.login.pwdLogin.provisionNotReady', {
          status: result.provision_status,
        }),
      );
    }

    const success = await authStore.loginByTokenAndEnter(
      { token: result.token, refreshToken: '' },
      {
        userId: String(result.user_id),
        companyId: result.company_id,
        userName: account,
      },
    );

    if (success) {
      persistRememberAccount();
    }
  } catch (error) {
    const message = extractApiErrorMessage(error);
    createCompanyNameError.value = message;
    ElMessage.error(message);
  } finally {
    createCompanyLoading.value = false;
  }
}
</script>

<template>
  <div>
    <ElForm
      v-if="loginStep === 'credentials'"
      ref="formRef"
      class="login-module-form"
      :model="credentialsModel"
      :rules="credentialsRules"
      size="large"
      :show-label="false"
      @keyup.enter="handleSubmit"
    >
      <ElFormItem prop="userName">
        <div class="login-field">
          <span class="login-field-icon">
            <ElIcon><User /></ElIcon>
          </span>
          <!-- jdy2-audit: Z-181 login account label：输入框只有 placeholder，读屏读不出用途 -->
          <ElInput
            aria-label="手机号"
            v-model="credentialsModel.userName"
            :formatter="(value: string) => value.replace(/\s/g, '')"
            :parser="(value: string) => value.replace(/\s/g, '')"
            :placeholder="$t('page.login.common.loginAccountPlaceholder')"
            @input="handleUserNameInput"
          />
        </div>
      </ElFormItem>
      <ElFormItem prop="password">
        <div class="login-field">
          <span class="login-field-icon">
            <ElIcon><Lock /></ElIcon>
          </span>
          <!-- jdy2-audit: Z-181 login password label；顺带去掉 Naive UI 残留属性（对 ElInput 无效） -->
          <ElInput
            aria-label="密码"
            v-model="credentialsModel.password"
            type="password"
            placeholder="请输入密码"
            show-password
            @input="handlePasswordInput"
          />
        </div>
      </ElFormItem>
      <div class="login-options-row">
        <ElCheckbox v-model="rememberAccount">记住手机号</ElCheckbox>
        <button type="button" class="login-forgot-link" @click="emit('switchPanel', 'reset-pwd')">
          {{ $t('page.login.pwdLogin.forgetPassword') }}
        </button>
      </div>
      <button
        type="button"
        class="login-primary-btn"
        :class="{ 'login-primary-btn--loading': companiesLoading }"
        :disabled="companiesLoading"
        @click="handleSubmit"
      >
        登录
      </button>
      <div class="login-divider">
        <span />
        <em>或</em>
        <span />
      </div>
      <p class="login-register-entry">
        没有账号？
        <button type="button" class="login-switch-link" @click="emit('switchPanel', 'register')">
          点击注册
        </button>
      </p>
    </ElForm>

    <div v-else class="company-panel">
      <template v-if="companyView === 'select'">
        <h2 class="company-panel__title">选择登录公司</h2>
        <p class="company-panel__subtitle">
          手机号 {{ credentialsModel.userName }} 验证通过，请选择要进入的公司
        </p>
        <ElForm
          ref="formRef"
          class="login-module-form company-panel__form"
          :model="companyModel"
          :rules="companyRules"
          size="large"
          :show-label="false"
          @keyup.enter="handleCompanySubmit"
        >
          <ElFormItem prop="companyId">
            <ElSelect
              v-model="companyModel.companyId"
              class="company-panel__select w-full"
              :placeholder="$t('page.login.pwdLogin.selectCompanyPlaceholder')"
              filterable
            >
              <ElOption
                v-for="item in companyOptions"
                :key="item.company_id"
                :label="companyLabel(item)"
                :value="item.company_id"
              />
            </ElSelect>
          </ElFormItem>
          <button
            type="button"
            class="company-panel__secondary-btn"
            @click="handleShowCreateCompany"
          >
            创建企业
          </button>
          <button
            v-if="companyOptions.length"
            type="button"
            class="company-panel__primary-btn"
            :class="{ 'company-panel__primary-btn--loading': authStore.loginLoading }"
            :disabled="authStore.loginLoading"
            @click="handleCompanySubmit"
          >
            选择并登录
          </button>
        </ElForm>
        <button type="button" class="company-panel__back-btn" @click="handleBackToCredentials">
          上一步
        </button>
      </template>

      <template v-else-if="companyView === 'suspended'">
        <div class="suspended-panel">
          <div class="suspended-panel__icon">&#128683;</div>
          <h2 class="suspended-panel__title">企业服务已暂停</h2>
          <p class="suspended-panel__desc">您所在的企业已被平台暂停服务，暂时无法登录。</p>
          <div class="suspended-panel__companies">
            <div
              v-for="sc in suspendedCompanies"
              :key="sc.company_id"
              class="suspended-panel__company"
            >
              <span class="suspended-panel__dot" />
              {{ sc.company_name || `公司 #${sc.company_id}` }}
            </div>
          </div>
          <div class="suspended-panel__contact">
            <p>如有疑问，请联系平台客服：</p>
            <p class="suspended-panel__phone">400-000-0000</p>
          </div>
          <button type="button" class="company-panel__back-btn" @click="handleBackToCredentials">
            返回登录
          </button>
        </div>
      </template>

      <template v-else>
        <h2 class="company-panel__title">{{ $t('page.login.pwdLogin.createCompanyTitle') }}</h2>
        <p class="company-panel__subtitle">{{ $t('page.login.pwdLogin.createCompanySubtitle') }}</p>
        <div class="company-panel__form">
          <div class="login-field login-field--plain company-panel__input">
            <ElInput
              v-model="newCompanyName"
              maxlength="255"
              :placeholder="$t('page.login.pwdLogin.createCompanyNamePlaceholder')"
              @keyup.enter="handleCreateCompanySubmit"
            />
          </div>
          <p v-if="createCompanyNameError" class="company-panel__name-error">
            {{ createCompanyNameError }}
          </p>
        </div>
        <button
          type="button"
          class="company-panel__primary-btn"
          :class="{
            'company-panel__primary-btn--loading': createCompanyLoading || authStore.loginLoading,
          }"
          :disabled="createCompanyLoading || authStore.loginLoading"
          @click="handleCreateCompanySubmit"
        >
          {{ $t('page.login.pwdLogin.createAndLogin') }}
        </button>
        <button
          v-if="companyOptions.length"
          type="button"
          class="company-panel__back-btn"
          @click="handleBackToSelectCompany"
        >
          上一步
        </button>
        <button
          v-else
          type="button"
          class="company-panel__back-btn"
          @click="handleBackToCredentials"
        >
          上一步
        </button>
      </template>
    </div>
  </div>
</template>
