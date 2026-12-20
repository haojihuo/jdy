<script setup lang="ts">
import { computed, ref } from 'vue';
import { useAppStore } from '@/store/modules/app';
import { useThemeStore } from '@/store/modules/theme';
import logoImg from '@/assets/imgs/logo.png';
import { $t } from '@/locales';
import PwdLogin from './modules/pwd-login.vue';
import CodeLogin from './modules/code-login.vue';
import Register from './modules/register.vue';
import ResetPwd from './modules/reset-pwd.vue';
import { ElMessage } from 'element-plus'; // jdy2-sl: imports
import { type Jdy2SmsOptions, fetchJdy2SmsOptions } from '@/service/api/jdy2-sms-auth';
import Jdy2SmsLogin from './modules/jdy2-sms-login.vue';

defineOptions({ name: 'LoginPage' });

interface Props {
  /** The login module */
  module?: UnionKey.LoginModule;
}

const props = defineProps<Props>();

type ActivePanel = 'login' | 'code' | 'register' | 'reset-pwd' | 'sms'; // jdy2-sl: panel

function resolveInitialPanel(module?: UnionKey.LoginModule): ActivePanel {
  if (module === 'code-login') return 'code';
  if (module === 'register') return 'register';
  if (module === 'reset-pwd') return 'reset-pwd';
  return 'login';
}

const appStore = useAppStore();
const themeStore = useThemeStore();
const activePanel = ref<ActivePanel>(resolveInitialPanel(props.module));
// jdy2-sl: options
const jdy2SmsOptions = ref<Pick<Jdy2SmsOptions, 'sms_login' | 'sms_reset_password' | 'channel_ready'>>({
  sms_login: false,
  sms_reset_password: false,
  channel_ready: false,
});
const jdy2SmsStep = ref<'form' | 'company'>('form');
fetchJdy2SmsOptions()
  .then((o) => {
    jdy2SmsOptions.value = o;
  })
  .catch(() => undefined);
const pwdLoginTitle = ref($t('page.login.pwdLogin.title'));
const registerGuide = ref<{ mobile: string; password: string } | null>(null);

const isPwdCredentialsStep = computed(
  () => activePanel.value !== 'login' || pwdLoginTitle.value === $t('page.login.pwdLogin.title'),
);

const showLoginTabs = computed(
  () =>
    (activePanel.value === 'login' || activePanel.value === 'code' || (activePanel.value === 'sms' && jdy2SmsStep.value === 'form')) && isPwdCredentialsStep.value, // jdy2-sl: tabs
);

const showWelcomeHeader = computed(() => showLoginTabs.value);

function switchPanel(panel: ActivePanel) {
  activePanel.value = panel;
}

function onPwdLoginTitleChange(title: string) {
  pwdLoginTitle.value = title;
}

function onPwdSwitchPanel(panel: 'register' | 'reset-pwd') {
  // jdy2-sl: forgot gate —— 找回密码没开时不进面板，直接提示
  if (panel === 'reset-pwd' && (!jdy2SmsOptions.value.sms_reset_password || !jdy2SmsOptions.value.channel_ready)) { // jdy2-g3: forgot guide
    ElMessage.info({
      message: '暂不支持短信找回密码。请联系企业管理员，在「内部组织」里把你的密码重置为初始密码，然后用手机号和初始密码登录，按提示设置新密码。',
      duration: 10000,
      showClose: true,
    });
    return;
  }
  activePanel.value = panel;
}

function onRegisterSuccess(payload: { mobile: string; password: string }) {
  registerGuide.value = payload;
  activePanel.value = 'login';
}

function onRegisterGuideConsumed() {
  registerGuide.value = null;
}
</script>

