/**
 * 99z-zzzzzzzzzzzz-xc1-rank.mjs —— XC1（2026-12-23）：级别低的管理员不能给级别比自己高的人代绑平台微信。可重复执行。
 *
 *   newcube/services/users-service/app/Domain/Auth/WechatMemberBindService.php  2 处：发票据、确认绑定各查一次
 *
 * 同一批的另外两个文件是 overlay 直接复制：
 *   users-service/app/Support/Jdy2/DelegateBindGuard.php、company-service/app/Http/Middleware/Jdy2OrgGuard.php。
 */
import path from 'node:path';

// 新内容里包含旧内容，主脚本数旧内容分不出打没打过：新内容已经有 expect 处就跳过，免得重铺时再插一遍
const applied = (fs, { file, replacement, expect }) =>
  fs.existsSync(file) && fs.readFileSync(file, 'utf8').split(replacement).length - 1 === expect;

export default function ({ newcube, fs, patchReplaceAll }) {
  if (!newcube) return;
  const line = '        $this->assertTargetBindable($targetUser, $companyId);\n';
  const op = {
    file: path.join(newcube, 'services/users-service/app/Domain/Auth/WechatMemberBindService.php'),
    marker: 'jdy2-xc1: bind rank',
    search: line,
    replacement:
      line +
      '        \\App\\Support\\Jdy2\\DelegateBindGuard::assertNotHigher($this->companyService, $companyId, (int) $operator->id, $targetProfile); // jdy2-xc1: bind rank\n',
    expect: 2,
  };
  if (!applied(fs, op)) patchReplaceAll(op);
}
