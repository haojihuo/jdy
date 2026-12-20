/**
 * 99v-cube-ai-form.mjs —— AI 鼠标搭表单（product/37 D3）的定位标记。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用；幂等。标记只是 data-* 属性，不改界面、不改行为；没开 AI 时没有任何作用。
 * 引擎只认这些标记，不靠样式类和文字找东西，上游改版时锚点对不上会在打补丁时就报错。
 * 动了上游哪里（都在 vueweb/src/ 下）：
 *   views/basic-settings/cube-system/column-config/{page,tree,preview}.vue   系统编号、「+」和菜单项、树节点、行菜单、「编辑」「发布表单」
 *   views/form-designer/index.vue、components/designer-header.vue            正开着哪张表单；返回、名称、保存；「清空画布」「完整 Schema」只许人点
 *   views/form-designer/modules/palette/palette-section.vue                  组件库的控件
 *   views/form-designer/modules/canvas/designer-canvas-field.vue             字段的删除按钮
 *   views/form-designer/modules/properties/**                                属性行、批量编辑、默认值、选择数据的几个入口
 *   service/api/form-designer.ts                                             读「画布依据的是哪一版」（70 号补丁记着的那个值）
 * 带 data-ai-human 的按钮：AI 的手见到一律拒绝点击。
 * 新文件（overlay 直接复制）：jdy2/cube-ai/engine/**
 * 排在 70 之后（用到它插入的函数）。
 */
