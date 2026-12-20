/**
 * 99z-rich-text-safe.mjs —— 富文本存储型脚本漏洞（product/fix-handoff/XA-富文本.md，S05-03）。可重复执行。
 *
 *   newcube/services/forms-service/app/Domain/Forms/FormInstanceService.php            1 处：写入 Mongo 前，富文本字段过白名单
 *   newcube/services/forms-service/app/Domain/Forms/FormDesignerDefinitionService.php  1 处：存表单定义时，富文本字段的默认值过白名单
 *   newcube/services/company-service/app/Domain/Weixin/WeixinArticleService.php        2 处：公众号图文正文、草稿正文
 *   newcube/services/company-service/app/Domain/Weixin/WeixinAutoReplyService.php      1 处：自动回复内容
 *   vueweb/src/views/form-designer/modules/canvas/rich-text-editor.vue                 4 处：内容先清理再交给编辑器；粘贴进来的也先清理
 *
 * 依赖 70-frontend 里 Z-172 的两处（换掉它插入的内容，保留它的标记，70 重跑时不会再插一遍）。
 * 新文件（overlay 直接复制）：app/Support/RichHtmlSanitizer.php、app/Support/FormRichTextValues.php、src/utils/jdy2-rich-html.ts。
 */
import path from 'node:path';

export default function ({ newcube, vueweb, patch, patchReplaceAll }) {
  if (newcube) {
    const forms = (p) => path.join(newcube, 'services/forms-service/app/Domain/Forms', p);
    patchReplaceAll({
      file: forms('FormInstanceService.php'),
      marker: 'jdy2-xa: rich text values',
      search: '        return $this->numberNormalizer->normalize($fieldSchema, $rootValues, $subformValues);\n',
      replacement:
        '        return \\App\\Support\\FormRichTextValues::clean($fieldSchema, $this->numberNormalizer->normalize($fieldSchema, $rootValues, $subformValues)); // jdy2-xa: rich text values\n',
      expect: 1,
    });
    patch({
      file: forms('FormDesignerDefinitionService.php'),
      marker: 'jdy2-xa: rich text default',
      anchor: "        FieldCodeGuard::assertUsable(is_array($schema['fieldSchema'] ?? null) ? $schema['fieldSchema'] : []);\n",
      insert: '        $schema = \\App\\Support\\FormRichTextValues::cleanDefinition($schema); // jdy2-xa: rich text default\n',
    });

    const weixin = (p) => path.join(newcube, 'services/company-service/app/Domain/Weixin', p);
    const cleaned = "\\App\\Support\\RichHtmlSanitizer::clean((string) ($input['content'] ?? ''))";
    patchReplaceAll({
      file: weixin('WeixinArticleService.php'),
      marker: 'jdy2-xa: article content',
      search: "                $content = (string) ($input['content'] ?? '');\n",
      replacement: `                $content = ${cleaned}; // jdy2-xa: article content\n`,
      expect: 2,
    });
    patchReplaceAll({
      file: weixin('WeixinAutoReplyService.php'),
      marker: 'jdy2-xa: auto reply content',
      search: "            $content = (string) ($input['content'] ?? '');\n",
      replacement: `            $content = ${cleaned}; // jdy2-xa: auto reply content\n`,
      expect: 1,
    });
  }

  if (vueweb) {
    const file = path.join(vueweb, 'src/views/form-designer/modules/canvas/rich-text-editor.vue');
    patchReplaceAll({
      file,
      marker: 'jdy2-xa: rich text import',
      search: "import { jdy2NeutralizeHtmlLinks } from '@/utils/jdy2-safe-url'; // jdy2-audit: Z-172 import",
      replacement: "import { jdy2SanitizeRichHtml } from '@/utils/jdy2-rich-html'; // jdy2-xa: rich text import（换掉 jdy2-audit: Z-172 import）",
      expect: 1,
    });
    // Z-172 是「内容进来之后再回写」，编辑器已经先拿到原文：<img onerror> 在解析时就执行了。改成先清理、再交给编辑器。
    patchReplaceAll({
      file,
      marker: 'jdy2-xa: rich text value',
      search:
        '// jdy2-audit: Z-172 watch —— 富文本里的链接 / 资源地址只留安全协议（见 @/utils/jdy2-safe-url）\n' +
        'watch(\n' +
        '  modelValue,\n' +
        '  (next) => {\n' +
        "    if (typeof next !== 'string' || !next) return;\n" +
        '    const cleaned = jdy2NeutralizeHtmlLinks(next);\n' +
        '    if (cleaned === next) return;\n' +
        '    Promise.resolve().then(() => {\n' +
        '      if (modelValue.value === next) modelValue.value = cleaned;\n' +
        '    });\n' +
        '  },\n' +
        "  { immediate: true, flush: 'sync' },\n" +
        ');\n',
      replacement:
        '// jdy2-xa: rich text value —— 编辑器解析内容时会直接执行 <img onerror> 这类脚本，所以只把清理过的内容交给它\n' +
        '// （换掉原来的 jdy2-audit: Z-172 watch：那一版是内容进了编辑器之后才回写，晚了一步）。\n' +
        '// 编辑器自己刚吐出来的内容不再清理：它已经在编辑器里，每次按键都重新解析一遍会卡。\n' +
        'let editorEmitted: string | null = null;\n' +
        'const safeHtml = computed(() =>\n' +
        '  modelValue.value === editorEmitted ? editorEmitted : jdy2SanitizeRichHtml(modelValue.value),\n' +
        ');\n' +
        'function handleEditorUpdate(html: string): void {\n' +
        '  editorEmitted = html;\n' +
        '  modelValue.value = html;\n' +
        '}\n',
      expect: 1,
    });
    patchReplaceAll({
      file,
      marker: 'jdy2-xa: rich text sync',
      search:
        'watch(modelValue, (next) => {\n' +
        '  const editor = editorRef.value;\n',
      replacement:
        '// jdy2-xa: rich text sync —— 外部换内容时，同样只用清理过的\n' +
        'watch(safeHtml, (next) => {\n' +
        '  const editor = editorRef.value;\n',
      expect: 1,
    });
    patchReplaceAll({
      file,
      marker: 'jdy2-xa: rich text paste',
      search: '  editorRef.value = editor;\n  // 创建时若父级已是空值，确保编辑器不残留上一次实例的内容\n',
      replacement:
        '  editorRef.value = editor;\n' +
        '  // jdy2-xa: rich text paste —— 从别的网页复制来的内容也先清理（编辑器粘贴时同样直接解析原文）\n' +
        '  const insertHtml = editor.dangerouslyInsertHtml.bind(editor);\n' +
        '  editor.dangerouslyInsertHtml = (html: string, isRecursive?: boolean) =>\n' +
        '    insertHtml(isRecursive ? html : jdy2SanitizeRichHtml(html), isRecursive);\n' +
        '  // 创建时若父级已是空值，确保编辑器不残留上一次实例的内容\n',
      expect: 1,
    });
    patchReplaceAll({
      file,
      marker: ':model-value="safeHtml"',
      search: '      v-model="modelValue"\n      class="rt-editor__editor"\n',
      replacement: '      :model-value="safeHtml"\n      class="rt-editor__editor"\n      @update:model-value="handleEditorUpdate"\n',
      expect: 1,
    });
  }
}
