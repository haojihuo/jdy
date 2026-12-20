#!/usr/bin/env python3
"""R3 前端：AI 问数、教程问答页加「对话记忆」入口（最小增量）。用法 patch_r3_fe.py <vueweb/src 根目录>。"""
import sys
root = sys.argv[1].rstrip('/')
def once(s, a, b, tag):
    c = s.count(a)
    if c != 1:
        sys.exit(f'{tag}: expected 1 match, got {c}: {a[:70]!r}')
    return s.replace(a, b)
def edit(rel, fn):
    p = f'{root}/{rel}'
    s = open(p, encoding='utf-8').read()
    n = fn(s)
    open(p, 'w', encoding='utf-8').write(n)
    print('patched', rel)

def insight(s):
    t = 'insight'
    s = once(s, "  ElOption,\n  ElSelect,\n  ElTooltip,\n} from 'element-plus';\nimport { ChatLineRound, Delete, Expand, Fold, Loading, Refresh } from '@element-plus/icons-vue';\n",
             "  ElOption,\n  ElPopover,\n  ElSelect,\n  ElTooltip,\n} from 'element-plus';\nimport { ChatLineRound, Collection, Delete, Expand, Fold, Loading, Refresh } from '@element-plus/icons-vue';\n"
             "import DockContext from '@/views/ai-studio/modules/dock/dock-context.vue';\n", t)
    s = once(s, "const sending = ref(false);\n",
             "const sending = ref(false);\n/** R3：「对话记忆」弹层每次打开、每答完一问就重取 */\nconst memoKey = ref(0);\nwatch(sending, (now, before) => {\n  if (before && !now) memoKey.value += 1;\n});\n", t)
    s = once(s, "        <ElTooltip v-if=\"sessionId\" content=\"刷新会话\" placement=\"bottom\">\n",
             "        <ElPopover v-if=\"sessionId\" placement=\"bottom-end\" :width=\"400\" trigger=\"click\" @show=\"memoKey += 1\">\n"
             "          <template #reference>\n"
             "            <button type=\"button\" class=\"ai-icon-btn\" aria-label=\"对话记忆\" title=\"对话记忆：AI 记得这个对话的什么\">\n"
             "              <ElIcon :size=\"17\"><Collection /></ElIcon>\n"
             "            </button>\n"
             "          </template>\n"
             "          <div class=\"max-h-70vh overflow-y-auto\">\n"
             "            <div class=\"mb-2 text-14px font-600\">对话记忆</div>\n"
             "            <DockContext kind=\"insight\" :session-id=\"sessionId ?? 0\" :busy=\"sending\" :refresh-key=\"memoKey\" />\n"
             "          </div>\n"
             "        </ElPopover>\n"
             "        <ElTooltip v-if=\"sessionId\" content=\"刷新会话\" placement=\"bottom\">\n", t)
    return s
edit('views/ai-insight/index.vue', insight)

def guide(s):
    t = 'guide'
    s = once(s, "import { ElIcon, ElMessage } from 'element-plus';\nimport { UploadFilled } from '@element-plus/icons-vue';\n",
             "import { ElIcon, ElMessage, ElPopover } from 'element-plus';\nimport { Collection, UploadFilled } from '@element-plus/icons-vue';\n"
             "import DockContext from '@/views/ai-studio/modules/dock/dock-context.vue';\n", t)
    s = once(s, "const reviewing = ref(false);\n",
             "const reviewing = ref(false);\n/** R3：「对话记忆」弹层每次打开、每答完一问就重取 */\nconst memoKey = ref(0);\nwatch(sending, (now, before) => {\n  if (before && !now) memoKey.value += 1;\n});\n", t)
    s = once(s, "        <header v-if=\"turns.length\" class=\"guide-chat__title\">{{ currentTitle }}</header>\n",
             "        <header v-if=\"turns.length\" class=\"guide-chat__title flex items-center gap-2\">\n"
             "          <span class=\"min-w-0 flex-1 truncate\">{{ currentTitle }}</span>\n"
             "          <ElPopover v-if=\"sessionId\" placement=\"bottom-end\" :width=\"400\" trigger=\"click\" @show=\"memoKey += 1\">\n"
             "            <template #reference>\n"
             "              <button type=\"button\" class=\"guide-chat__memo\" aria-label=\"对话记忆\" title=\"对话记忆：AI 记得这个对话的什么\">\n"
             "                <ElIcon :size=\"15\"><Collection /></ElIcon><span>对话记忆</span>\n"
             "              </button>\n"
             "            </template>\n"
             "            <div class=\"max-h-70vh overflow-y-auto\">\n"
             "              <DockContext kind=\"guide\" :session-id=\"sessionId ?? 0\" :busy=\"sending\" :refresh-key=\"memoKey\" />\n"
             "            </div>\n"
             "          </ElPopover>\n"
             "        </header>\n", t)
    s = once(s, ".guide-chat__title {\n",
             ".guide-chat__memo {\n  display: inline-flex;\n  flex: none;\n  align-items: center;\n  gap: 4px;\n  padding: 2px 8px;\n  font-size: 12px;\n  font-weight: 400;\n"
             "  color: var(--el-text-color-secondary);\n  cursor: pointer;\n  border: 1px solid var(--el-border-color-lighter);\n  border-radius: 4px;\n  background: var(--el-bg-color);\n\n"
             "  &:hover {\n    color: var(--el-color-primary);\n  }\n}\n\n.guide-chat__title {\n", t)
    return s
edit('views/platform-manage/guide-chat/index.vue', guide)
