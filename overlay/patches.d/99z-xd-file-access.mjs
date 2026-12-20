/**
 * 分文件补丁 · XD 附件权限（product/fix-handoff/XD-附件.md，S06-1 / S06-4 / S06-10 / S06-12 / S06-13）。幂等；排在最后。
 *
 *   newcube/backend
 *     bootstrap/providers.php                         +1 行：注册 Jdy2FileAccessServiceProvider（权限、短期地址都在 overlay 新文件里，不改上游控制器）
 *   newcube/services/print-service
 *     Domain/PrintTemplate/PrintTemplateService.php   只有「新建模板」会建表；列表回空，看 / 改 / 删 / 设默认按模板不存在回 404
 */
export default function fileAccess({ newcube, path, patch, patchReplaceAll }) {
  if (!newcube) return;
  patch({
    file: path.join(newcube, 'backend/bootstrap/providers.php'),
    marker: 'Jdy2FileAccessServiceProvider',
    anchor: 'App\\Providers\\AppServiceProvider::class,',
    insert: '\n    App\\Providers\\Jdy2FileAccessServiceProvider::class, // jdy2-xd: file access',
  });

  const service = path.join(newcube, 'services/print-service/app/Domain/PrintTemplate/PrintTemplateService.php');
  const ensure = '                $this->ensureMysqlTable($conn, $mysqlTable, $systemId);\n\n';
  patchReplaceAll({
    file: service,
    marker: 'jdy2-xd: list never creates the table',
    search: `${ensure}                $rows = `,
    replacement:
      '                if (! Schema::connection($conn)->hasTable($mysqlTable)) {\n' +
      '                    return []; // jdy2-xd: list never creates the table\n' +
      '                }\n\n                $rows = ',
    expect: 1,
  });
  patchReplaceAll({
    file: service,
    marker: 'jdy2-xd: only store() creates the table',
    search: `${ensure}                $row = `,
    replacement:
      '                if (! Schema::connection($conn)->hasTable($mysqlTable)) {\n' +
      '                    throw new PrintTemplateNotFoundException; // jdy2-xd: only store() creates the table\n' +
      '                }\n\n                $row = ',
    expect: 4,
  });
}
