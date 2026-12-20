/**
 * 分文件补丁 · FD8 修复批 F1（表单与流程），报告 product/e2e/F1-修复.md。
 * 由 overlay/patch-upstream.mjs 末尾的加载器按文件名顺序执行。全部幂等（marker 带 jdy2-fd8 前缀，插入文本里独有）。
 *
 * 动了上游哪里（其余是 overlay 新增 / 修改文件，由 apply-overlay.sh 的 rsync 叠进去）：
 *
 *   newcube/services/company-service/bootstrap/providers.php        +1 行：注册 Jdy2FormPublishFixServiceProvider
 *       （E03 P1-2：发布表单后 form_publish.definition_id 为空就补最新定义；存量用 artisan jdy2:backfill-publish-definitions）
 *   newcube/services/datafactory-service/app/Services/Dashboard/DashboardOutputTableResolver.php
 *       formatTime() 开头 +1 行：时间先换成业务时区（E04 P-02「数据最后更新」显示 UTC）
 *   vueweb/src/features/select-data-picker/select-data-picker.vue   +1 行：只取已提交的记录（E02 F-09 草稿能被选）
 *   vueweb/src/views/cube/system-manage/pages/data-manage/table.vue  +样式一段：工具栏放不下时换行（E02 F-03 / E03 P2-7 / E04 P-08）
 *   vueweb/src/views/cube/system-manage/service/use-system-manage-page.ts
 *       +1 行 import、1 处替换：提交前校验错误显示到字段下方（E02 F-04）
 *   vueweb/src/views/org-permission/admin-permission/index.vue        1 处替换：选人弹窗标题写明只能选管理员（E03 P2-5）
 *   vueweb/src/views/org-permission/admin-permission/PermissionContent.vue  1 处替换：页头说明同上
 *
 * 网关、workflow-service 的新中间件 / 路由都挂在已注册的 overlay Provider 上（Jdy2FormsGuardServiceProvider、
 * Jdy2WorkflowGuardServiceProvider），不再动 providers.php。
 */
export default function fd8F1Forms(ctx) {
  const { newcube, vueweb, path, patch, patchReplaceAll } = ctx;

  if (newcube) {
    patch({
      file: path.join(newcube, 'services/company-service/bootstrap/providers.php'),
      marker: 'jdy2-fd8: form publish definition fill',
      anchor: 'App\\Providers\\AppServiceProvider::class,',
      insert: '\n    App\\Providers\\Jdy2FormPublishFixServiceProvider::class, // jdy2-fd8: form publish definition fill',
    });
    patch({
      file: path.join(newcube, 'services/datafactory-service/app/Services/Dashboard/DashboardOutputTableResolver.php'),
      marker: 'jdy2-fd8: business timezone',
      anchor: '    private function formatTime(mixed $raw): ?string\n    {\n',
      insert: '        $raw = \\App\\Support\\Jdy2DfTime::toBusiness($raw); // jdy2-fd8: business timezone（库里是 UTC，页面按北京时间看）\n',
    });
  }

  if (vueweb) {
    const src = (p) => path.join(vueweb, 'src', p);

    // E02 F-09：选择数据弹窗只列已提交的记录（草稿箱里的不算可选数据；导入匹配那一侧同样排除了草稿）
    patch({
      file: src('features/select-data-picker/select-data-picker.vue'),
      marker: 'jdy2-fd8: submitted only',
      anchor: '      keyword: searchKeyword.value.trim(),\n',
      insert: "      status: 'submitted', // jdy2-fd8: submitted only —— 草稿不能被选择\n",
    });

    // E02 F-03：1440 宽时左侧按钮（新增 / 批量删除 / 批量打印 / 导入 / 导出 / 导入导出记录 / 批量 AI / 生成单据）
    // 和右侧搜索框挤在一行不换行，搜索框被压成 0 宽。放不下时整行换行、右侧整组靠右，搜索框保持 200px。
    patch({
      file: src('views/cube/system-manage/pages/data-manage/table.vue'),
      marker: 'jdy2-fd8: toolbar wraps',
      anchor: '@media (max-width: 720px) {\n  .dynamic-table-toolbar {\n',
      before: true,
      insert:
        '/* jdy2-fd8: toolbar wraps —— 一行放不下时换行，搜索框不再被压成 0 宽（FD8 E02 F-03） */\n' +
        '.dynamic-table-toolbar {\n' +
        '  flex-wrap: wrap;\n' +
        '  row-gap: 8px;\n' +
        '  overflow: visible;\n' +
        '}\n' +
        '\n' +
        '.dynamic-table-toolbar__left {\n' +
        '  flex: 0 1 auto;\n' +
        '  flex-wrap: wrap;\n' +
        '  row-gap: 8px;\n' +
        '}\n' +
        '\n' +
        '.dynamic-table-toolbar__right {\n' +
        '  flex: 0 0 auto;\n' +
        '  margin-left: auto;\n' +
        '}\n' +
        '\n' +
        '.dynamic-table-toolbar__search {\n' +
        '  flex: 0 0 200px;\n' +
        '}\n' +
        '\n',
    });

    // E02 F-04：提交前的必填 / 长度 / 上传中校验错误显示在字段下方（借 Z2 规则错误的显示组件），不再只弹 toast
    const page = src('views/cube/system-manage/service/use-system-manage-page.ts');
    patch({
      file: page,
      marker: 'jdy2-fd8: required errors import',
      anchor: "import { extractSystemAppErrorMessage, isSystemAppAuthError } from '@/service/api/system-app';",
      insert:
        "\nimport { jdy2ShowRequiredErrors } from '@/views/form-designer/jdy2-rules/required-errors'; // jdy2-fd8: required errors import",
    });
    patchReplaceAll({
      file: page,
      marker: 'jdy2-fd8: required errors under fields',
      search: "      ElMessage.warning(result.errors[0]?.message ?? '请完善必填项');",
      replacement:
        '      jdy2ShowRequiredErrors(result.errors, selectedFd.value?.schema?.fieldSchema, { systemId: currentSystemId.value, columnId: currentColumnId.value }); // jdy2-fd8: required errors under fields',
      expect: 1,
    });

    // E03 P2-5：管理员权限组只能加「管理员」角色（company-service 也这样校验），选人弹窗和页头写明，员工搜不到时知道为什么
    patchReplaceAll({
      file: src('views/org-permission/admin-permission/index.vue'),
      marker: 'jdy2-fd8: admin only picker',
      search: "      title: '选择成员',",
      replacement: "      title: '选择成员（仅角色为「管理员」的成员）', // jdy2-fd8: admin only picker",
      expect: 1,
    });
    patchReplaceAll({
      file: src('views/org-permission/admin-permission/PermissionContent.vue'),
      marker: 'jdy2-fd8: admin only hint',
      search: '            为管理组分配可访问人员及权限，组内成员将继承下方权限配置。',
      replacement:
        // 替换文本不能包含 search 原文，否则重跑会再替换一次
        '            为管理组分配可访问人员及权限（只能添加角色为「管理员」的成员，员工请先在「内部组织」把角色改为管理员），组内成员将继承下方权限配置。<!-- jdy2-fd8: admin only hint -->',
      expect: 1,
    });
  }
}
