/**
 * 99z-rich-text-safe-be.mjs —— 后端部分；页面部分在 99z-rich-text-safe.mjs。 富文本存储型脚本漏洞（product/fix-handoff/XA-富文本.md，S05-03）。可重复执行。
 *
 *   newcube/services/forms-service/app/Domain/Forms/FormInstanceService.php            1 处：写入 Mongo 前，富文本字段过白名单
 *   newcube/services/forms-service/app/Domain/Forms/FormDesignerDefinitionService.php  1 处：存表单定义时，富文本字段的默认值过白名单
 *   newcube/services/company-service/app/Domain/Weixin/WeixinArticleService.php        2 处：公众号图文正文、草稿正文
 *   newcube/services/company-service/app/Domain/Weixin/WeixinAutoReplyService.php      1 处：自动回复内容
 *
 * 新文件（overlay 直接复制）：app/Support/RichHtmlSanitizer.php、app/Support/FormRichTextValues.php、src/utils/jdy2-rich-html.ts。
 */
import path from 'node:path';

export default function ({ newcube, patch, patchReplaceAll }) {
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
}
