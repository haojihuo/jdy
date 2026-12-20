<script setup lang="ts">
import { nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { ElMessage } from 'element-plus';
import {
  type AuthCompanyItem,
  fetchAuthWechatCompanies,
  fetchAuthWechatLogin,
} from '@/service/api/auth';
import { useAuthStore } from '@/store/modules/auth';
import {
  WECHAT_LOGIN_MESSAGE_TYPE,
  isWechatOpenMessageOrigin,
  jdy2AcceptWechatOpenMessage, // jdy2-audit: Z-066 import
  mountWechatOpenPlatformQr,
} from '@/utils/wechat-open-platform';
import { $t } from '@/locales';

defineOptions({ name: 'CodeLogin' });

const props = withDefaults(
  defineProps<{
    active?: boolean;
  }>(),
  { active: true },
);

type LoginStep = 'qr' | 'company';

const QR_CONTAINER_ID = 'login_wechat_qr_container';

const authStore = useAuthStore();
const loginStep = ref<LoginStep>('qr');
const qrLoading = ref(false);
const qrError = ref('');
const companiesLoading = ref(false);
const companyOptions = ref<AuthCompanyItem[]>([]);
const selectedCompanyId = ref<number | undefined>(undefined);
const wechatLoginTicket = ref('');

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
  return err?.message || '微信登录失败';
}

function companyLabel(item: AuthCompanyItem): string {
  const name = item.company_name?.trim();
  if (name) return name;
  return `公司 #${item.company_id}`;
}

async function renderQr() {
  qrError.value = '';
  qrLoading.value = true;
  await nextTick();

  try {
    await mountWechatOpenPlatformQr(QR_CONTAINER_ID, 'login');
  } catch (error) {
    qrError.value = error instanceof Error ? error.message : '二维码加载失败';
  } finally {
    qrLoading.value = false;
  }
}

async function handleWechatCode(code: string) {
  companiesLoading.value = true;
  try {
    const result = await fetchAuthWechatCompanies(code, 'open_platform');
    const list = result.companies ?? [];

    if (!list.length) {
      ElMessage.warning('该微信账号未加入任何企业，请使用账号密码登录后创建企业');
      loginStep.value = 'qr';
      await renderQr();
      return;
    }

    wechatLoginTicket.value = result.wechat_login_ticket;
    companyOptions.value = list;
    selectedCompanyId.value = list[0]?.company_id;
    loginStep.value = 'company';
  } catch (error) {
    ElMessage.error(extractApiErrorMessage(error));
    loginStep.value = 'qr';
    await renderQr();
  } finally {
    companiesLoading.value = false;
  }
}

function onWechatLoginMessage(event: MessageEvent) {
  // jdy2-audit: Z-066 listener —— state 和消息来源（二维码 iframe）对不上的一律不处理
  if (!jdy2AcceptWechatOpenMessage('login', event)) return;
  if (!isWechatOpenMessageOrigin(event.origin)) {
    return;
  }

  const data = event.data as { type?: string; code?: string } | null;
  if (!data || data.type !== WECHAT_LOGIN_MESSAGE_TYPE || !data.code) {
    return;
  }

  handleWechatCode(data.code).catch(() => undefined);
}

async function handleCompanyLogin() {
  const companyId = selectedCompanyId.value;
  const ticket = wechatLoginTicket.value;

  if (!ticket) {
    ElMessage.warning('微信登录已过期，请重新扫码');
    handleBackToQr();
    return;
  }

  if (companyId === undefined || companyId === null) {
    ElMessage.warning($t('page.login.pwdLogin.selectCompanyRequired'));
    return;
  }

  try {
    const result = await fetchAuthWechatLogin(ticket, companyId);
    await authStore.loginByTokenAndEnter(
      { token: result.token, refreshToken: '' },
      {
        userId: String(result.user_id),
        companyId: result.company_id,
      },
    );
  } catch (error) {
    ElMessage.error(extractApiErrorMessage(error));
  }
}

function handleBackToQr() {
  loginStep.value = 'qr';
  wechatLoginTicket.value = '';
  companyOptions.value = [];
  selectedCompanyId.value = undefined;
  renderQr().catch(() => undefined);
}

watch(
  () => props.active,
  (active) => {
    if (active && loginStep.value === 'qr') {
      renderQr().catch(() => undefined);
    }
  },
);

onMounted(() => {
  window.addEventListener('message', onWechatLoginMessage);
  if (props.active) {
    renderQr().catch(() => undefined);
  }
});

onBeforeUnmount(() => {
  window.removeEventListener('message', onWechatLoginMessage);
});
</script>

<template>
  <div class="login-qrcode-panel">
    <template v-if="loginStep === 'qr'">
      <div v-loading="qrLoading || companiesLoading" class="login-qrcode-box">
        <div v-if="qrError" class="login-qrcode-error">{{ qrError }}</div>
        <div :id="QR_CONTAINER_ID" class="login-qrcode-container" />
      </div>
    </template>

    <div v-else class="company-panel company-panel--wechat">
      <h2 class="company-panel__title">选择登录公司</h2>
      <p class="company-panel__subtitle">微信验证通过，请选择要进入的公司</p>

      <ElSelect
        v-model="selectedCompanyId"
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

      <button
        type="button"
        class="company-panel__primary-btn"
        :class="{ 'company-panel__primary-btn--loading': authStore.loginLoading }"
        :disabled="authStore.loginLoading || !companyOptions.length"
        @click="handleCompanyLogin"
      >
        选择并登录
      </button>

      <button type="button" class="company-panel__back-btn" @click="handleBackToQr">上一步</button>
    </div>
  </div>
</template>

<style scoped lang="scss">
.login-qrcode-container {
  display: flex;
  justify-content: center;
  width: 300px;
}

/* 尺寸与微信 .impowerBox 默认宽度一致，避免右侧边框被裁切 */
.login-qrcode-container :deep(iframe) {
  display: block;
  width: 300px;
  height: 302px;
  border: 0;
}

.login-qrcode-error {
  margin-bottom: 12px;
  font-size: 13px;
  color: var(--el-color-danger);
  text-align: center;
}
.company-panel--wechat {
  display: flex;
  flex-direction: column;
  gap: 16px;
}
</style>
