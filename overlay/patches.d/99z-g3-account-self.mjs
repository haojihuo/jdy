/**
 * 分文件补丁 · G3 账号自助（2026-12-19，功能缺口第 6 项）。幂等；marker 一律带 `jdy2-g3:`。排在 99m-f2-account 之后（改密页那几处锚点在 99m 打过之后仍然在）。
 *
 * 动了上游哪里：
 *   newcube/services/users-service/app/Domain/Auth/AuthService.php
 *        2 处：changePasswordWithCurrentPassword ——「不是强制改密就必须短信」改成「不是强制改密，而且短信通道能用，才必须短信」；
 *              核对旧密码前先过次数限制（App\Support\Jdy2\PasswordChangeFallback）。短信通道开了以后行为和原来一样。
 *   vueweb/src/views/user-center/change-password/composables/useChangePassword.ts
 *        4 处：读 GET /auth/sms/options，短信通道没开时改用「当前密码 + 新密码」；改完退出登录重新登录（和短信改密一样）
 *   vueweb/src/views/user-center/change-password/index.vue
 *        5 处：当前密码输入框、验证码按钮和输入框按上面的判断显示；没有短信时给一行说明；页尾加「退出所有设备」
 *   vueweb/src/views/login/index.vue
 *        1 处：「忘记密码」在没有短信通道时给明确指引（请企业管理员重置为初始密码），不做绕过身份校验的自助找回
 */
