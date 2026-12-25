/**
 * 分文件补丁 · 上游连不上、超时，网关统一给中文提示（2026-12-25）
 *   backend/bootstrap/app.php                                                 withExceptions 里登记一次
 *   backend/app/Http/Controllers/Api/V1/OrgEngineController.php               返回类型放宽
 *   backend/app/Http/Controllers/Api/V1/MemberMenuGrantEngineController.php   返回类型放宽
 * 后两个方法只声明返回 Illuminate\Http\Response，里面「缺少登录信息」返回的是 JsonResponse，类型对不上会变成 500。跑几遍结果一样。
 */
const API = 'backend/app/Http/Controllers/Api/V1';
const SIG = 'public function proxy(Request $request, ?string $path = null): \\Illuminate\\Http\\Response';
const HOOK = '\\App\\Support\\Jdy2\\UpstreamDown::register($exceptions);';

export default function upstreamDown({ newcube, path, patchReplaceAll }) {
  if (!newcube) return;
  for (const name of ['OrgEngine', 'MemberMenuGrantEngine']) {
    const wide = `${SIG}|\\Illuminate\\Http\\JsonResponse\n`;
    patchReplaceAll({ file: path.join(newcube, `${API}/${name}Controller.php`), marker: wide, search: `${SIG}\n`, replacement: wide, expect: 1 });
  }
  patchReplaceAll({
    file: path.join(newcube, 'backend/bootstrap/app.php'),
    marker: HOOK,
    search: '->withExceptions(function (Exceptions $exceptions) {\n        //\n    })',
    replacement: `->withExceptions(function (Exceptions $exceptions) {\n        ${HOOK} // jdy2: 上游连不上、超时统一给中文提示\n    })`,
    expect: 1,
  });
}
