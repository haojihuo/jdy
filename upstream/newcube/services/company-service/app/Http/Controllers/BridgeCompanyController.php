<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\CompanyCertProfile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * 身份桥（jdy2/bridge-service）给 company-service 的 overlay 新增文件：企业检索（4b 机构自助开通用）。
 *
 *  GET /api/v1/internal/bridge/companies?id=&name=&keyword=&limit=
 *   - id       精确查一家
 *   - name     机构名精确匹配（忽略首尾空白与全半角差异）
 *   - keyword  模糊搜索（LIKE %kw%）
 *  返回 { items: [{ id, name, code, status, creator_user_id, certified, credit_code, legal_person, certified_at }] }
 *
 * 只读；头 X-Internal-Token 必须等于 .env 的 BRIDGE_INTERNAL_TOKEN（apply-overlay.sh 写入）。
 * 上游 GET /companies 只能按 code 过滤且 limit ≤ 100，自助开通要按名称找企业，所以在这里加一个只读接口；不改上游任何类。
 */
class BridgeCompanyController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        // 审计修复 Z-078：用 config() 读，不直接 env()（config:cache 之后 env() 取不到，接口会全部 403）
        $expected = (string) config('jdy2.bridge_internal_token', '');
        $given = (string) $request->header('X-Internal-Token', '');
        if ($expected === '' || $given === '' || ! hash_equals($expected, $given)) {
            return response()->json(['code' => 'FORBIDDEN', 'message' => 'internal token mismatch'], 403);
        }

        $validator = Validator::make($request->query(), [
            'id' => 'sometimes|integer|min:1',
            'name' => 'sometimes|string|max:255',
            'keyword' => 'sometimes|string|max:255',
            'limit' => 'sometimes|integer|min:1|max:50',
        ]);
        if ($validator->fails()) {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422);
        }
        $data = $validator->validated();
        $limit = (int) ($data['limit'] ?? 20);

        $q = Company::query()->orderByDesc('id');
        if (isset($data['id'])) {
            $q->where('id', (int) $data['id']);
        } elseif (isset($data['name']) && trim($data['name']) !== '') {
            // 全半角 / 首尾空白差异在 PHP 侧归一化比较；SQL 先用去空白后的核心词缩小范围
            $target = self::normalizeName($data['name']);
            $core = trim($data['name']);
            $q->where(function ($w) use ($core, $target): void {
                $w->where('name', 'like', '%'.self::escapeLike($core).'%')
                    ->orWhere('name', 'like', '%'.self::escapeLike($target).'%');
            });
        } elseif (isset($data['keyword']) && trim($data['keyword']) !== '') {
            $q->where('name', 'like', '%'.self::escapeLike(trim($data['keyword'])).'%');
        } else {
            return response()->json(['code' => 'VALIDATION_FAILED', 'message' => 'id / name / keyword 至少给一个'], 422);
        }

        /** @var \Illuminate\Support\Collection<int, Company> $rows */
        $rows = $q->limit(isset($data['name']) ? 200 : $limit)->get();
        if (isset($data['name'])) {
            $target = self::normalizeName($data['name']);
            $rows = $rows->filter(static fn (Company $c): bool => self::normalizeName((string) $c->name) === $target)->take($limit)->values();
        }

        $ids = $rows->pluck('id')->map(static fn ($v): int => (int) $v)->all();
        $certs = $ids === [] ? collect() : CompanyCertProfile::query()->whereIn('company_id', $ids)->get()->keyBy('company_id');

        $items = $rows->map(static function (Company $c) use ($certs): array {
            /** @var CompanyCertProfile|null $cert */
            $cert = $certs->get((int) $c->id);
            $creditCode = $cert !== null ? trim((string) ($cert->credit_code ?? '')) : '';

            return [
                'id' => (int) $c->id,
                'name' => (string) $c->name,
                'code' => (string) $c->code,
                'status' => (string) ($c->status ?? Company::STATUS_ACTIVE),
                'creator_user_id' => $c->creator_user_id !== null ? (int) $c->creator_user_id : null,
                'certified' => $cert !== null && $creditCode !== '',
                'credit_code' => $creditCode !== '' ? $creditCode : null,
                'legal_person' => $cert !== null ? (string) ($cert->legal_representative ?? '') : '',
                'certified_at' => $cert?->certified_at?->toIso8601String(),
            ];
        })->values()->all();

        return response()->json(['items' => $items, 'total' => count($items)]);
    }

    /** 忽略首尾空白、所有空白、全半角差异（字母 / 数字 / 标点）后的比较键 */
    public static function normalizeName(string $name): string
    {
        $s = trim($name);
        // 全角字母数字空格 → 半角（mb_convert_kana 的 a = 全角英数字→半角，s = 全角空格→半角）
        $s = mb_convert_kana($s, 'as', 'UTF-8');
        // 常见全角标点 → 半角
        $s = strtr($s, ['（' => '(', '）' => ')', '，' => ',', '。' => '.', '：' => ':', '；' => ';', '－' => '-', '—' => '-', '・' => '.', '／' => '/']);
        $s = preg_replace('/\s+/u', '', $s) ?? $s;

        return mb_strtolower($s, 'UTF-8');
    }

    private static function escapeLike(string $s): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $s);
    }
}
