/**
 * 分文件补丁 · XF 规则计算接口的条数上限（product/fix-handoff/XF-付款和路径.md，对应 S13 报告 L3）。幂等。
 *
 *   newcube/backend                 Api/V1/RulesEngineController.php
 *   newcube/services/rules-service  Http/Controllers/RulesController.php
 *
 * 先单独数条数再做逐条校验：框架展开 rules.*.field 时会把每一条都建一遍，只加 max 挡不住。
 */
export default function xfRulesLimit({ newcube, path, patch }) {
  if (!newcube) return;
  const guard =
    "        if (is_array($request->input('rules')) && count($request->input('rules')) > 200) { // jdy2-xf: rules limit\n" +
    "            return response()->json(['message' => '一次最多计算 200 条规则', 'errors' => ['rules' => ['一次最多计算 200 条规则']]], 422);\n" +
    '        }\n';
  for (const file of [
    'backend/app/Http/Controllers/Api/V1/RulesEngineController.php',
    'services/rules-service/app/Http/Controllers/RulesController.php',
  ]) {
    patch({
      file: path.join(newcube, file),
      marker: 'jdy2-xf: rules limit',
      anchor: '    public function evaluate(Request $request)\n    {\n',
      insert: guard,
    });
  }
}