export default function cubeAiFormPatches(ctx) {
  const { vueweb, path, patch, patchReplaceAll } = ctx;
  if (!vueweb) return;
  const src = (rel) => path.join(vueweb, 'src', rel);

  /** 在一段开标签后面插属性：marker 就是属性本身 */
  const tag = (file, anchor, insert) => patch({ file: src(file), marker: insert.trim(), anchor, insert });

  // ---------- 栏目页 ----------
  const col = 'views/basic-settings/cube-system/column-config/';
  tag(
    `${col}page.vue`,
    '    class="column-page cube-column-layout h-full min-h-0 w-full flex flex-col flex-1 overflow-hidden sm:flex-row"\n',
    '    :data-ai-system="props.systemAppId"\n',
  );
  const tree = `${col}tree.vue`;
  tag(tree, '        <ElButton circle class="shrink-0"', ' data-ai="tree.add"');
  tag(tree, '            <ElDropdownItem command="add-group"', ' data-ai="tree.add-group"');
  tag(tree, '            <ElDropdownItem command="new-form" divided', ' data-ai="tree.new-form"');
  tag(tree, '\n            <ElDropdownItem command="new-flow-form"', ' data-ai="tree.new-flow-form"');
  tag(tree, '                    <ElDropdownItem command="new-form"', ' data-ai="tree.group.new-form"');
  tag(tree, '                    <ElDropdownItem command="new-flow-form"', ' data-ai="tree.group.new-flow-form"');
  tag(tree, '                  <ElDropdownItem command="delete"', ' data-ai-human="tree.delete"');
  tag(
    tree,
    '            class="column-page__tree-node group min-h-32px w-full flex items-center gap-6px pr-4px"\n',
    '            :data-ai-column="data.id"\n            :data-ai-kind="data.kind"\n',
  );
  tag(
    tree,
    '                class="column-page__row-menu shrink-0 opacity-0 group-hover:opacity-100"\n',
    '                data-ai="tree.row-menu"\n',
  );
  const preview = `${col}preview.vue`;
  tag(preview, '          class="cube-toolbar-btn cube-toolbar-btn--edit"\n', '          data-ai="column.edit"\n');
  tag(
    preview,
    '          class="cube-toolbar-btn cube-toolbar-btn--primary"\n',
    '          data-ai-human="column.publish"\n',
  );

  // ---------- 设计器 ----------
  const fd = 'views/form-designer/';
  tag(
    `${fd}index.vue`,
    '    class="form-designer h-full min-h-0 w-full flex flex-col flex-1 overflow-hidden bg-[var(--el-bg-color)]"\n',
    '    :data-ai-designer="props.formsColumnId"\n',
  );
  const header = `${fd}components/designer-header.vue`;
  tag(header, '    <ElButton class="cube-subview-back-btn shrink-0"', ' data-ai="designer.back"');
  tag(
    header,
    '        class="designer-header__title min-w-0 cursor-text truncate rounded-4px px-6px py-2px font-600 outline-none hover:bg-[var(--el-fill-color)]"\n',
    '        data-ai="designer.title"\n',
  );
  tag(header, '      <ElButton type="primary" :loading="props.saving"', ' data-ai="designer.save"');
  tag(header, '      <ElButton type="danger" plain', ' data-ai-human="designer.clear"');
  tag(header, `      <ElButton @click="emit('showFullSchema')"`, ' data-ai-human="designer.schema"');
  tag(`${fd}modules/palette/palette-section.vue`, '        :key="item.type"\n', '        :data-ai-palette="item.type"\n');
  patchReplaceAll({
    file: src(`${fd}modules/canvas/designer-canvas-field.vue`),
    marker: 'data-ai="field.remove"',
    // 连着换行一起换，换完原文就不在了，第二遍才不会再加一次
    search: 'class="canvas-field__action-btn canvas-field__action-btn--danger"\n',
    replacement: 'class="canvas-field__action-btn canvas-field__action-btn--danger" data-ai="field.remove"\n',
    expect: 2,
  });

  // ---------- 属性面板 ----------
  const pp = `${fd}modules/properties/`;
  tag(`${pp}shared/property-row.vue`, '  <div class="property-row" :class="rowClass"', ' :data-ai-prop="label"');
  tag(`${pp}specific/prop-choice-special.vue`, '      <ElButton link type="primary" @click="openBatch"', ' data-ai="choice.batch"');
  tag(`${pp}specific/prop-default-value.vue`, '          placeholder="请选择默认值"\n', '          data-ai="default.choice"\n');
  const source = `${pp}specific/prop-selectdata-special.vue`;
  tag(source, '          <div ref="sourceTriggerRef" class="selectdata-special__source-trigger"', ' data-ai="source.trigger"');
  tag(
    source,
    '              :key="opt.column_id"\n',
    '              :data-ai-source="opt.column_id"\n              :data-ai-source-name="opt.name"\n',
  );
  tag(source, '          @click="openProcessDialog"\n', '          data-ai="source.process"\n');
  tag(source, '          @click="openFormDisplayDialog"\n', '          data-ai="source.form-display"\n');
  tag(source, '          @click="openFillDialog"\n', '          data-ai="source.fill"\n');
  tag(source, '                @click="displayPanelOpen = !displayPanelOpen"\n', '                data-ai="source.columns"\n');
  // 「数据选择过程」和「设置显示字段」里一行一个字段。两处写法相同、缩进不同；标记名分开，幂等判断才分得清
  tag(
    source,
    '                    v-for="item in displayFieldCandidates"\n                    :key="item.field_id"\n',
    '                    :data-ai-process-field="item.display_path"\n',
  );
  tag(
    source,
    '              v-for="item in formDisplayFieldCandidates"\n              :key="item.field_id"\n',
    '              :data-ai-display-field="item.display_path"\n',
  );

  // ---------- 读「画布依据的是哪一版」 ----------
  // 保存凭证要绑定版本号；这个号由 70 号补丁记在接口文件里，这里只多导出一个读的函数
  patch({
    file: src('service/api/form-designer.ts'),
    marker: 'export function jdy2ReadDefinitionBase',
    anchor: '/** 保存定义的 POST：409 表示基线已经不是最新版本',
    insert:
      '/** jdy2-cube-ai：AI 保存前领凭证要用；没读到过（新表单）返回 null */\n' +
      'export function jdy2ReadDefinitionBase(systemId: unknown, columnId: unknown): number | null {\n' +
      '  const key = jdy2DefinitionBaseKey(systemId, columnId);\n' +
      '  return (key && jdy2DefinitionBase.get(key)) || null;\n' +
      '}\n\n',
    before: true,
  });
}
