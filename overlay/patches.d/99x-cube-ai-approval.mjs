/**
 * 99x-cube-ai-approval.mjs —— AI 鼠标搭审批流（product/37 D5）的定位标记和状态登记。
 *
 * 由 patch-upstream.mjs 的分文件加载器调用；幂等。标记只是 data-* 属性，不改界面、不改行为；没开 AI 时没有任何作用。
 * 动了上游哪里（都在 vueweb/src/ 下）：
 *   views/basic-settings/approval-flow/index.vue                         4 处标记：树、树节点、「配置流程」
 *   views/basic-settings/approval-flow-designer/index.vue                登记设计器状态、保存结果；标题 / 保存 / 启用的标记
 *   views/basic-settings/approval-flow-designer/components/*.vue         节点、分支、加号、改名、审批人来源、条件行的标记
 *   features/member-picker/{index.vue,components/member-table.vue,components/selected-panel.vue}   弹窗、搜索、成员、确定的标记
 * 「启用流程」「新建版本」「管理版本」带 data-ai-human：动作库见到它一律拒绝点击。
 * 新文件（overlay 直接复制）：jdy2/cube-ai/engine/approval/**
 * 排在 70 / 80 之后，锚点都是上游原文、且不与那两份重叠。
 */
export default function cubeAiApprovalPatches(ctx) {
  const { vueweb, path, patch, patchReplaceAll } = ctx;
  if (!vueweb) return;
  const src = (rel) => path.join(vueweb, 'src', rel);

  /** 在一段开标签里插属性：anchor 唯一，insert 紧跟其后；marker 就是属性本身，所以同一个文件里标记不能重名 */
  const tag = (file, anchor, insert) => patch({ file: src(file), marker: insert.trim(), anchor, insert });

  // ---------- 审批流设置：选栏目 ----------
  const list = 'views/basic-settings/approval-flow/index.vue';
  tag(list, '            ref="treeRef"\n', '            data-ai="approval.tree"\n');
  tag(
    list,
    '              <span class="flow-tree-node flex items-center gap-6px"',
    '\n                :data-ai-tree="(data as FlowTreeNode).key"\n                :data-ai-leaf="(data as FlowTreeNode).type === \'column\' || undefined"\n              ',
  );
  tag(
    list,
    '              <ElButton type="primary"',
    ' data-ai="approval.configure" :data-ai-column="selected.columnId"',
  );

  // ---------- 设计器 ----------
  const dir = 'views/basic-settings/approval-flow-designer/';
  const page = `${dir}index.vue`;
  patch({
    file: src(page),
    marker: 'jdy2-cube-ai: approval import',
    anchor: "import { pruneBrokenFlowNodes } from './utils/flow-nodes';\n",
    insert:
      "import { noteApprovalSave, registerApprovalDesigner } from '@/jdy2/cube-ai/engine/approval/bridge'; // jdy2-cube-ai: approval import\n",
  });
  patch({
    file: src(page),
    marker: 'jdy2-cube-ai: approval save ok',
    anchor: "    ElMessage.success('保存成功');\n",
    insert: '    noteApprovalSave(); // jdy2-cube-ai: approval save ok\n',
  });
  patch({
    file: src(page),
    marker: 'jdy2-cube-ai: approval save fail',
    anchor: "    fail(e, '保存失败');\n",
    insert: '    noteApprovalSave(e); // jdy2-cube-ai: approval save fail\n',
  });
  patch({
    file: src(page),
    marker: 'jdy2-cube-ai: approval register',
    anchor: 'onMounted(loadFlow);\n',
    insert: `
// jdy2-cube-ai: approval register —— 把当前状态只读地交给 AI 鼠标；restore 只给「撤销 AI 这一步」用
registerApprovalDesigner({
  read: () => ({
    systemAppId: systemAppId.value,
    columnId: columnId.value,
    columnName: columnName.value,
    flowId: currentFlowId.value,
    version: currentVersionNo.value,
    status: currentStatus.value,
    loading: loading.value,
    saving: saving.value,
    dirty: isDirty.value,
    selectedId: ctx.selectedId.value,
    flow: JSON.parse(snapshotFlow()),
    saved: JSON.parse(savedBaseline.value || '{"nodes":[],"settings":{}}'),
  }),
  restore: (flow) => {
    if (!isEditable.value) return;
    ctx.flow.nodes.splice(0, ctx.flow.nodes.length, ...(JSON.parse(JSON.stringify(flow.nodes)) as FlowNode[]));
    Object.assign(ctx.flow.settings, flow.settings);
    ctx.clearSelection();
  },
  fetchSaved: () => fetchCurrentApprovalFlow(systemAppId.value!, columnId.value!),
});
`,
  });
  tag(page, '          <h1 class="afd__title"', ' data-ai="approval.blank"');
  tag(page, '          <ElButton :loading="saving"', ' data-ai="approval.save"');
  tag(page, '          <ElButton type="primary" :disabled="loading" @click="enableFlow"', ' data-ai-human="approval.enable"');
  tag(page, '            <FlowChain :chain="ctx.flow.nodes"', ' data-ai-chain="main"');
  // 「新建版本」按钮的标记在 99z-zz-cube-ai-late.mjs：99z-walk-rt3 拿这一整行当锚点，先改了它就打不上
  // 80 号补丁会改这个链接的 underline 写法，所以只认前半截
  tag(page, '              <ElLink type="primary"', ' data-ai-human="approval.new-version-link"');
  tag(page, '          <span class="afd__version"', ' data-ai-human="approval.version-menu"');
  tag(page, '    <VersionManageDialog\n', '      data-ai-human="approval.versions"\n');

  const part = (name) => `${dir}components/${name}.vue`;
  tag(part('flow-chain'), '      <AddNodeButton :chain="chain" :index="i"', ' :data-ai-add="i"');
  tag(part('flow-chain'), '    <AddNodeButton key="chain-tail" :chain="chain" :index="chain.length"', ' :data-ai-add="chain.length"');
  tag(part('add-node-button'), '          class="add-node__item"\n', '          :data-ai="`approval.pick.${opt.type}`"\n');
  tag(part('flow-node-card'), '  <div class="node-card"', ' :data-ai-node="node.id"');
  tag(part('flow-node-card'), '        class="node-card__del"\n', '        data-ai="approval.node-del"\n');
  tag(part('flow-node-card'), '      <span class="node-card__summary"', ' data-ai="approval.node-body"');
  tag(part('condition-node'), '  <div class="cond"', ' :data-ai-condition="node.id"');
  tag(part('condition-node'), '      <button type="button" class="cond__add"', ' data-ai="approval.branch-add"');
  tag(part('condition-node'), '          class="branch-head"\n', '          :data-ai-branch="branch.id"\n');
  tag(part('condition-node'), '          <div class="branch-head__expr"', ' data-ai="approval.branch-expr"');
  tag(part('condition-node'), '        <FlowChain :chain="branch.children"', ' :data-ai-chain="branch.id"');
  tag(part('editable-text'), '      <ElIcon class="editable-text__pen"', ' data-ai="approval.rename"');
  // 两处标题（节点、分支）写法相同，一起换
  patchReplaceAll({
    file: src(part('settings-panel')),
    marker: 'data-ai="approval.panel-title"',
    search: '<div class="settings-panel__title">',
    replacement: '<div class="settings-panel__title" data-ai="approval.panel-title">',
    expect: 2,
  });
  tag(part('settings-panel'), '            <div v-if="showStrategy" class="form-item"', ' data-ai="approval.strategy"');
  tag(part('settings-panel'), '                  <ElRadio value="pause"', ' data-ai="approval.empty.pause"');
  tag(
    part('field-settings'),
    '      <div v-for="item in fields" :key="item.field_id" class="field-table__row"',
    ' :data-ai-field="item.field_id" :data-ai-whole="item.is_subform_container || undefined"',
  );
  tag(part('field-settings'), '            :model-value="getVisibility(item.field_id)"\n', '            :data-ai="`approval.field.${col.value}`"\n');
  tag(part('source-config'), '      <ElRadio v-for="m in modes" :key="m.value"', ' :data-ai="`approval.source.${targetLabel}.${m.value}`"');
  tag(part('source-config'), "  <div v-else-if=\"cfg.mode === 'memberField'\" class=\"form-item\"", ' data-ai="approval.member-field"');
  tag(part('source-config'), '        :key="f.field_id"\n', '        :data-ai-option="f.field_id"\n');
  tag(part('source-config'), "  <div v-else-if=\"cfg.mode === 'deptLeader'\" class=\"form-item\"", ' data-ai="approval.dept-level"');
  tag(part('source-config'), '        :key="n"\n', '        :data-ai-option="n"\n');
  tag(part('member-select'), '    <ElButton type="primary"', ' data-ai="approval.members"');

  const cond = part('condition-settings');
  tag(cond, '    <div class="cond-settings__logic"', ' data-ai="approval.logic"');
  tag(cond, '    <ElButton type="primary" size="small"', ' data-ai="approval.rule-add"');
  tag(cond, '      <div v-for="rule in group.rules" :key="rule.id" class="rule"', ' :data-ai-rule="rule.id"');
  tag(cond, '          <button class="rule__del"', ' data-ai="approval.rule.del"');
  patchReplaceAll({
    file: src(cond),
    marker: 'data-ai="approval.rule.field"',
    search: '          class="rule__field"\n',
    replacement: '          class="rule__field" data-ai="approval.rule.field"\n',
    expect: 1,
  });
  tag(cond, '            :key="f.field_id"\n', '            :data-ai-option="f.field_id"\n');
  patchReplaceAll({
    file: src(cond),
    marker: 'data-ai="approval.rule.op"',
    search: '            class="rule__op"\n',
    replacement: '            class="rule__op" data-ai="approval.rule.op"\n',
    expect: 1,
  });
  tag(cond, '          <ElInput\n            v-if="showSingleText(rule)"\n', '            data-ai="approval.rule.value"\n');
  tag(cond, '        <div class="rule__line"', ' data-ai="approval.rule.line"');
  tag(cond, '          <ElInput v-model="rule.value" size="small" placeholder="最小值"', ' data-ai="approval.rule.value1"');
  tag(cond, '          <ElInput v-model="rule.value2" size="small" placeholder="最大值"', ' data-ai="approval.rule.value2"');

  // ---------- 选人弹窗 ----------
  const picker = 'features/member-picker/';
  tag(`${picker}index.vue`, '    <div class="member-picker"', ' data-ai="member-picker.body"');
  tag(`${picker}index.vue`, '        <ElButton @click="cancel">取消</ElButton>\n        <ElButton type="primary"', ' data-ai="member-picker.ok"');
  tag(`${picker}index.vue`, '  <StandardDialog v-model="visible" :title="title" width="1040px"', ' data-ai="member-picker"');
  tag(`${picker}components/member-table.vue`, '        :prefix-icon="Search"\n', '        data-ai="member-picker.search"\n');
  tag(`${picker}components/member-table.vue`, '          class="member-card"\n', '          :data-ai-member="member.id"\n');
  tag(`${picker}components/selected-panel.vue`, '      <li v-for="member in filteredMembers" :key="member.id"', ' :data-ai-picked="member.id"');
}
