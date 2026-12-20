/**
 * 99z-zz-send-key.mjs —— AI 对话输入框统一发送键：回车换行，Ctrl（苹果上 ⌘）+回车发送。幂等。
 *
 * 动了上游哪里：vueweb/src/views/form-print/editor/components/ai-requirement-chat-dialog.vue（打印模板 AI 需求对话框）
 *   3 处：onKeydown 改成 Ctrl/⌘+回车发送、回车不发；输入框占位去掉「按 Enter 发送」；输入框下加一行灰色提示。
 */
export default function sendKeyPatches(ctx) {
  const { vueweb, path, patchReplaceAll } = ctx;
  if (!vueweb) return;
  const file = path.join(vueweb, 'src/views/form-print/editor/components/ai-requirement-chat-dialog.vue');
  patchReplaceAll({
    file,
    marker: 'jdy2-send-key-patched',
    search: "  if (e.key === 'Enter' && !e.shiftKey) {\n    e.preventDefault();\n    onSend();\n  }\n}",
    replacement:
      "  // jdy2-send-key-patched：回车换行；Ctrl（苹果上 ⌘）+回车发送；输入法拼字时不发\n" +
      "  if (e.key !== 'Enter' || e.isComposing || e.keyCode === 229) return;\n" +
      "  if ((e.ctrlKey || e.metaKey) && !e.shiftKey && !e.altKey) {\n    e.preventDefault();\n    onSend();\n  }\n}",
    expect: 1,
  });
  patchReplaceAll({
    file,
    marker: '帮我做个打印模板"',
    search: '帮我做个打印模板，按 Enter 发送"',
    replacement: '帮我做个打印模板"',
    expect: 1,
  });
  patchReplaceAll({
    file,
    marker: 'jdy2-send-key-hint',
    search: '          resize="none"\n          @keydown="onKeydown"\n        />\n',
    replacement:
      '          resize="none"\n          @keydown="onKeydown"\n        />\n' +
      '        <!-- jdy2-send-key-hint -->\n' +
      '        <div style="font-size: 12px; color: #a8abb2; text-align: right">{{ /Mac|iPhone|iPad/i.test(navigator.platform || navigator.userAgent) ? \'回车换行，⌘/Ctrl+回车发送\' : \'回车换行，Ctrl+回车发送\' }}</div>\n',
    expect: 1,
  });
}
