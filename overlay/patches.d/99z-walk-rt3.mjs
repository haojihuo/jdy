/**
 * 99z-walk-rt3.mjs —— RT3 真浏览器走查问题的补丁（product/fix-handoff/OB-走查问题.md「RT3」一节）。
 *
 *   电脑端：
 *   views/form-designer/modules/runtime/controls/attachment-control.vue  5 处：附件名可以点开（查看、审批详情、编辑里已传好的）。
 *     只用接口返回的地址，不另外取地址、不放宽权限：网关给看得到这张单的人换好了带签名的地址，过期或没权限仍由网关拦
 *   views/form-designer/modules/runtime/runtime-container.vue            1 处：没有明细行时不显示给设计人员看的「拖拽左侧控件…」
 *   views/approval-app/components/readonly-detail.vue                    2 处：「已同意」不再用红色，只有「已拒绝」是红色
 *   views/approval-app/{todo,done}/index.vue                             各 1 处：加「审批编号」，同一张表单的几条能分清
 *   views/cube/system-manage/service/use-system-manage-page.ts           2 处：草稿箱时间按北京时间显示
 *   views/basic-settings/approval-flow-designer/index.vue                7 处：没有「表单维护」权限的只能看，不给新建、保存、启用、删除
 *   views/basic-settings/approval-flow-designer/components/version-manage-dialog.vue  3 处：同上
 *   features/member-picker/service/member-api.ts                         1 处：不是在职状态的都按冻结处理，不能新选
 *   企业服务：
 *   app/Domain/SystemApps/SysAppAccessService.php                        1 处：选了停用的人，提示写清是谁（原来是英文加内部编号）
 *
 * 依赖 99z-walk-fe；和其他补丁有没有都能打；可重复执行。
 */
import path from 'node:path';

