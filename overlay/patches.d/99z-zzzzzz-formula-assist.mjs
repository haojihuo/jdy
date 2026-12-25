/**
 * 表单设计器「用一句话设置」（product/54 第二节）的前端锚点补丁。由 overlay/patch-upstream.mjs 的分文件加载器加载。
 *
 * 界面、接口、样例全是 overlay 新增文件 views/formula-assist/**、service/api/formula-assist.ts，这里只挂入口：
 *   vueweb/src/views/form-designer/modules/properties/specific/prop-default-value.vue            入口按钮 + 弹窗
 *   vueweb/src/views/form-designer/modules/properties/panels/component-properties-panel.vue     把「在后面加一个字段」传下去
 *
 * 依赖 E1 的公式引擎：formula-syntax.ts 的 formulaFunctionError、default-value-formula-runtime.ts 的 listDefaultFormulaInputIssues。
 */
export default function ({ vueweb, path, patch }) {
  if (!vueweb) return;
  const dir = path.join(vueweb, 'src/views/form-designer/modules/properties');

  const prop = path.join(dir, 'specific/prop-default-value.vue');
  patch({
    file: prop,
    marker: 'formula-assist-dialog.vue',
    anchor: "import DefaultValueLinkageDialog from './default-value-linkage-dialog.vue';",
    insert:
      "\nimport FormulaAssistDialog from '@/views/formula-assist/formula-assist-dialog.vue';" +
      "\nimport { supportsFormulaAssist } from '@/views/formula-assist/samples';" +
      "\nimport type { CreateFieldAfterFn } from '../property-types';",
  });
  patch({
    file: prop,
    marker: 'createFieldAfter?: CreateFieldAfterFn;',
    anchor: '  columnId?: number;\n}>();',
    insert: '  createFieldAfter?: CreateFieldAfterFn;\n',
    before: true,
  });
  patch({
    file: prop,
    marker: 'const assistOpen',
    anchor: 'const formulaDialogOpen = ref(false);',
    insert: '\nconst assistOpen = ref(false);',
  });
  // 点「用这个」以后和从下拉框选「公式编辑」再确定的结果一样：清掉默认值、联动、默认当前时间
  patch({
    file: prop,
    marker: 'function onAssistConfirm',
    anchor: '</script>\n\n<template>\n  <div class="prop-default-value">',
    insert:
      '\nfunction onAssistConfirm(formulaText: string): void {\n' +
      "  if (mode.value !== 'formula') mode.value = 'formula';\n" +
      '  onFormulaConfirm(formulaText);\n' +
      '}\n',
    before: true,
  });
  patch({
    file: prop,
    marker: 'prop-default-value__assist',
    anchor: "    <template v-if=\"mode === 'custom'\">",
    before: true,
    insert:
      '    <div v-if="supportsFormulaAssist(field)">\n' + // 单独一行：两个按钮挨着会被组件库加左边距
      '    <ElButton\n' +
      '      class="prop-default-value__action-btn prop-default-value__assist"\n' +
      '      type="primary"\n' +
      '      plain\n' +
      '      @click="assistOpen = true"\n' +
      '    >\n' +
      '      用一句话设置\n' +
      '    </ElButton>\n    </div>\n\n',
  });
  patch({
    file: prop,
    marker: '<FormulaAssistDialog',
    anchor: '    <DefaultValueFormulaDialog\n',
    insert:
      '    <FormulaAssistDialog\n' +
      '      v-if="supportsFormulaAssist(field)"\n' +
      '      v-model="assistOpen"\n' +
      '      :field="field"\n' +
      '      :all-fields="allFields"\n' +
      '      :create-field-after="createFieldAfter"\n' +
      '      @confirm="onAssistConfirm"\n' +
      '    />\n\n',
    before: true,
  });

  patch({
    file: path.join(dir, 'panels/component-properties-panel.vue'),
    marker: '<PropDefaultValue\n        :create-field-after',
    anchor: '      <PropDefaultValue\n',
    insert: '        :create-field-after="props.createFieldAfter"\n',
  });
}
