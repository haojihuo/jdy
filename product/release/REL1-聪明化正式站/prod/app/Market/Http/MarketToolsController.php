<?php

namespace App\Market\Http;

use App\Market\MarketToolMeta;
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
            return Resp::error('TOOL_NOT_FOUND', '工具不存在', 404);
        }
        // 买来的市场工具不能再被打包出去（防倒卖）；伙伴上架的应是自己建的工具。
        // 例外 purpose=mirror：升级时 kit 要以 mirror 模式导出「客户现状」做三方合并（MK §升级），
        // 结果只在 installer 内部用、不会变成可上架的包，仍只限本企业（企业取可信头）
        $mirror = (string) $request->query('purpose', '') === 'mirror';
        if (MarketToolMeta::isMarket($model) && ! $mirror) {
            return Resp::error('MARKET_TOOL_COPY_FORBIDDEN', '应用市场安装的 AI 小工具不能再导出', 403, ['tool_id' => $tool]);
        }

        return Resp::ok($this->porter->export($model));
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
        ToolLicenseGate::forget($tool, $this->companyId($request));

        return $out['code'] === 'OK'
            ? Resp::ok($out['data'], $out['status'])
            : Resp::error($out['code'], $out['message'], $out['status'], $out['data']);
    }

    public function suspend(Request $request, int $tool): JsonResponse
    {
        $model = $this->find($request, $tool);
        if ($model === null) {
            return Resp::error('TOOL_NOT_FOUND', '工具不存在', 404);
        }
        $out = $this->porter->suspend($model);
        ToolLicenseGate::forget($tool, $this->companyId($request));

        return Resp::ok($out);
    }

    public function resume(Request $request, int $tool): JsonResponse
    {
        $model = $this->find($request, $tool);
        if ($model === null) {
            return Resp::error('TOOL_NOT_FOUND', '工具不存在', 404);
        }
        $out = $this->porter->resume($model);
        ToolLicenseGate::forget($tool, $this->companyId($request));

        return Resp::ok($out);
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
