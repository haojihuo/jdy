/**
 * 分文件补丁 · 第四波 Z2：表单校验规则（契约 product/26 §1 Z2）。
 * 由 overlay/patch-upstream.mjs 末尾的加载器按文件名顺序执行（98 → 99 → 99a）。
 *
 * 动了上游哪里（其余都是 overlay 新增文件，由 apply-overlay.sh 的 rsync 叠进去）：
 *
 *   —— 网关 newcube/backend ——
 *   bootstrap/providers.php                         +1 行：注册 Jdy2FormRulesServiceProvider（/api/v1/forms/rules* 转发 + 权限 + 审计）
 *
 *   —— forms-service ——
 *   bootstrap/providers.php                         +1 行：注册 Jdy2FormRulesServiceProvider（规则接口 + 实例写接口上的 FormRulesGuard）
 *
 *   —— 前端 vueweb ——
 *   views/form-designer/index.vue                   +2 行：引入并 provide 规则入口所需的系统 / 栏目 / 未保存标记
 *   views/form-designer/components/designer-header.vue  +2 行：引入并在「完整 Schema」前放 <Jdy2RulesButton />
 *   views/form-designer/modules/runtime/runtime-field.vue +2 行：字段下方 <Jdy2RuleFieldError>
 *   views/form-designer/modules/runtime/form-runtime.vue  +2 行：表单顶部 <Jdy2RuleFormErrors />
 *   views/cube/system-manage/service/use-system-manage-page.ts +3 行：persistRowDialogViaApi 失败分支接住规则错误
 *
 *   —— mobile-h5 ——（仓库内直接跟踪，不经补丁）pages/runtime/form/index.vue 提交失败分支 +3 行：多条规则错误用弹窗全部列出
 *
 * marker 统一带 jdy2-z2: 前缀；锚点全部取自干净上游原文。只加行 / 精确替换。
 */

export default function form_rules(ctx) {
  const { newcube, vueweb, path, patch } = ctx;

  if (newcube) {
    const providerAnchor = 'App\\Providers\\AppServiceProvider::class,';
    patch({
      file: path.join(newcube, 'backend', 'bootstrap/providers.php'),
      marker: 'jdy2-z2: form rules (gateway)',
      anchor: providerAnchor,
      insert: '\n    App\\Providers\\Jdy2FormRulesServiceProvider::class, // jdy2-z2: form rules (gateway)',
    });
    patch({
      file: path.join(newcube, 'services', 'forms-service', 'bootstrap/providers.php'),
      marker: 'jdy2-z2: form rules (forms)',
      anchor: providerAnchor,
      insert: '\n    App\\Providers\\Jdy2FormRulesServiceProvider::class, // jdy2-z2: form rules (forms)',
    });
  }

  if (vueweb) {
    const src = (rel) => path.join(vueweb, 'src', rel);

    // 1) 设计器：把系统 / 栏目 / 未保存标记提供给表头按钮（provide 放在 formsSystemId 定义之后）
    const designer = src('views/form-designer/index.vue');
    patch({
      file: designer,
      marker: 'jdy2-z2: rules scope import',
      anchor: "import DesignerHeader from './components/designer-header.vue';",
      insert: "\nimport { provideJdy2RulesScope } from './jdy2-rules/scope'; // jdy2-z2: rules scope import",
    });
    patch({
      file: designer,
      marker: 'jdy2-z2: rules scope provide',
      anchor:
        'const formsSystemId = computed(() => {\n' +
        '  const parsed = Number(props.parentId);\n' +
        '  return Number.isFinite(parsed) && parsed > 0 ? Math.trunc(parsed) : undefined;\n' +
        '});\n',
      insert:
        "provideJdy2RulesScope({ systemId: formsSystemId, columnId: toRef(props, 'formsColumnId'), dirty: hasUnsavedChanges }); // jdy2-z2: rules scope provide\n",
    });

    // 2) 设计器表头：「数据校验」按钮放在「完整 Schema」前面（功能关闭 / 无权限 / 未保存过的新表单时按钮自己隐藏）
    const header = src('views/form-designer/components/designer-header.vue');
    patch({
      file: header,
      marker: 'jdy2-z2: rules button import',
      anchor: "import { ArrowLeft } from '@element-plus/icons-vue';",
      insert: "\nimport Jdy2RulesButton from '../jdy2-rules/rules-button.vue'; // jdy2-z2: rules button import",
    });
    patch({
      file: header,
      marker: '<Jdy2RulesButton />',
      anchor: '      <ElButton @click="emit(\'showFullSchema\')">完整 Schema</ElButton>\n',
      before: true,
      insert: '      <Jdy2RulesButton />\n',
    });

    // 3) 运行时：字段下方显示规则错误；表单顶部显示不属于某字段的规则错误
    const runtimeField = src('views/form-designer/modules/runtime/runtime-field.vue');
    patch({
      file: runtimeField,
      marker: 'jdy2-z2: rule field error import',
      anchor: "import { runtimeRegistry } from './runtime-registry';",
      insert: "\nimport Jdy2RuleFieldError from '../../jdy2-rules/rule-field-error.vue'; // jdy2-z2: rule field error import",
    });
    patch({
      file: runtimeField,
      marker: '<Jdy2RuleFieldError',
      anchor: '<span v-else class="form-runtime-field--unknown">未知字段类型：{{ field.type }}</span>',
      insert: '\n  <Jdy2RuleFieldError v-if="runtimeComponent" :field="field" :value="resolvedModel" />',
    });
    const formRuntime = src('views/form-designer/modules/runtime/form-runtime.vue');
    patch({
      file: formRuntime,
      marker: 'jdy2-z2: rule form errors import',
      anchor: "import RuntimeRenderer from './runtime-renderer.vue';",
      insert: "\nimport Jdy2RuleFormErrors from '../../jdy2-rules/rule-form-errors.vue'; // jdy2-z2: rule form errors import",
    });
    patch({
      file: formRuntime,
      marker: '<Jdy2RuleFormErrors />',
      anchor: '  <ElForm label-position="top" class="form-runtime" :data-mode="props.mode">\n',
      insert: '    <Jdy2RuleFormErrors />\n',
    });

    // 4) 数据管理弹窗保存失败：规则错误挂到对应字段下 / 表单顶部，不再只弹一条通用错误
    const page = src('views/cube/system-manage/service/use-system-manage-page.ts');
    patch({
      file: page,
      marker: 'jdy2-z2: rule violations import',
      anchor: "import { extractSystemAppErrorMessage, isSystemAppAuthError } from '@/service/api/system-app';",
      insert:
        "\nimport { jdy2ShowRuleViolations } from '@/views/form-designer/jdy2-rules/violation-store'; // jdy2-z2: rule violations import",
    });
    patch({
      file: page,
      marker: 'jdy2-z2: rule violations catch',
      anchor:
        '      ElMessage.error(extractSystemAppErrorMessage(error));\n' +
        '    }\n' +
        '  }\n' +
        '\n' +
        '  async function persistRowDialog(action',
      before: true,
      insert:
        '      // jdy2-z2: rule violations catch —— 422 FORM_RULE_VIOLATION：错误显示在字段下方 / 表单顶部\n' +
        '      if (jdy2ShowRuleViolations(error, { systemId: currentSystemId.value, columnId: currentColumnId.value })) return;\n',
    });
  }
}
