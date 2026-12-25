/**
 * 分文件补丁 · 到期与数据释放（契约 product/67 §6）：给 workflow-service 登记「有没有在办审批」的只读查询口。
 * 配套的新增文件在 overlay/newcube/services/workflow-service/app/Release。幂等。
 */
const LINE = `    // 到期与数据释放（契约 67）：计费来问的只读接口；共用包不在就不登记，服务照常启动
    ...(is_file(dirname(__DIR__, 4).'/packages/jdy-release/load.php') ? [\\App\\Release\\ReleaseHoldsServiceProvider::class] : []),
`;

export default function releaseHolds({ newcube, path, fs }) {
  if (!newcube) return;
  const file = path.join(newcube, 'services/workflow-service/bootstrap/providers.php');
  if (!fs.existsSync(file)) return;
  const src = fs.readFileSync(file, 'utf8');
  if (src.includes('ReleaseHoldsServiceProvider')) return;
  const end = src.lastIndexOf('];');
  if (end < 0) throw new Error('release-holds: providers.php 结尾不是 ];，请人工看');
  fs.writeFileSync(file, src.slice(0, end) + LINE + src.slice(end));
}