export default function g3AccountSelf({ newcube, vueweb, path, patch, patchReplaceAll }) {
  const swap = (file, marker, search, replacement, expect = 1) => patchReplaceAll({ file, marker, search, replacement, expect });

  if (newcube) {
    const auth = path.join(newcube, 'services/users-service/app/Domain/Auth/AuthService.php');
    swap(
      auth,
      'jdy2-g3: pwd without sms',
      "        if (! $user->must_change_password) {\n            ApiError::field('AUTH_PASSWORD_SMS_REQUIRED'",
      "        if (! $user->must_change_password && \\App\\Support\\Jdy2\\PasswordChangeFallback::smsReady()) { // jdy2-g3: pwd without sms\n            ApiError::field('AUTH_PASSWORD_SMS_REQUIRED'",
    );
    patch({
      file: auth,
      marker: 'jdy2-g3: pwd throttle',
      anchor: "        if (! Hash::check($currentPassword, $user->password)) {\n            ApiError::field('AUTH_PASSWORD_WRONG'",
      before: true,
      insert: '        \\App\\Support\\Jdy2\\PasswordChangeFallback::throttle($user, $currentPassword); // jdy2-g3: pwd throttle\n\n',
    });
    // 上游测试「平时改密要短信」是在短信可用的前提下成立的：测试里先把短信通道设成可用（smsbao 配好账号），原断言不变
    patch({
      file: path.join(newcube, 'services/users-service/tests/Feature/AuthChangePasswordTest.php'),
      marker: 'jdy2-g3: sms ready for this test',
      anchor: "    public function test_change_password_with_current_password_requires_must_change_flag(): void\n    {\n",
      insert: "        config(['sms.driver' => 'smsbao', 'sms.smsbao.user' => 'u', 'sms.smsbao.password' => 'p']); // jdy2-g3: sms ready for this test\n",
    });
  }

  if (!vueweb) return;
  const src = (p) => path.join(vueweb, 'src', p);

  // ---- 改密：没有短信时用当前密码 ----
  const cp = src('views/user-center/change-password/composables/useChangePassword.ts');
  patch({
    file: cp,
    marker: 'jdy2-g3: sms options import',
    anchor: "import { $t } from '@/locales';\n",
    insert: "import { fetchJdy2SmsOptions } from '@/service/api/jdy2-sms-auth'; // jdy2-g3: sms options import\n",
  });
  patch({
    file: cp,
    marker: 'jdy2-g3: use current password',
    anchor: '  const isForcedMode = computed(() => authStore.userInfo.mustChangePassword);\n',
    insert:
      '\n  // jdy2-g3: use current password —— 短信通道没开时，平时改密也用「当前密码 + 新密码」（后端同一判断，见 PasswordChangeFallback）\n' +
      '  const jdy2NoSms = ref(false);\n' +
      '  fetchJdy2SmsOptions()\n' +
      '    .then((o) => {\n' +
      '      jdy2NoSms.value = !o.channel_ready;\n' +
      '    })\n' +
      '    .catch(() => undefined);\n' +
      '  const jdy2UseCurrent = computed(() => isForcedMode.value || jdy2NoSms.value);\n',
  });
  swap(
    cp,
    'jdy2-g3: rules current',
    '    if (isForcedMode.value) {\n      base.currentPassword = formRules.pwd;\n',
    "    if (jdy2UseCurrent.value) { // jdy2-g3: rules current\n      base.currentPassword = isForcedMode.value ? formRules.pwd : [{ required: true, message: '请输入当前密码', trigger: 'blur' }];\n",
  );
  swap(
    cp,
    'jdy2-g3: send code guard',
    '    if (!model.value.phone || isCounting.value || sendingCode.value || isForcedMode.value) return;\n',
    '    if (!model.value.phone || isCounting.value || sendingCode.value || jdy2UseCurrent.value) return; // jdy2-g3: send code guard\n',
  );
  patch({
    file: cp,
    marker: 'jdy2-g3: submit by current',
    anchor: '      await fetchAuthChangePassword({\n',
    before: true,
    insert:
      '      // jdy2-g3: submit by current —— 没有短信：用当前密码改，改完和短信改密一样退出重新登录\n' +
      '      if (jdy2NoSms.value) {\n' +
      '        await fetchAuthChangePasswordByCurrent({\n' +
      '          current_password: model.value.currentPassword,\n' +
      '          password: model.value.password,\n' +
      '        });\n' +
      "        ElMessage.success('密码已修改，请用新密码重新登录');\n" +
      '        stop();\n' +
      '        await authStore.logout();\n' +
      '        return;\n' +
      '      }\n\n',
  });
  swap(
    cp,
    'jdy2-g3: expose',
    '    isForcedMode,\n    handleSendCode,\n',
    '    isForcedMode,\n    jdy2UseCurrent, // jdy2-g3: expose\n    jdy2NoSms,\n    handleSendCode,\n',
  );

  const page = src('views/user-center/change-password/index.vue');
  swap(
    page,
    'jdy2-g3: page refs',
    '  isForcedMode,\n  handleSendCode,\n',
    '  isForcedMode,\n  jdy2UseCurrent, // jdy2-g3: page refs\n  jdy2NoSms,\n  handleSendCode,\n',
  );
  patch({
    file: page,
    marker: 'jdy2-g3: logout all import',
    anchor: "import { useChangePassword } from './composables/useChangePassword';\n",
    insert: "import Jdy2LogoutAll from '@/views/user-center/my-login/jdy2-logout-all-card.vue'; // jdy2-g3: logout all import\n",
  });
  swap(
    page,
    'jdy2-g3: current field',
    '              <ElFormItem v-if="isForcedMode" label="当前密码" prop="currentPassword">\n',
    '              <ElFormItem v-if="jdy2UseCurrent" label="当前密码" prop="currentPassword" data-jdy2="jdy2-g3: current field">\n',
  );
  swap(
    page,
    'jdy2-g3: current placeholder',
    '                  placeholder="请输入当前密码（初始密码）"\n',
    "                  :placeholder=\"isForcedMode ? '请输入当前密码（初始密码）' : '请输入当前密码'\" data-jdy2=\"jdy2-g3: current placeholder\"\n",
  );
  swap(
    page,
    'jdy2-g3: code button',
    '                  <ElButton\n                    v-if="!isForcedMode"\n                    type="primary"\n                    :loading="sendingCode"\n',
    '                  <ElButton\n                    v-if="!jdy2UseCurrent"\n                    data-jdy2="jdy2-g3: code button"\n                    type="primary"\n                    :loading="sendingCode"\n',
  );
  swap(
    page,
    'jdy2-g3: code field',
    '              <ElFormItem v-if="!isForcedMode" label="验证码" prop="code">\n',
    '              <ElFormItem v-if="!jdy2UseCurrent" label="验证码" prop="code" data-jdy2="jdy2-g3: code field">\n',
  );
  patch({
    file: page,
    marker: 'jdy2-g3: no sms hint',
    anchor: '      <div class="change-password-page__content min-h-0 flex flex-col flex-1 overflow-y-auto">\n',
    before: true,
    insert:
      '      <ElAlert\n' +
      '        v-if="jdy2NoSms && !isForcedMode"\n' +
      '        data-jdy2="jdy2-g3: no sms hint"\n' +
      '        class="mb-16px"\n' +
      '        type="info"\n' +
      '        :closable="false"\n' +
      '        title="短信验证暂未开通，请输入当前密码来修改。忘记当前密码的，请联系企业管理员重置为初始密码。"\n' +
      '      />\n\n',
  });
  patch({
    file: page,
    marker: 'jdy2-g3: logout all card',
    anchor: '    <SecurityTipsCard />\n',
    insert: '    <Jdy2LogoutAll v-if="!isForcedMode" data-jdy2="jdy2-g3: logout all card" />\n',
  });

  // ---- 登录页「忘记密码」：没有短信时给明确指引 ----
  swap(
    src('views/login/index.vue'),
    'jdy2-g3: forgot guide',
    "  if (panel === 'reset-pwd' && !jdy2SmsOptions.value.sms_reset_password) {\n    ElMessage.info('找回密码暂未开放，请联系企业管理员重置密码');\n",
    "  if (panel === 'reset-pwd' && (!jdy2SmsOptions.value.sms_reset_password || !jdy2SmsOptions.value.channel_ready)) { // jdy2-g3: forgot guide\n" +
      "    ElMessage.info({\n" +
      "      message: '暂不支持短信找回密码。请联系企业管理员，在「内部组织」里把你的密码重置为初始密码，然后用手机号和初始密码登录，按提示设置新密码。',\n" +
      '      duration: 10000,\n' +
      '      showClose: true,\n' +
      '    });\n',
  );
}
