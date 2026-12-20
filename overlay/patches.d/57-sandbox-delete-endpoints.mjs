/**
 * 57-sandbox-delete-endpoints.mjs —— 委托第二批 W1（G §5 ①）对上游的锚点补丁。
 * 由 patch-upstream.mjs 末尾的加载器按文件名顺序执行。
 *
 * 三处，都是 bootstrap/providers.php +1 行注册 overlay 新增的 Provider（接口本身全在 overlay 新文件里，不改上游已有文件）：
 *   company-service Jdy2SandboxUndoCompanyServiceProvider DELETE /api/v1/internal/jdy2/form-publish/{systemAppId}/{columnId}
 *                  （删某栏目的表单发布配置；上游只有 PUT 没有删除）
 *   forms-service  Jdy2SandboxUndoFormsServiceProvider  DELETE /api/v1/internal/jdy2/form-definitions/{id}
 *                  （删一版没被数据引用的表单定义：MySQL 索引行 + Mongo 正文）
 *   print-service  Jdy2SandboxUndoPrintServiceProvider  POST   /api/v1/internal/jdy2/print-templates/{id}/restore
 *                  （按原 id 撤销软删）
 * 三个口都无条件验 X-Internal-Service-Token（.env INTERNAL_SERVICE_TOKEN；没配置则 403，等于关闭）。
 * 调用方只有 installer-service 的 HttpProductionWriter（回滚 / 残留清理）。marker 带 `jdy2-W1:` 前缀，幂等。
 */
const PROVIDER_ANCHOR = 'App\\Providers\\AppServiceProvider::class,';

export default function sandboxDeleteEndpointPatches(ctx) {
  const { newcube, path, patch } = ctx;
  if (!newcube) return;
  const svc = (name, rel) => path.join(newcube, 'services', `${name}-service`, rel);

  patch({
    file: svc('company', 'bootstrap/providers.php'),
    marker: 'jdy2-W1: company sandbox undo provider',
    anchor: PROVIDER_ANCHOR,
    insert: '\n    App\\Providers\\Jdy2SandboxUndoCompanyServiceProvider::class, // jdy2-W1: company sandbox undo provider',
  });

  patch({
    file: svc('forms', 'bootstrap/providers.php'),
    marker: 'jdy2-W1: forms sandbox undo provider',
    anchor: PROVIDER_ANCHOR,
    insert: '\n    App\\Providers\\Jdy2SandboxUndoFormsServiceProvider::class, // jdy2-W1: forms sandbox undo provider',
  });

  patch({
    file: svc('print', 'bootstrap/providers.php'),
    marker: 'jdy2-W1: print sandbox undo provider',
    anchor: PROVIDER_ANCHOR,
    insert: '\n    App\\Providers\\Jdy2SandboxUndoPrintServiceProvider::class, // jdy2-W1: print sandbox undo provider',
  });
}