export default function ({ newcube, vueweb, patch, patchReplaceAll }) {
  const swap = (file, marker, search, replacement) => patchReplaceAll({ file, marker, search, replacement, expect: 1 });

  if (newcube) {
    swap(
      path.join(newcube, 'services/company-service/app/Domain/SystemApps/SysAppAccessService.php'),
      'jdy2-rt3: inactive member names',
      '            foreach ($ids as $id) {\n' +
        '                if (! isset($validSet[$id])) {\n' +
        '                    throw new InvalidArgumentException("iam_user_id {$id} is invalid or inactive");\n' +
        '                }\n' +
        '            }\n',
      '            // jdy2-rt3: inactive member names —— 只报本企业查得到的名字，查不到的不透露\n' +
        '            $missing = array_values(array_filter($ids, static fn (int $id): bool => ! isset($validSet[$id])));\n' +
        '            if ($missing !== []) {\n' +
        "                $names = IamUser::query()->where('company_id', $companyId)->whereIn('id', $missing)->orderBy('id')->limit(5)\n" +
        "                    ->pluck('display_name')->filter()->map(static fn ($name): string => '「'.$name.'」')->implode('、');\n" +
        '                throw new InvalidArgumentException($names === \'\'\n' +
        "                    ? '名单里有人已经不在本企业，请刷新后重新选择'\n" +
        "                    : $names.(count($missing) > 5 ? '等 '.count($missing).' 人' : '').'已停用或离职，不能添加，请先从名单里去掉');\n" +
        '            }\n',
    );
  }
  if (!vueweb) return;
  const src = (p) => path.join(vueweb, 'src', p);

  // ---------- 附件点得开 ----------
  const att = src('views/form-designer/modules/runtime/controls/attachment-control.vue');
  patch({
    file: att,
    marker: 'jdy2-rt3: attachment import',
    anchor: "import type { UploadFiles } from 'element-plus';\n",
    insert: "import { jdy2AttachmentHref, openJdy2Attachment } from '@/utils/jdy2-attachment-link'; // jdy2-rt3: attachment import\n",
  });
  patch({
    file: att,
    marker: ':on-preview="openJdy2Attachment"',
    anchor: '      :on-remove="onUploadRemove"\n',
    insert: '      :on-preview="openJdy2Attachment"\n',
  });
  swap(
    att,
    'jdy2-rt3: attachment link',
    '        <span class="form-runtime-attachment-control__name">{{ file.name }}</span>\n',
    '        <!-- jdy2-rt3: attachment link -->\n' +
      '        <a\n' +
      '          v-if="jdy2AttachmentHref(file)"\n' +
      '          class="form-runtime-attachment-control__name form-runtime-attachment-control__link"\n' +
      '          :href="jdy2AttachmentHref(file)"\n' +
      '          :title="file.name"\n' +
      '          target="_blank"\n' +
      '          rel="noopener noreferrer"\n' +
      '          @click.stop\n' +
      '        >{{ file.name }}</a>\n' +
      '        <span v-else class="form-runtime-attachment-control__name">{{ file.name }}</span>\n',
  );
  patch({
    file: att,
    marker: 'jdy2-rt3: link style',
    anchor: '.form-runtime-attachment-control__size {\n',
    before: true,
    insert:
      '/* jdy2-rt3: link style */\n' +
      'a.form-runtime-attachment-control__link {\n' +
      '  color: var(--el-color-primary);\n' +
      '  text-decoration: none;\n' +
      '  cursor: pointer;\n' +
      '}\n\n' +
      'a.form-runtime-attachment-control__link:hover {\n' +
      '  text-decoration: underline;\n' +
      '}\n\n',
  });

  // ---------- 没有明细行 ----------
  swap(
    src('views/form-designer/modules/runtime/runtime-container.vue'),
    'jdy2-rt3: designer hint',
    "  return custom || '暂无数据';\n",
    "  // jdy2-rt3: designer hint —— 控件自带的默认提示是给设计人员看的\n  return custom && !custom.startsWith('拖拽左侧控件') ? custom : '暂无数据';\n",
  );

  // ---------- 审批 ----------
  const detail = src('views/approval-app/components/readonly-detail.vue');
  swap(
    detail,
    'jdy2-rt3: result tone',
    '<b class="result">{{ approvalResultLabel(myTask?.action) }}</b>',
    '<b :class="{ \'is-rejected\': myTask?.action === \'reject\' }">{{ approvalResultLabel(myTask?.action) }}</b><!-- jdy2-rt3: result tone -->',
  );
  swap(detail, '.is-rejected {', '  .result {\n    color: var(--el-color-danger);', '  .is-rejected {\n    color: var(--el-color-danger);');
  patch({
    file: src('views/approval-app/todo/index.vue'),
    marker: 'jdy2-rt3: todo number',
    anchor: "          ...(source ? [{ label: '来源', value: source }] : []),\n",
    insert: "          { label: '审批编号', value: `#${t.instance_id}` }, // jdy2-rt3: todo number\n",
  });
  patch({
    file: src('views/approval-app/done/index.vue'),
    marker: 'jdy2-rt3: done number',
    anchor: "            label: '来自',\n            value: formatApprovalSystemName(systemNameMap.value, t.system_id),\n          },\n",
    insert: "          { label: '审批编号', value: `#${t.instance_id}` }, // jdy2-rt3: done number\n",
  });

  // ---------- 草稿箱时间 ----------
  const page = src('views/cube/system-manage/service/use-system-manage-page.ts');
  swap(
    page,
    'jdy2-rt3: draft time',
    '      return String(updatedAt).trim();\n    }\n    return \'暂无保存时间\';',
    '      return formatDraftSavedTime(String(updatedAt).trim()); // jdy2-rt3: draft time\n    }\n    return \'暂无保存时间\';',
  );
  patch({
    file: page,
    marker: 'jdy2-rt3: draft import',
    anchor: "import { ElMessage",
    before: true,
    insert: "import { formatApprovalDateTime as formatDraftSavedTime } from '@/views/approval-app/utils/datetime'; // jdy2-rt3: draft import\n",
  });

  // ---------- 审批流设计：没有「表单维护」权限只能看 ----------
  const flow = src('views/basic-settings/approval-flow-designer/index.vue');
  patch({
    file: flow,
    marker: 'jdy2-rt3: maintain import',
    anchor: "import MemberPicker from '@/features/member-picker/index.vue';\n",
    insert: "import { useAuthStore } from '@/store/modules/auth'; // jdy2-rt3: maintain import\n",
  });
  swap(
    flow,
    'jdy2-rt3: maintain access',
    "const isEditable = computed(() => currentStatus.value === 'draft');\n",
    '// jdy2-rt3: maintain access —— 服务端一直拦着写操作，这里只是不再显示点了也没用的按钮；权限还没问回来时照常显示\n' +
      'const authStore = useAuthStore();\n' +
      "const canMaintain = computed(() => authStore.formDesignerMaintainAccess !== 'none');\n" +
      'authStore.refreshFormDesignerMaintainAccess().catch(() => undefined);\n' +
      "const isEditable = computed(() => currentStatus.value === 'draft' && canMaintain.value);\n",
  );
  swap(
    flow,
    'jdy2-rt3: menu add',
    "              <ElDropdownItem divided :command=\"{ type: 'add' }\">添加新版本</ElDropdownItem>\n",
    "              <!-- jdy2-rt3: menu add -->\n              <ElDropdownItem v-if=\"canMaintain\" divided :command=\"{ type: 'add' }\">添加新版本</ElDropdownItem>\n",
  );
  swap(
    flow,
    'jdy2-rt3: add button',
    '        <template v-else>\n          <ElButton type="primary" :disabled="loading" @click="guardedAddVersion">\n',
    '        <!-- jdy2-rt3: add button -->\n        <template v-else-if="canMaintain">\n          <ElButton type="primary" :disabled="loading" @click="guardedAddVersion">\n',
  );
  swap(
    flow,
    'jdy2-rt3: readonly tip',
    '            <template #title>\n              当前为{{',
    '            <template v-if="!canMaintain" #title>\n' +
      '              你没有「表单维护」权限，只能查看。需要修改请联系企业超级管理员。<!-- jdy2-rt3: readonly tip -->\n' +
      '            </template>\n' +
      '            <template v-else #title>\n              当前为{{',
  );
  patch({
    file: flow,
    marker: ':can-maintain="canMaintain"',
    anchor: '      :current-id="currentFlowId"\n      :loading="loading"\n',
    insert: '      :can-maintain="canMaintain"\n',
  });
  const versions = src('views/basic-settings/approval-flow-designer/components/version-manage-dialog.vue');
  patch({
    file: versions,
    marker: 'jdy2-rt3: can maintain',
    anchor: '  currentId: number | null;\n',
    insert: '  /** 没有「表单维护」权限时不显示启用、删除 */\n  canMaintain?: boolean; // jdy2-rt3: can maintain\n',
  });
  patchReplaceAll({
    file: versions,
    marker: `v-if="canMaintain && v.status !== 'active'"`,
    search: `v-if="v.status !== 'active'"`,
    replacement: `v-if="canMaintain && v.status !== 'active'"`,
    expect: 2,
  });
  swap(
    versions,
    "v.status === 'draft' && canMaintain",
    "{{ v.status === 'draft' ? '编辑' : '查看' }}",
    "{{ v.status === 'draft' && canMaintain ? '编辑' : '查看' }}",
  );

  // ---------- 选人 ----------
  swap(
    src('features/member-picker/service/member-api.ts'),
    'jdy2-rt3: not active',
    "    status: dto.member_status === 'frozen' ? 'frozen' : 'normal',\n",
    "    // jdy2-rt3: not active —— 只有 active 能新选；没带状态的老数据照旧\n    status: dto.member_status && dto.member_status !== 'active' ? 'frozen' : 'normal',\n",
  );
}
