/**
 * 系统关闭与删除（契约 product/60 §5）· 附件服务：已删除系统的附件不算企业空间占用；加一条内部接口。
 */
export default function sysCloseOss({ newcube, path, patch }) {
  if (!newcube) return;
  const at = (p) => path.join(newcube, 'services/oss-service', p);
  const sum = "OssFile::query()->withTrashed()->where('enterprise_id', $companyId)->sum('size')";
  patch({
    file: at('app/Jdy2Billing/StorageQuota.php'),
    marker: 'jdy2-close: used',
    anchor: `            return (int) ${sum};\n`,
    before: true,
    insert: '            return TrashedSystems::usedBytes($companyId); // jdy2-close: used\n',
  });
  patch({
    file: at('app/Support/Jdy2OssUploadPolicy.php'),
    marker: 'jdy2-close: used',
    anchor: `            $used = (int) ${sum.replace('$companyId', '$enterpriseId')};\n`,
    insert: '            $used = \\App\\Jdy2Billing\\TrashedSystems::usedBytes($enterpriseId); // jdy2-close: used\n',
  });
  patch({
    file: at('app/Console/Commands/Jdy2BillingStockReport.php'),
    marker: 'jdy2-close: report',
    anchor: '            // 整数运算向上取整到 0.01 MB，避免浮点误差把 1.00 算成 1.01\n',
    before: true,
    insert: '            $row->bytes = \\App\\Jdy2Billing\\TrashedSystems::usedBytes($cid); // jdy2-close: report —— 和上传时判的是同一个数\n',
  });
  patch({
    file: at('app/Providers/Jdy2OssGuardServiceProvider.php'),
    marker: 'trashed-systems',
    anchor: "            Route::get('/internal/jdy2/oss/recycle-bin', [Jdy2OssOwnerController::class, 'recycleBin']);\n",
    insert:
      "            Route::get('/internal/jdy2/oss/trashed-systems', [\\App\\Http\\Controllers\\Jdy2TrashedSystemsController::class, 'show']);\n            Route::post('/internal/jdy2/oss/trashed-systems', [\\App\\Http\\Controllers\\Jdy2TrashedSystemsController::class, 'store']);\n",
  });
}
