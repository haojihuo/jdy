/**
 * 分文件补丁 · 公众号「模板消息」先不做，页面上隐藏（2026-12-23）
 *   src/views/user-center/wechat-service/ 下 wechat-push/dialog.vue、wechat-push/page.vue、wechat-config/page.vue
 * 开关在 wechat-features.ts（overlay 直接复制）。排在 99s-weixin-bind-fe 之后。跑几遍结果一样。
 */
const OPS = [
  {
    "file": "src/views/user-center/wechat-service/wechat-push/dialog.vue",
    "search": "import StandardDialog from '@/components/common/standard-dialog.vue';\n",
    "replacement": "import StandardDialog from '@/components/common/standard-dialog.vue';\nimport { WECHAT_TEMPLATE_MESSAGE_VISIBLE } from '../wechat-features';\n"
  },
  {
    "file": "src/views/user-center/wechat-service/wechat-push/dialog.vue",
    "search": "const recipientKeyword = ref('');\n",
    "replacement": "const recipientKeyword = ref('');\n/** 打开的是以前的模板消息记录：模板消息隐藏后，这一项仍要显示，不然选中项是空的 */\nconst openedAsTemplate = ref(false);\n"
  },
  {
    "file": "src/views/user-center/wechat-service/wechat-push/dialog.vue",
    "search": "  } else {\n    emit('search-recipients', '');",
    "replacement": "  } else {\n    openedAsTemplate.value = formModel.value.pushMode === 'template';\n    emit('search-recipients', '');"
  },
  {
    "file": "src/views/user-center/wechat-service/wechat-push/dialog.vue",
    "search": "                <ElRadio value=\"template\">模板消息(使用订单完成通知模板)</ElRadio>\n",
    "replacement": "                <ElRadio v-if=\"WECHAT_TEMPLATE_MESSAGE_VISIBLE\" value=\"template\">模板消息(使用订单完成通知模板)</ElRadio>\n                <ElRadio v-else-if=\"openedAsTemplate\" value=\"template\">模板消息（以前的记录）</ElRadio>\n"
  },
  {
    "file": "src/views/user-center/wechat-service/wechat-push/dialog.vue",
    "search": "超时用户已禁用勾选，可改用模板消息。",
    "replacement": "超时用户已禁用勾选{{ WECHAT_TEMPLATE_MESSAGE_VISIBLE ? '，可改用模板消息' : '' }}。"
  },
  {
    "file": "src/views/user-center/wechat-service/wechat-push/dialog.vue",
    "search": "              <p v-else class=\"wechat-push-dialog-form__mode-tip\">\n",
    "replacement": "              <p v-else-if=\"WECHAT_TEMPLATE_MESSAGE_VISIBLE\" class=\"wechat-push-dialog-form__mode-tip\">\n"
  },
  {
    "file": "src/views/user-center/wechat-service/wechat-push/page.vue",
    "search": "import { useWechatEditAccess } from '../use-wechat-access';\n",
    "replacement": "import { useWechatEditAccess } from '../use-wechat-access';\nimport { WECHAT_TEMPLATE_MESSAGE_VISIBLE } from '../wechat-features';\n"
  },
  {
    "file": "src/views/user-center/wechat-service/wechat-push/page.vue",
    "search": "                v-if=\"row.status !== 'processing'\"\n",
    "replacement": "                v-if=\"row.status !== 'processing' && (WECHAT_TEMPLATE_MESSAGE_VISIBLE || row.pushMode !== 'template')\"\n"
  },
  {
    "file": "src/views/user-center/wechat-service/wechat-config/page.vue",
    "search": "import { useWechatEditAccess } from '../use-wechat-access';\n",
    "replacement": "import { useWechatEditAccess } from '../use-wechat-access';\nimport { WECHAT_TEMPLATE_MESSAGE_VISIBLE } from '../wechat-features';\n"
  },
  {
    "file": "src/views/user-center/wechat-service/wechat-config/page.vue",
    "search": "      msg_template_id: form.messageTemplateId.trim() || null,\n",
    "replacement": "      // 隐藏时不传，后台存着的模板 ID 原样保留\n      ...(WECHAT_TEMPLATE_MESSAGE_VISIBLE ? { msg_template_id: form.messageTemplateId.trim() || null } : {}),\n"
  },
  {
    "file": "src/views/user-center/wechat-service/wechat-config/page.vue",
    "search": "<ElFormItem :label=\"t.templateId\" prop=\"messageTemplateId\">",
    "replacement": "<ElFormItem v-if=\"WECHAT_TEMPLATE_MESSAGE_VISIBLE\" :label=\"t.templateId\" prop=\"messageTemplateId\">"
  },
  {
    "file": "src/views/user-center/wechat-service/wechat-config/page.vue",
    "search": "      <ElFormItem label=\" \">\n        <ElAlert type=\"info\" :closable=\"false\" show-icon :title=\"t.templateTip\" />",
    "replacement": "      <ElFormItem v-if=\"WECHAT_TEMPLATE_MESSAGE_VISIBLE\" label=\" \">\n        <ElAlert type=\"info\" :closable=\"false\" show-icon :title=\"t.templateTip\" />"
  }
];

export default function wechatTemplateHide({ vueweb, path, fs, patchReplaceAll }) {
  if (!vueweb) return;
  for (const op of OPS) {
    const file = path.join(vueweb, op.file);
    // 替换后的文字里仍可能含原片段，先看打过没有
    if (fs.existsSync(file) && fs.readFileSync(file, 'utf8').includes(op.replacement)) continue;
    patchReplaceAll({ ...op, file, marker: op.replacement, expect: 1 });
  }
}
