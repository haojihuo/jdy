/**
 * 99z-zz-send-key.mjs —— AI 对话输入框统一发送键：回车换行，Ctrl（苹果上 ⌘）+回车发送。幂等。
 *
 * 动了上游哪里：vueweb/src/views/form-print/editor/components/ai-requirement-chat-dialog.vue（打印模板 AI 需求对话框）
 *   4 处：onKeydown 改成 Ctrl/⌘+回车发送、回车不发；输入框占位去掉「按 Enter 发送」；脚本里加 isMacLike；输入框下加一行灰色提示。
 *
 * 2026-12-23 修正（旧版有两个问题）：
 *   1. 提示行用 patchReplaceAll 加，替换后的内容里还含有被查找的片段，永远判不出「已打过」，每跑一遍多一行。改用 patch（看标记）。
 *   2. 提示行在模板里直接用 navigator，Vue 编译成 _ctx.navigator，对话框一打开就报错。改用脚本里的 isMacLike。
 *   旧版打过的文件（一行或多行旧提示）会先清掉再加正确的一行。
 */
const HINT = /[ \t]*<!-- jdy2-send-key-hint -->\r?\n[ \t]*<div [^\n]*回车换行[^\n]*<\/div>\r?\n/g;

export default function sendKeyPatches(ctx) {
  const { vueweb, path, fs, patch, patchReplaceAll, checkOnly } = ctx;
  if (!vueweb) return;
  const file = path.join(vueweb, 'src/views/form-print/editor/components/ai-requirement-chat-dialog.vue');

  // 清掉旧版留下的提示行：用了 navigator 的，或重复的；正常的一行不动
  if (fs.existsSync(file)) {
    const text = fs.readFileSync(file, 'utf8');
    const hints = text.match(HINT) || [];
    if (hints.length > 1 || hints.some((h) => h.includes('navigator'))) {
      if (!checkOnly) fs.writeFileSync(file, text.replace(HINT, ''), 'utf8');
      console.log(`  + ${checkOnly ? '需要清掉' : '已清掉'}旧的发送键提示 ${hints.length} 行  ${file}`);
    }
  }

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
  patch({
    file,
    marker: 'const isMacLike = ',
    anchor: "import { listSubformContainers } from '../utils/subform-containers';\n\n",
    insert:
      '// 模板里不能直接用 navigator（Vue 模板只认白名单全局量，会变成 _ctx.navigator 而报错），放到脚本里算\n' +
      "const isMacLike = typeof navigator !== 'undefined' && /Mac|iPhone|iPad/i.test(navigator.platform || navigator.userAgent);\n\n",
  });
  patch({
    file,
    marker: 'jdy2-send-key-hint',
    anchor: '          resize="none"\n          @keydown="onKeydown"\n        />\n',
    insert:
      '        <!-- jdy2-send-key-hint -->\n' +
      '        <div style="font-size: 12px; color: #a8abb2; text-align: right">{{ isMacLike ? \'回车换行，⌘/Ctrl+回车发送\' : \'回车换行，Ctrl+回车发送\' }}</div>\n',
  });
}
