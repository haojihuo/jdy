/**
 * 99s-weixin-bind-fe.mjs —— 手机端入口与公众号绑定向导（契约 product/31，G2 电脑端）的前端锚点补丁。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用：export default function (ctx)。只动 vueweb；marker 一律带 `jdy2-wxbind:` 前缀；
 * 第二遍「已打过」（幂等）；找不到锚点记失败，整次退出码 1。排在 70（改 wechat-config/dialog.vue）和 80（改顶栏）之后，互不重叠。
 *
 * 动了上游哪里（vueweb/src 下）：
 *   layouts/modules/global-header/index.vue              消息铃左边加手机图标「手机端入口」
 *   views/user-center/wechat-service/index.vue           第一个页签「手机端入口」（默认打开）；「微信配置」改名「高级设置」挪到最后；
 *                                                        顶栏点「绑定公众号」时切回第一个页签
 *   views/user-center/wechat-service/wechat-config/page.vue
 *                                                        后台不再回传密码：留空 = 不变；换了 AppID 必须重填密码；
 *                                                        消息模板、令牌改为选填；AppID / AppSecret 的叫法和微信开发者平台一致，并写明去哪里拿
 *   service/api/weixin.ts                                WeixinConfigDto 加 appsecret_set，appsecret 改为可不返回
 * 引用的新文件（overlay 直接复制）：components/mobile-entry/**、views/user-center/wechat-service/mobile-entry/**、service/api/weixin-bind.ts。
 */
