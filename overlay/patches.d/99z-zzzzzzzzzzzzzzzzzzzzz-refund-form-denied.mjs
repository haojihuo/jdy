/**
 * 分文件补丁（2026-12-25）· 没有填写权限时提交，提示改成中文（表单服务 1 个上游文件、1 处）
 *   services/forms-service/app/Http/Controllers/FormInstancesController.php
 * 退款自动卸载会先收回填写权限，正在填的员工这时提交，原来弹出来的是英文 instance create denied。
 * 叠在 backend-1219、u1-field-base、u1-counters 之后；三个都不碰这一行，次序只是为了和线上的叠法一致。
 */
const OPS = [
 [
  "services/forms-service/app/Http/Controllers/FormInstancesController.php",
  "                return response()->json(['message' => 'instance create denied'], 403);\n",
  "                return response()->json(['message' => '你现在没有这张表单的填写权限，内容没有提交。需要填写请联系管理员', 'code' => 'INSTANCE_CREATE_DENIED'], 403);\n"
 ]
];

export default function ({ newcube, path, patchReplaceAll }) {
  if (!newcube) return;
  for (const [rel, search, replacement] of OPS) patchReplaceAll({ file: path.join(newcube, rel), marker: replacement, search, replacement, expect: 1 });
}

export function undo({ newcube, path, fs, read, write }) {
  if (!newcube) return;
  for (const [rel, search, replacement] of [...OPS].reverse()) {
    const file = path.join(newcube, rel);
    if (!fs.existsSync(file)) continue;
    const text = read(file);
    if (text.split(replacement).length === 2) write(file, text.split(replacement).join(search));
  }
}
