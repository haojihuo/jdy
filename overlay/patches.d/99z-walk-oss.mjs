/**
 * 99z-walk-oss.mjs —— 平台财务打不开客户上传的转账回单（走查-付款商店 第 2 条）。
 *
 *   services/oss-service/app/Domain/Oss/OssFileService.php            1 处：转账回单和合同附件一样，不给永久地址、落不对外的 local 盘、走 raw 读
 *   services/oss-service/app/Http/Controllers/OssFilesController.php  1 处：转账回单不能走 content（内部接口，没有登录态）
 *
 * 老文件按库里记的 bucket 读，不受影响。谁能跨企业读由网关 Jdy2OssGuard 判（只有平台管理员、只有回单、只读）。
 * 排在 40-dataplane 之后，锚点不同行，互不影响；可重复执行。
 */
import path from 'node:path';

export default function ({ newcube, patchReplaceAll, patch }) {
  if (!newcube) return;
  const oss = (p) => path.join(newcube, 'services/oss-service/app', p);
  patchReplaceAll({
    file: oss('Domain/Oss/OssFileService.php'),
    marker: 'jdy2-walk: billing receipt',
    search: 'return $this->isContractAttachment($bizDomain) || $this->isApprovalSignature($bizDomain);',
    replacement: "return $this->isContractAttachment($bizDomain) || $this->isApprovalSignature($bizDomain)\n            || $bizDomain === 'billing-receipt'; // jdy2-walk: billing receipt",
    expect: 1,
  });
  patch({
    file: oss('Http/Controllers/OssFilesController.php'),
    marker: 'jdy2-walk: billing receipt',
    anchor: "            return response()->json(['message' => '审批签名不能匿名读取'], 403);\n        }\n",
    insert: "        if ($bizDomain === 'billing-receipt') { // jdy2-walk: billing receipt\n            return response()->json(['message' => '转账回单不能匿名读取'], 403);\n        }\n",
  });
}
