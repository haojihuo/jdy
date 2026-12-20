/**
 * 分文件补丁 · XH 内部口令检查（product/fix-handoff/XH-内部口令.md，S19 M2）。幂等；只动三个上游服务的启动文件，和别人的补丁没有共同的锚点。
 *
 *   newcube/services/{oss,datafactory,print}-service
 *     bootstrap/app.php         加载共用包 packages/jdy-internal-guard（/opt/jdy2/packages；没有就跳过，服务照常启动）
 *     bootstrap/providers.php   登记它的 Provider
 *
 * 这三个服务原来的业务接口不看口令：带上任意 X-Company-Id 就能读写那家企业的文件、数据流、打印模板。
 * 档位由各服务 .env 的 INTERNAL_GUARD_MODE=off|log|enforce 决定，默认 log（只记录）。
 */
export default function internalGuard({ newcube, path, patch }) {
  if (!newcube) return;
  for (const name of ['oss', 'datafactory', 'print']) {
    const root = path.join(newcube, `services/${name}-service/bootstrap`);
    patch({
      file: path.join(root, 'app.php'),
      marker: 'jdy2-xh: internal guard',
      anchor: '\nreturn Application::configure(',
      before: true,
      insert:
        "\n// jdy2-xh: internal guard —— 放在这里而不是 providers.php：开了配置缓存时那个文件不执行\n" +
        "if (is_file($guard = dirname(__DIR__, 4).'/packages/jdy-internal-guard/load.php')) {\n" +
        '    require_once $guard;\n}\n',
    });
    patch({
      file: path.join(root, 'providers.php'),
      marker: 'jdy2-xh: internal guard',
      anchor: 'App\\Providers\\AppServiceProvider::class,',
      insert:
        '\n    ...(class_exists(\\Jdy2\\InternalGuard\\InternalGuardServiceProvider::class) ? [\\Jdy2\\InternalGuard\\InternalGuardServiceProvider::class] : []), // jdy2-xh: internal guard',
    });
  }
}