<template>
  <div class="login-page login-vars">
    <div class="login-page__bg" />
    <div class="login-page__overlay" />

    <div class="login-layout">
      <div class="login-shell">
        <aside class="login-visual-side">
          <header class="login-visual-side__brand">
            <img class="login-visual-side__logo" :src="logoImg" alt="津点云平台" />
          </header>

          <div class="login-visual-side__content">
            <h1 class="login-visual-side__title">
              津点
              <span class="login-visual-side__title-accent">云</span>
              平台
            </h1>
            <p class="login-visual-side__subtitle">智联津点云 · 启未来</p>
            <span class="login-visual-side__line" />

            <ul class="login-visual-side__capabilities">
              <li class="login-visual-side__cap-item">
                <span class="login-visual-side__cap-inner">
                  <svg
                    class="login-visual-side__cap-icon"
                    viewBox="0 0 24 24"
                    fill="none"
                    aria-hidden="true"
                  >
                    <path
                      d="M6.5 18.5h11c2.5 0 4.5-1.8 4.5-4 0-1.8-1.2-3.3-3-3.9.3-2.5-2.2-4.6-4.8-3.8-1-2.8-4.5-3.5-6.5-1.5-2 2-4.7 4.5-4.7 2.2 0 4 1.3 4.8 3.2 2.2.2 4 2 4 4.3 0 2.2-2 4.4-4.5 4.4z"
                      stroke="currentColor"
                      stroke-width="1.5"
                      stroke-linejoin="round"
                    />
                  </svg>
                  云端协同
                </span>
              </li>
              <li class="login-visual-side__cap-item">
                <span class="login-visual-side__cap-divider" />
                <span class="login-visual-side__cap-inner">
                  <svg
                    class="login-visual-side__cap-icon"
                    viewBox="0 0 24 24"
                    fill="none"
                    aria-hidden="true"
                  >
                    <path
                      d="M12 3l8 4.5v9L12 21l-8-4.5v-9L12 3z"
                      stroke="currentColor"
                      stroke-width="1.5"
                      stroke-linejoin="round"
                    />
                    <path
                      d="M12 12l8-4.5M12 12v9M12 12L4 7.5"
                      stroke="currentColor"
                      stroke-width="1.5"
                    />
                  </svg>
                  智能设计
                </span>
              </li>
              <li class="login-visual-side__cap-item">
                <span class="login-visual-side__cap-divider" />
                <span class="login-visual-side__cap-inner">
                  <svg
                    class="login-visual-side__cap-icon"
                    viewBox="0 0 24 24"
                    fill="none"
                    aria-hidden="true"
                  >
                    <path
                      d="M4 19V5"
                      stroke="currentColor"
                      stroke-width="1.5"
                      stroke-linecap="round"
                    />
                    <path
                      d="M4 19h16"
                      stroke="currentColor"
                      stroke-width="1.5"
                      stroke-linecap="round"
                    />
                    <path
                      d="M8 15V11M12 15V8M16 15V13"
                      stroke="currentColor"
                      stroke-width="1.5"
                      stroke-linecap="round"
                    />
                  </svg>
                  高效管理
                </span>
              </li>
            </ul>
          </div>
        </aside>

        <div class="login-form-side">
          <div
            v-if="appStore.i18nEnglishEnabled && themeStore.header.multilingual.visible"
            class="login-lang"
          >
            <LangSwitch
              :lang="appStore.locale"
              :lang-options="appStore.localeOptions"
              :show-tooltip="false"
              @change-lang="appStore.changeLocale"
            />
          </div>

          <div class="login-card">
            <template v-if="showWelcomeHeader">
              <h1 class="login-card-welcome">欢迎登录</h1>
              <p class="login-card-brand">津点云平台</p>
              <span class="login-card-dash" />
            </template>
            <template v-else-if="activePanel === 'login' && pwdLoginTitle">
              <h1 class="login-card-module-title">{{ pwdLoginTitle }}</h1>
            </template>

            <div v-if="showLoginTabs" class="login-tabs">
              <button
                type="button"
                class="login-tab"
                :class="{ active: activePanel === 'login' }"
                @click="switchPanel('login')"
              >
                账号登录
              </button>
              <button
                type="button"
                class="login-tab"
                :class="{ active: activePanel === 'code' }"
                @click="switchPanel('code')"
              >
                扫码登录
              </button>
              <!-- jdy2-sl: sms tab -->
              <button
                v-if="jdy2SmsOptions.sms_login"
                type="button"
                class="login-tab"
                :class="{ active: activePanel === 'sms' }"
                @click="switchPanel('sms')"
              >
                短信登录
              </button>
            </div>

            <div class="login-card-body">
              <PwdLogin
                v-show="activePanel === 'login'"
                :active="activePanel === 'login'"
                :register-guide="registerGuide"
                @title-change="onPwdLoginTitleChange"
                @switch-panel="onPwdSwitchPanel"
                @register-guide-consumed="onRegisterGuideConsumed"
              />
              <CodeLogin v-show="activePanel === 'code'" :active="activePanel === 'code'" />
              <!-- jdy2-sl: sms panel -->
              <Jdy2SmsLogin
                v-if="jdy2SmsOptions.sms_login"
                v-show="activePanel === 'sms'"
                :active="activePanel === 'sms'"
                :channel-ready="jdy2SmsOptions.channel_ready"
                @step-change="jdy2SmsStep = $event"
              />
              <Register
                v-show="activePanel === 'register'"
                :active="activePanel === 'register'"
                @back="switchPanel('login')"
                @success="onRegisterSuccess"
              />
              <ResetPwd
                v-show="activePanel === 'reset-pwd'"
                :active="activePanel === 'reset-pwd'"
                @back="switchPanel('login')"
              />
            </div>
          </div>
        </div>

        <footer class="login-page-footer">© 2024 津点云平台 版权所有</footer>
      </div>
    </div>
  </div>
</template>

<style lang="scss">
@use './styles/login.scss';
</style>
