<?php

namespace App\Market\Http;

use App\Market\ListingCheck;
use App\Market\MarketToolMeta;
use App\Market\ModuleGate;
use App\Market\ModuleWire;
use App\Market\Resp;
use App\Market\ToolLicenseGate;
use App\Market\ToolPorter;
use App\Models\AiTool;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * installer 调的 AI 小工具市场内部口（契约 15 §6.2 E1）。口令与企业由 MarketInternalAuth 校验，
 * 所有查询都带 company_id = 可信头，A 企业的口令请求碰不到 B 企业的工具（查不到即 404）。
 */
class MarketToolsController
{
    public function __construct(private readonly ToolPorter $porter) {}

    public function export(Request $request, int $tool): JsonResponse
    {
        $model = $this->find($request, $tool);
        if ($model === null) {
            return Resp::error('TOOL_NOT_FOUND', \App\Extensions\Wording::of('工具不存在'), 404);
        }
        // 买来的市场工具不能再被打包出去（防倒卖）；伙伴上架的应是自己建的工具。
        // 例外 purpose=mirror：升级时 kit 要以 mirror 模式导出「客户现状」做三方合并（MK §升级），
        // 结果只在 installer 内部用、不会变成可上架的包，仍只限本企业（企业取可信头）
        $mirror = (string) $request->query('purpose', '') === 'mirror';
        if (MarketToolMeta::isMarket($model) && ! $mirror) {
            return Resp::error('MARKET_TOOL_COPY_FORBIDDEN', \App\Extensions\Wording::of('应用市场安装的 AI 小工具不能再导出'), 403, ['tool_id' => $tool]);
        }

        $out = $this->porter->export($model);
        // 不带 mirror 的只有上架打包（第一次上架、以后更新版本）：东西要给别的企业了，再查一遍密钥。不看总开关
        $bad = $mirror ? [] : ListingCheck::badParts($out);
        if ($bad !== []) {
            return Resp::error('MARKET_TOOL_HAS_SECRET', ListingCheck::say($tool, $bad), 422, ['tool_id' => $tool, 'parts' => $bad]);
        }

        return Resp::ok($out);
    }

    public function import(Request $request): JsonResponse
    {
        // 兼容 kit AiToolPort::importTool(tool, {source, license_id, existing_tool_id?, product_code?, sandbox?}) 的叫法：
        // tool ≡ definition、existing_tool_id ≡ target_tool_id，MI 可以原样转发
        $in = $request->all();
        if (! isset($in['definition']) && isset($in['tool'])) {
            $in['definition'] = $in['tool'];
        }
        if (! isset($in['target_tool_id']) && isset($in['existing_tool_id'])) {
            $in['target_tool_id'] = $in['existing_tool_id'];
        }
        $sandbox = filter_var($in['sandbox'] ?? false, FILTER_VALIDATE_BOOL);
        $v = Validator::make($in, [
            'definition' => ['required', 'array'],
            'source' => ['required', 'in:market'],
            // 审核沙箱冒烟时还没有授权，允许不带
            'license_id' => [$sandbox ? 'nullable' : 'required'],
            'product_id' => ['nullable'],
            'product_code' => ['nullable', 'string', 'max:128'],
            'target_tool_id' => ['nullable', 'integer', 'min:1'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
            'sandbox' => ['nullable'],
        ]);
        if ($v->fails()) {
            return Resp::error('VALIDATION_FAILED', '参数不合法', 422, ['errors' => $v->errors()->toArray()]);
        }
        $data = $v->validated();
        $data['license_id'] = $data['license_id'] ?? null;
        $data['sandbox'] = $sandbox;
        foreach (['license_id', 'product_id'] as $k) {
            if (isset($data[$k]) && ! is_scalar($data[$k])) {
                return Resp::error('VALIDATION_FAILED', '参数不合法', 422, ['errors' => [$k => ['必须是标量']]]);
            }
        }

        $out = $this->porter->import($this->companyId($request), (int) $request->attributes->get('market_user_id', 0), $data);

        return $out['code'] === 'OK'
            ? Resp::ok($out['data'], $out['status'])
            : Resp::error($out['code'], $out['message'], $out['status'], $out['data']);
    }

    public function destroy(Request $request, int $tool): JsonResponse
    {
        $out = $this->porter->delete($this->companyId($request), $tool);
        $this->forget($request, $tool);

        return $out['code'] === 'OK'
            ? Resp::ok($out['data'], $out['status'])
            : Resp::error($out['code'], $out['message'], $out['status'], $out['data']);
    }

    public function suspend(Request $request, int $tool): JsonResponse
    {
        $model = $this->find($request, $tool);
        if ($model === null) {
            return Resp::error('TOOL_NOT_FOUND', \App\Extensions\Wording::of('工具不存在'), 404);
        }
        $out = $this->porter->suspend($model, ModuleWire::byModule($request->input(ModuleWire::IN_REASON)));
        $this->forget($request, $tool);

        return Resp::ok($out);
    }

    public function resume(Request $request, int $tool): JsonResponse
    {
        $model = $this->find($request, $tool);
        if ($model === null) {
            return Resp::error('TOOL_NOT_FOUND', \App\Extensions\Wording::of('工具不存在'), 404);
        }
        $out = $this->porter->resume($model, ModuleWire::byModule($request->input(ModuleWire::IN_REASON)));
        $this->forget($request, $tool);

        return Resp::ok($out);
    }

    /** 写「归哪个功能管」的标记：{module_key, module_name, rev}；module_key 明写 null = 确认和功能划分无关 */
    public function markModule(Request $request, int $tool): JsonResponse
    {
        $mark = ModuleWire::fromRequest(json_decode((string) $request->getContent(), true));

        return $this->writeModule($request, $tool, $mark, $mark !== null);
    }

    /** 去掉整个标记（= 还不知道归谁，有功能划分时不让跑） */
    public function clearModule(Request $request, int $tool): JsonResponse
    {
        return $this->writeModule($request, $tool, null, true);
    }

    /** @param  array<string, mixed>|null  $mark */
    private function writeModule(Request $request, int $tool, ?array $mark, bool $valid): JsonResponse
    {
        $model = $this->find($request, $tool);
        if ($model === null) {
            return Resp::error('TOOL_NOT_FOUND', \App\Extensions\Wording::of('工具不存在'), 404);
        }
        $out = $valid ? $this->porter->setModule($model, $mark) : null;
        $this->forget($request, $tool); // 内容没变、没写成也清
        if ($out === null) {
            return Resp::error('VALIDATION_FAILED', '参数不合法', 422, ['errors' => ['module' => ['功能标识、功能名称、划分版本没有填对']]]);
        }

        return $out['code'] === 'OK' ? Resp::ok($out['data']) : Resp::error($out['code'], $out['message'], $out['status'], $out['data']);
    }

    /** 这个工具记住的授权和功能结果都清掉，下一次运行现查 */
    private function forget(Request $request, int $tool): void
    {
        ToolLicenseGate::forget($tool, $this->companyId($request));
        ModuleGate::forget($tool, $this->companyId($request));
    }

    private function find(Request $request, int $tool): ?AiTool
    {
        return AiTool::query()->where('company_id', $this->companyId($request))->whereKey($tool)->first();
    }

    private function companyId(Request $request): int
    {
        return (int) $request->attributes->get('market_company_id', 0);
    }
}
