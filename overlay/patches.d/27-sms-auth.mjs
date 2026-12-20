/**
 * 27-sms-auth.mjs —— SL 包（短信验证码登录 / 短信找回密码）的上游锚点补丁。
 * 契约见 overlay/patch-upstream.mjs「分文件补丁」一节；交接单 product/mobile-handoff/SL.md。
 *
 * 功能全部在 overlay 新文件里，这里只做「挂上去」：
 *   newcube/backend/bootstrap/providers.php                    +1 行：注册网关 Jdy2SmsAuthServiceProvider（5 条公开路由）
 *   newcube/services/users-service/bootstrap/providers.php     +1 行：注册 users-service Jdy2SmsAuthServiceProvider
 *   newcube/services/users-service/app/Domain/Auth/SmsBaoSender.php  2 处：应用日志里的手机号改成掩码（XS / RS P1-1）
 *   vueweb/src/views/login/index.vue                           「短信登录」页签 + 组件；忘记密码入口按服务器开关
 *   vueweb/src/views/login/modules/reset-pwd.vue                找回密码改走 /auth/sms/code + /auth/sms/reset-password
 * marker 一律 `jdy2-sl:` 前缀；幂等（marker 在即跳过）。providers.php 的锚点和其它包是同一行，都是「插在锚点后面」。
 */
