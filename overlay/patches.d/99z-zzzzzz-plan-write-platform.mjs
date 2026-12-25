/**
 * 分文件补丁 · 套餐增删改在控制器里再查一次是不是平台企业（2026-12-24）
 *   backend/app/Http/Controllers/Api/V1/PlansEngineController.php   1 处：forward() 里，超管判断之后
 * 原因：第一道守卫 RestrictPlatformPlanWrites 曾按没解码的地址比，/api/v1/pl%61ns 能绕过，普通企业就能改全平台套餐。
 * 第一道和总入口（Jdy2RequestHygiene）是 overlay 整文件，已修；这里是第二道。跑几遍结果一样。
 */
const CTRL = 'backend/app/Http/Controllers/Api/V1/PlansEngineController.php';
const TEST = 'backend/tests/Feature/PlansGatewayTest.php';
const HEAD = "                'message' => '无权访问套餐配置',\n            ], 403);\n        }\n";
const NEXT = "\n        if (config('atomic.mode') !== 'remote') {";
const ADD = `        // jdy2: plan write second check —— 套餐是全平台共用的，增删改再查一次是不是平台企业（第一道在 RestrictPlatformPlanWrites）
        if (strtolower($method) !== 'get' && ($platform = \\App\\Support\\Jdy2\\GatewayIdentity::isPlatformCompany($companyId, $userId)) !== true) {
            return response()->json($platform === null
                ? ['code' => 'PLAN_GUARD_UNAVAILABLE', 'message' => '套餐服务暂不可用，请稍后重试']
                : ['code' => 'PLATFORM_ONLY', 'message' => '套餐配置仅平台管理员可操作'], $platform === null ? 503 : 403);
        }
`;
const T_OLD = "            if (str_contains($url, 'rules.stub') && str_starts_with($path, '/api/v1/plans')) {";
const T_ADD = "            if (str_contains($url, 'company.stub') && str_ends_with($path, '/companies/me/subscription')) {\n                return Http::response(['is_platform' => true], 200); // jdy2: 套餐增删改只有平台企业能做\n            }\n\n";

export default function planWritePlatform({ newcube, path, fs, patchReplaceAll, checkOnly }) {
  if (!newcube) return;
  patchReplaceAll({ file: path.join(newcube, CTRL), marker: 'jdy2: plan write second check', search: HEAD + NEXT, replacement: HEAD + ADD + NEXT, expect: 1 });
  // 上游自带的用例跟着补一句；对不上就算了，不影响线上
  const t = path.join(newcube, TEST);
  if (checkOnly || !fs.existsSync(t)) return;
  const text = fs.readFileSync(t, 'utf8');
  if (!text.includes('jdy2: 套餐增删改只有平台企业能做') && text.split(T_OLD).length === 2) fs.writeFileSync(t, text.replace(T_OLD, () => T_ADD + T_OLD));
}