export default function weixinBindFrontendPatches(ctx) {
  const { vueweb, path, patch, patchReplaceAll } = ctx;
  if (!vueweb) return;
  const src = (rel) => path.join(vueweb, 'src', rel);
  const L = (...lines) => lines.join('\n');

  // ---------- 顶栏 ----------
  const header = src('layouts/modules/global-header/index.vue');
  patch({
    file: header,
    marker: 'jdy2-wxbind: header import',
    anchor: "import MessageBell from '@/views/message-service/message-bell.vue';\n",
    before: true,
    insert:
      "import MobileEntryButton from '@/components/mobile-entry/mobile-entry-button.vue'; // jdy2-wxbind: header import\n",
  });
  patch({
    file: header,
    marker: 'jdy2-wxbind: header button',
    anchor: '      <MessageBell />\n',
    before: true,
    insert: L(
      '      <!-- jdy2-wxbind: header button 手机端入口，窄屏（本来就在用手机）不显示 -->',
      '      <MobileEntryButton v-if="!appStore.isMobile" />',
      '',
    ),
  });

  // ---------- 微信服务页签 ----------
  const service = src('views/user-center/wechat-service/index.vue');
  patchReplaceAll({
    file: service,
    marker: 'jdy2-wxbind: watch import',
    search:
      "import { type Component, computed, defineComponent, onMounted, provide, ref } from 'vue';\n",
    replacement: L(
      '// jdy2-wxbind: watch import',
      "import { type Component, computed, defineComponent, onMounted, provide, ref, watch } from 'vue';",
      '',
    ),
    expect: 1,
  });
  patch({
    file: service,
    marker: 'jdy2-wxbind: tab import',
    anchor: "import { wechatEditAccessKey } from './use-wechat-access';\n",
    insert: L(
      "import { bindGuideRequest } from '@/components/mobile-entry/h5-entry'; // jdy2-wxbind: tab import",
      "import MobileEntry from './mobile-entry/page.vue';",
      '',
    ),
  });
  patch({
    file: service,
    marker: 'jdy2-wxbind: tab key',
    anchor: 'type WechatTabKey =\n',
    insert: "  | 'entry' // jdy2-wxbind: tab key\n",
  });
  patchReplaceAll({
    file: service,
    marker: 'jdy2-wxbind: first tab',
    search: "  { key: 'config', label: '微信配置', component: WechatConfig },\n",
    replacement:
      "  { key: 'entry', label: '手机端入口', component: MobileEntry }, // jdy2-wxbind: first tab\n",
    expect: 1,
  });
  patch({
    file: service,
    marker: 'jdy2-wxbind: last tab',
    anchor: "  { key: 'domain-verify', label: '域名校验', component: WechatDomainVerify },\n",
    insert:
      "  { key: 'config', label: '高级设置', component: WechatConfig }, // jdy2-wxbind: last tab\n",
  });
  patchReplaceAll({
    file: service,
    marker: 'jdy2-wxbind: default tab',
    search: "    const activeTab = ref<WechatTabKey>('config');\n",
    replacement: L(
      "    const activeTab = ref<WechatTabKey>('entry'); // jdy2-wxbind: default tab",
      '    // 顶栏点「绑定公众号」时页面可能已经开着、停在别的页签',
      '    watch(bindGuideRequest, () => {',
      "      activeTab.value = 'entry';",
      '    });',
      '',
    ),
    expect: 1,
  });

  // ---------- 高级设置 ----------
  const api = src('service/api/weixin.ts');
  patchReplaceAll({
    file: api,
    marker: 'jdy2-wxbind: appsecret_set',
    search: L('  appid: string | null;', '  appsecret: string | null;', '  token: string | null;', ''),
    replacement: L(
      '  appid: string | null;',
      '  /** jdy2-wxbind: appsecret_set —— 后台只说有没有存过，不回传密码 */',
      '  appsecret_set?: boolean;',
      '  token?: string | null;',
      '',
    ),
    expect: 1,
  });

  const config = src('views/user-center/wechat-service/wechat-config/page.vue');
  patchReplaceAll({
    file: config,
    marker: 'jdy2-wxbind: vue import',
    search: "import { onMounted, reactive, ref } from 'vue';\n",
    replacement:
      "import { computed, onMounted, reactive, ref } from 'vue'; // jdy2-wxbind: vue import\n",
    expect: 1,
  });
  patchReplaceAll({
    file: config,
    marker: 'jdy2-wxbind: secret keep',
    search: L(
      'const formRules: FormRules<WechatConfigForm> = {',
      "  token: [{ required: true, message: t.tokenRequired, trigger: 'blur' }],",
      "  appId: [{ required: true, message: t.appIdRequired, trigger: 'blur' }],",
      "  appSecret: [{ required: true, message: t.appSecretRequired, trigger: 'blur' }],",
      "  messageTemplateId: [{ required: true, message: t.templateIdRequired, trigger: 'blur' }],",
      '};',
      '',
    ),
    replacement: L(
      '/** jdy2-wxbind: secret keep —— 密码已经存过、AppID 也没换时，留空就是不变 */',
      'const keepSecret = computed(',
      '  () =>',
      '    Boolean(snapshot.value?.appsecret_set) &&',
      "    form.appId.trim() === (snapshot.value?.appid ?? ''),",
      ');',
      '',
      'const formRules: FormRules<WechatConfigForm> = {',
      "  appId: [{ required: true, message: '请填写 AppID', trigger: 'blur' }],",
      '  appSecret: [',
      '    {',
      '      validator: (_rule, value, callback) => {',
      "        if (String(value ?? '').trim() || keepSecret.value) callback();",
      '        else if (snapshot.value?.appsecret_set) {',
      "          callback(new Error('换了 AppID，AppSecret 也要重新填'));",
      "        } else callback(new Error('请填写 AppSecret'));",
      '      },',
      "      trigger: 'blur',",
      '    },',
      '  ],',
      '};',
      '',
    ),
    expect: 1,
  });
  patchReplaceAll({
    file: config,
    marker: 'jdy2-wxbind: copy cleanup',
    search: L(
      "  tokenRequired: '\\u8BF7\\u8F93\\u5165 TOKEN',",
      "  appIdRequired: '\\u8BF7\\u8F93\\u5165 APPID',",
      "  appSecretRequired: '\\u8BF7\\u8F93\\u5165 APPSECRET',",
      "  templateIdRequired: '\\u8BF7\\u8F93\\u5165\\u6D88\\u606F\\u6A21\\u677FID',",
      '',
    ),
    replacement: '  // jdy2-wxbind: copy cleanup —— 令牌、消息模板改为选填，原来的必填提示不用了\n',
    expect: 1,
  });
  patchReplaceAll({
    file: config,
    marker: 'jdy2-wxbind: secret blank',
    search: "  form.appSecret = dto.appsecret ?? '';\n",
    replacement: "  form.appSecret = ''; // jdy2-wxbind: secret blank 后台不回传，存过也显示为空\n",
    expect: 1,
  });
  patchReplaceAll({
    file: config,
    marker: 'jdy2-wxbind: secret omit',
    search: L(
      '      appid: form.appId.trim(),',
      '      appsecret: form.appSecret.trim(),',
      '      msg_template_id: form.messageTemplateId.trim(),',
      '',
    ),
    replacement: L(
      '      appid: form.appId.trim(),',
      '      // jdy2-wxbind: secret omit 留空就不传这个字段',
      '      ...(form.appSecret.trim() ? { appsecret: form.appSecret.trim() } : {}),',
      '      msg_template_id: form.messageTemplateId.trim() || null,',
      '',
    ),
    expect: 1,
  });
  patchReplaceAll({
    file: config,
    marker: 'jdy2-wxbind: token omit',
    search: '      token: form.token.trim(),\n',
    replacement: L(
      '      // jdy2-wxbind: token omit 后台没给令牌、用户也没填时不传，免得把存着的清掉',
      '      ...(form.token.trim() || snapshot.value?.token ? { token: form.token.trim() } : {}),',
      '',
    ),
    expect: 1,
  });
  patchReplaceAll({
    file: config,
    marker: 'jdy2-wxbind: config fields',
    search: L(
      '      <ElFormItem label="TOKEN" prop="token" required>',
      '        <ElInput v-model="form.token" placeholder="TOKEN" />',
      '      </ElFormItem>',
      '',
      '      <ElFormItem label="APPID" prop="appId" required>',
      '        <ElInput v-model="form.appId" placeholder="APPID" />',
      '      </ElFormItem>',
      '',
      '      <ElFormItem label="APPSECRET" prop="appSecret" required>',
      '        <ElInput v-model="form.appSecret" placeholder="APPSECRET" show-password />',
      '      </ElFormItem>',
      '',
      '      <ElFormItem :label="t.templateId" prop="messageTemplateId" required>',
      '        <ElInput v-model="form.messageTemplateId" :placeholder="t.templateId" />',
      '      </ElFormItem>',
      '',
    ),
    replacement: L(
      '      <!-- jdy2-wxbind: config fields 叫法和微信开发者平台一致；只有 AppID 和 AppSecret 必填 -->',
      '      <ElFormItem label="令牌(Token)" prop="token">',
      '        <ElInput v-model="form.token" placeholder="选填，接收公众号消息时才用" />',
      '      </ElFormItem>',
      '',
      '      <ElFormItem label="AppID" prop="appId" required>',
      '        <ElInput v-model="form.appId" placeholder="wx 开头的 18 位" />',
      '      </ElFormItem>',
      '',
      '      <ElFormItem label="AppSecret" prop="appSecret" :required="!keepSecret">',
      '        <ElInput',
      '          v-model="form.appSecret"',
      '          :placeholder="keepSecret ? \'已经保存过，不改就留空\' : \'32 位字母和数字\'"',
      '          autocomplete="new-password"',
      '          show-password',
      '        />',
      '      </ElFormItem>',
      '',
      '      <ElFormItem :label="t.templateId" prop="messageTemplateId">',
      '        <ElInput v-model="form.messageTemplateId" placeholder="选填，要发模板消息时才用" />',
      '      </ElFormItem>',
      '',
    ),
    expect: 1,
  });
  patch({
    file: config,
    marker: 'jdy2-wxbind: where tip',
    anchor: '      <ElFormItem :label="t.templateId" prop="messageTemplateId">\n',
    before: true,
    insert: L(
      '      <!-- jdy2-wxbind: where tip 去哪里拿 -->',
      '      <ElFormItem label=" ">',
      '        <ElAlert',
      '          type="info"',
      '          :closable="false"',
      '          show-icon',
      '          title="AppID 和 AppSecret 在微信开发者平台（developers.weixin.qq.com）的「我的业务 → 服务号 → 基础信息」里。第一次弄的话，建议回到「手机端入口」点「开始绑定公众号」，有图一步一步带着做。"',
      '        />',
      '      </ElFormItem>',
      '',
      '',
    ),
  });
  patchReplaceAll({
    file: config,
    marker: 'jdy2-wxbind: label width',
    search: '      label-width="110px"\n',
    replacement: L(
      '      data-jdy2="jdy2-wxbind: label width"',
      '      label-width="170px"',
      '',
    ),
    expect: 1,
  });
  // 换了开发者信息，自动登录会停：当场告诉用户去哪里接着弄
  patchReplaceAll({
    file: config,
    marker: 'jdy2-wxbind: recheck tip',
    search: L('    applyConfig(dto);', '    ElMessage.success(t.saveOk);', ''),
    replacement: L(
      '    // jdy2-wxbind: recheck tip',
      '    const credentialsChanged =',
      "      Boolean(form.appSecret.trim()) || form.appId.trim() !== (snapshot.value?.appid ?? '');",
      '    applyConfig(dto);',
      '    if (credentialsChanged) {',
      '      ElMessage.warning({',
      "        message: '已保存。AppID 或 AppSecret 变了，请到「手机端入口」接着绑定，重新检查一遍',",
      '        duration: 8000,',
      '      });',
      '    } else ElMessage.success(t.saveOk);',
      '',
    ),
    expect: 1,
  });
}
