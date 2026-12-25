/**
 * 99z-zzzzzzzzzzzzzzz-xh-guard.mjs —— XH 内部口令检查，默认只记日志、不拦（2026-12-23 按线上源码重合）。可重复执行。
 * 取代没有上过线的 99z-xh-internal-guard.mjs。只动 oss、datafactory、print 三个上游服务的启动文件：接上共用包 packages/jdy-internal-guard，包不在就跳过。
 */
import path from 'node:path';

const APP = [
  "\nreturn Application::configure(",
  "\n// jdy2-xh: internal guard —— 内部口令检查的共用包（XH）。放在这里而不是 providers.php：开了配置缓存时那个文件不执行。包不在就跳过，服务照常启动\nif (is_file($guard = dirname(__DIR__, 4).'/packages/jdy-internal-guard/load.php')) {\n    require_once $guard;\n}\n\nreturn Application::configure("
];
const PROVIDER = [
  "App\\Providers\\AppServiceProvider::class,",
  "App\\Providers\\AppServiceProvider::class,\n    ...(class_exists(\\Jdy2\\InternalGuard\\InternalGuardServiceProvider::class) ? [\\Jdy2\\InternalGuard\\InternalGuardServiceProvider::class] : []), // jdy2-xh: internal guard"
];

// 新内容里包含旧内容，主脚本数旧内容分不出打没打过：新内容已经有 expect 处就跳过，免得重铺时再插一遍
const applied = (fs, { file, replacement, expect }) =>
  fs.existsSync(file) && fs.readFileSync(file, 'utf8').split(replacement).length - 1 === expect;

export default function ({ newcube, fs, patchReplaceAll }) {
  if (!newcube) return;
  for (const name of ['oss', 'datafactory', 'print']) {
    const root = path.join(newcube, `services/${name}-service/bootstrap`);
    for (const [name2, [search, replacement]] of [['app.php', APP], ['providers.php', PROVIDER]]) {
      const op = { file: path.join(root, name2), marker: 'jdy2-xh: internal guard', search, replacement, expect: 1 };
      if (!applied(fs, op)) patchReplaceAll(op);
    }
  }
}
