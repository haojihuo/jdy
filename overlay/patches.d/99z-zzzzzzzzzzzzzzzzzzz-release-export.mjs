/**
 * 分文件补丁 · 客户整包导出（契约 product/67 §18.9）：给 users-service 登记短信验证的内部接口。
 * 配套的新增文件在 overlay/newcube/services/users-service。幂等。
 */
const LINE = `    App\\Providers\\Jdy2ReleaseExportServiceProvider::class, // 整包导出：短信验证（契约 67 §18.9）
`;

export default function releaseExport({ newcube, path, fs }) {
  if (!newcube) return;
  const file = path.join(newcube, 'services/users-service/bootstrap/providers.php');
  if (!fs.existsSync(file)) return;
  const src = fs.readFileSync(file, 'utf8');
  if (src.includes('Jdy2ReleaseExportServiceProvider')) return;
  const end = src.lastIndexOf('];');
  if (end < 0) throw new Error('release-export: providers.php 结尾不是 ];，请人工看');
  fs.writeFileSync(file, src.slice(0, end) + LINE + src.slice(end));
}