export default function smsAuthPatches({ newcube, vueweb, path, patch, patchReplaceAll }) {
  if (newcube) {
    patch({
      file: path.join(newcube, 'backend', 'bootstrap/providers.php'),
      marker: 'jdy2-sl: sms auth provider',
      anchor: 'App\\Providers\\AppServiceProvider::class,',
      insert: '\n    App\\Providers\\Jdy2SmsAuthServiceProvider::class, // jdy2-sl: sms auth provider',
    });
    patch({
      file: path.join(newcube, 'services', 'users-service', 'bootstrap/providers.php'),
      marker: 'jdy2-sl: sms auth provider',
      anchor: 'App\\Providers\\AppServiceProvider::class,',
      insert: '\n    App\\Providers\\Jdy2SmsAuthServiceProvider::class, // jdy2-sl: sms auth provider',
    });
    // XS（RS P1-1）：上游短信宝发送器在 HTTP 失败 / 短信宝拒绝时把完整手机号写进应用日志，短信登录复用这个发送器，改成只留前 3 后 4
    patchReplaceAll({
      file: path.join(newcube, 'services', 'users-service', 'app/Domain/Auth/SmsBaoSender.php'),
      marker: 'jdy2-sl: mask mobile',
      search: "'mobile' => $mobile,",
      replacement: "'mobile' => substr($mobile, 0, 3).'****'.substr($mobile, -4), // jdy2-sl: mask mobile",
      expect: 2,
    });
    // 短信宝报备的验证码模板（2026-12-10 运营定）：「【签名】您的验证码是：{code}，有效期{time}分钟。…」
    // 正文必须和短信宝后台报备的模板一字不差，否则会被拦截。注册 / 短信登录 / 找回密码共用这一条。
    patchReplaceAll({
      file: path.join(newcube, 'services', 'users-service', 'app/Domain/Auth/SmsBaoSender.php'),
      marker: 'jdy2-sl: sms template',
      search: "'【%s】您的验证码为%s，有效期%d分钟。请勿泄露给他人，如非本人操作请忽略本短信。',",
      replacement: "'【%s】您的验证码是：%s，有效期%d分钟。请勿泄露给他人，如非本人操作请忽略本短信。', // jdy2-sl: sms template",
      expect: 1,
    });
  }

  if (!vueweb) return;
  const login = path.join(vueweb, 'src/views/login/index.vue');
  const reset = path.join(vueweb, 'src/views/login/modules/reset-pwd.vue');

  // ---------- 登录页 index.vue ----------
  patch({
    file: login,
    marker: 'jdy2-sl: imports',
    anchor: "import ResetPwd from './modules/reset-pwd.vue';",
    insert:
      "\nimport { ElMessage } from 'element-plus'; // jdy2-sl: imports\n" +
      "import { type Jdy2SmsOptions, fetchJdy2SmsOptions } from '@/service/api/jdy2-sms-auth';\n" +
      "import Jdy2SmsLogin from './modules/jdy2-sms-login.vue';",
  });
  patchReplaceAll({
    file: login,
    marker: "'sms'; // jdy2-sl: panel",
    search: "type ActivePanel = 'login' | 'code' | 'register' | 'reset-pwd';",
    replacement: "type ActivePanel = 'login' | 'code' | 'register' | 'reset-pwd' | 'sms'; // jdy2-sl: panel",
    expect: 1,
  });
  // 开关来自 GET /auth/sms/options（users-service 的 JDY2_SMS_LOGIN / JDY2_SMS_RESET_PASSWORD）；取不到按全关
  patch({
    file: login,
    marker: 'jdy2-sl: options',
    anchor: 'const activePanel = ref<ActivePanel>(resolveInitialPanel(props.module));',
    insert:
      '\n// jdy2-sl: options\n' +
      'const jdy2SmsOptions = ref<Pick<Jdy2SmsOptions, \'sms_login\' | \'sms_reset_password\' | \'channel_ready\'>>({\n' +
      '  sms_login: false,\n' +
      '  sms_reset_password: false,\n' +
      '  channel_ready: false,\n' +
      '});\n' +
      "const jdy2SmsStep = ref<'form' | 'company'>('form');\n" +
      'fetchJdy2SmsOptions()\n' +
      '  .then((o) => {\n' +
      '    jdy2SmsOptions.value = o;\n' +
      '  })\n' +
      '  .catch(() => undefined);',
  });
  patchReplaceAll({
    file: login,
    marker: "jdy2SmsStep.value === 'form')) && isPwdCredentialsStep.value, // jdy2-sl: tabs",
    search: "(activePanel.value === 'login' || activePanel.value === 'code') && isPwdCredentialsStep.value,",
    replacement:
      "(activePanel.value === 'login' || activePanel.value === 'code' || (activePanel.value === 'sms' && jdy2SmsStep.value === 'form')) && isPwdCredentialsStep.value, // jdy2-sl: tabs",
    expect: 1,
  });
  patch({
    file: login,
    marker: 'jdy2-sl: forgot gate',
    anchor: "function onPwdSwitchPanel(panel: 'register' | 'reset-pwd') {",
    insert:
      '\n  // jdy2-sl: forgot gate —— 找回密码没开时不进面板，直接提示\n' +
      "  if (panel === 'reset-pwd' && !jdy2SmsOptions.value.sms_reset_password) {\n" +
      "    ElMessage.info('找回密码暂未开放，请联系企业管理员重置密码');\n" +
      '    return;\n' +
      '  }',
  });
  patch({
    file: login,
    marker: 'jdy2-sl: sms tab',
    anchor: '                扫码登录\n              </button>',
    insert:
      '\n              <!-- jdy2-sl: sms tab -->\n' +
      '              <button\n' +
      '                v-if="jdy2SmsOptions.sms_login"\n' +
      '                type="button"\n' +
      '                class="login-tab"\n' +
      "                :class=\"{ active: activePanel === 'sms' }\"\n" +
      "                @click=\"switchPanel('sms')\"\n" +
      '              >\n' +
      '                短信登录\n' +
      '              </button>',
  });
  patch({
    file: login,
    marker: 'jdy2-sl: sms panel',
    anchor: `<CodeLogin v-show="activePanel === 'code'" :active="activePanel === 'code'" />`,
    insert:
      '\n              <!-- jdy2-sl: sms panel -->\n' +
      '              <Jdy2SmsLogin\n' +
      '                v-if="jdy2SmsOptions.sms_login"\n' +
      "                v-show=\"activePanel === 'sms'\"\n" +
      "                :active=\"activePanel === 'sms'\"\n" +
      '                :channel-ready="jdy2SmsOptions.channel_ready"\n' +
      '                @step-change="jdy2SmsStep = $event"\n' +
      '              />',
  });

  // ---------- 找回密码 reset-pwd.vue：换成 SL 的接口（上游 /auth/reset-password 仍由网关 AUTH_PUBLIC_SMS_FLOWS 关着） ----------
  patchReplaceAll({
    file: reset,
    marker: 'jdy2-sl: sms reset api',
    search: "import { fetchAuthResetPassword } from '@/service/api/auth';",
    replacement:
      "import { fetchJdy2SmsResetPassword as fetchAuthResetPassword } from '@/service/api/jdy2-sms-auth'; // jdy2-sl: sms reset api",
    expect: 1,
  });
  patchReplaceAll({
    file: reset,
    marker: 'jdy2-sl: sms reset captcha',
    search: "import { useCaptcha } from '@/hooks/business/captcha';",
    replacement:
      "import { useJdy2SmsCaptcha as useCaptcha } from '@/hooks/business/jdy2-sms-captcha'; // jdy2-sl: sms reset captcha",
    expect: 1,
  });
  patchReplaceAll({
    file: reset,
    marker: 'jdy2-sl: attempts code',
    search: "return data?.code === 'AUTH_SMS_ATTEMPTS_EXCEEDED';",
    replacement:
      "return data?.code === 'AUTH_SMS_ATTEMPTS_EXCEEDED' || data?.code === 'SMS_CODE_ATTEMPTS_EXCEEDED'; // jdy2-sl: attempts code",
    expect: 1,
  });
}
