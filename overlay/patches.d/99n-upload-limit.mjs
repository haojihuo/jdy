/**
 * 99n-upload-limit.mjs —— 单文件上限按企业套餐走（上游网关、oss-service 都写死 20MB），大文件不再整个读进内存。
 *
 * 动了上游哪里（newcube）：
 *   backend/app/Http/Controllers/Api/V1/OssEngineController.php       2 处：默认上限 → UploadLimit；转发改为流式、超时 30 → 290 秒
 *   services/oss-service/app/Http/Controllers/OssFilesController.php  1 处：默认上限 → Jdy2UploadLimit
 *   services/oss-service/app/Domain/Oss/{StorageAdapterInterface,LocalStorageAdapter,ObjectStorageAdapter}.php  1～2 处：put() 接受文件流；两个实现写盘失败时报错（原来忽略，会留下没有文件的记录）
 *   services/oss-service/app/Domain/Oss/OssFileService.php            1 处：按文件流落盘
 * 合同附件 20MB、付款凭证 10MB 不动。nginx 那一段在 server/04-fpm-nginx.sh（location = /api/v1/oss/files）。
 */
export default function uploadLimit(ctx) {
  const { newcube, path, patchReplaceAll } = ctx;
  if (!newcube) return;
  const gw = path.join(newcube, 'backend/app/Http/Controllers/Api/V1/OssEngineController.php');
  const oss = (p) => path.join(newcube, 'services/oss-service/app', p);

  patchReplaceAll({
    file: gw,
    marker: 'jdy2-upload: platform cap',
    search: '        return [20480, []];\n',
    replacement: '        return \\App\\Support\\Jdy2\\UploadLimit::rule(); // jdy2-upload: platform cap\n',
    expect: 1,
  });
  patchReplaceAll({
    file: gw,
    marker: 'jdy2-upload: stream',
    search:
      "            $r = Http::timeout(30)\n                ->attach('file', file_get_contents($request->file('file')->getRealPath()), ",
    replacement:
      "            $r = Http::timeout(290) // jdy2-upload: stream\n                ->attach('file', fopen($request->file('file')->getRealPath(), 'rb'), ",
    expect: 1,
  });
  patchReplaceAll({
    file: oss('Http/Controllers/OssFilesController.php'),
    marker: 'jdy2-upload: plan limit',
    search: '        return [20480, []];\n',
    replacement:
      "        return \\App\\Support\\Jdy2UploadLimit::rule((int) $request->input('enterprise_id', 0)); // jdy2-upload: plan limit\n",
    expect: 1,
  });
  for (const name of ['StorageAdapterInterface', 'LocalStorageAdapter', 'ObjectStorageAdapter']) {
    patchReplaceAll({
      file: oss(`Domain/Oss/${name}.php`),
      marker: '/* jdy2-upload: string|resource */ $content',
      search: 'string $path, string $content, array $options',
      replacement: 'string $path, /* jdy2-upload: string|resource */ $content, array $options',
      expect: 1,
    });
  }
  for (const name of ['LocalStorageAdapter', 'ObjectStorageAdapter']) {
    patchReplaceAll({
      file: oss(`Domain/Oss/${name}.php`),
      marker: 'jdy2-upload: write failure',
      search: '        Storage::disk($this->disk)->put($path, $content, $options);\n',
      replacement:
        '        // jdy2-upload: write failure\n' +
        '        if (Storage::disk($this->disk)->put($path, $content, $options) === false) {\n' +
        "            throw new \\RuntimeException('文件保存失败，请重试');\n" +
        '        }\n',
      expect: 1,
    });
  }
  patchReplaceAll({
    file: oss('Domain/Oss/OssFileService.php'),
    marker: 'jdy2-upload: stream',
    search: "        $adapter->put($objectKey, $file->getContent(), ['visibility' => $visibility]);\n",
    replacement:
      "        // jdy2-upload: stream —— 大文件不整个读进内存\n" +
      "        $stream = fopen($file->getRealPath(), 'rb');\n" +
      '        if ($stream === false) {\n' +
      "            throw new RuntimeException('读取上传文件失败');\n" +
      '        }\n' +
      '        try {\n' +
      "            $adapter->put($objectKey, $stream, ['visibility' => $visibility]);\n" +
      '        } finally {\n' +
      '            if (is_resource($stream)) {\n' +
      '                fclose($stream);\n' +
      '            }\n' +
      '        }\n',
    expect: 1,
  });
}
