/** XD 附件越权（2026-12-23）：网关注册附件权限。可重复执行。 */
import path from 'node:path';
export default function ({ newcube, patch }) {
  if (!newcube) return;
  patch({
    file: path.join(newcube, 'backend/bootstrap/providers.php'),
    marker: 'jdy2-xd: file access',
    anchor: '    App\\Providers\\AppServiceProvider::class,\n',
    insert: '    App\\Providers\\Jdy2FileAccessServiceProvider::class, // jdy2-xd: file access\n',
  });
}
