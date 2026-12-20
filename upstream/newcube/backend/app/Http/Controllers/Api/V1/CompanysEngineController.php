<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\LowCode\CompanysEngine\CompanyInfoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * 企业管理网关控制器。
 * 对外提供企业主数据 CRUD，内部在 remote/local 两套实现间切换。
 */
class CompanysEngineController extends Controller
{
    private CompanyInfoService $companies;

    /**
     * 注入企业领域服务实例。
     */
    public function __construct(CompanyInfoService $companies)
    {
        $this->companies = $companies;
    }

    /**
     * 获取企业列表，支持按企业编码筛选。
     */
    public function index(Request $request)
    {
        // 列表仅接收有限过滤参数，减少网关到下游的参数漂移。
        $code = $request->query('code');
        $limit = (int) $request->query('limit', 50);

        if (config('atomic.mode') === 'remote') {
            $query = [];
            foreach (['page', 'per_page', 'limit', 'keyword', 'code', 'company_id'] as $key) {
                if ($request->query->has($key)) {
                    $query[$key] = $request->query($key);
                }
            }

            $r = Http::timeout(15)
                ->withHeaders($this->downstreamUserHeaders($request))
                ->get(config('atomic.company_url') . '/api/v1/companies', $query);

            return response()->json($r->json(), $r->status());
        }

        return response()->json(
            $this->companies->list($limit, is_string($code) ? $code : null)->values()
        );
    }

    /**
     * 按 ID 查询企业详情。
     */
    public function show(Request $request, int $id)
    {
        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)
                ->withHeaders($this->downstreamUserHeaders($request))
                ->get(config('atomic.company_url') . '/api/v1/companies/' . $id);

            return response()->json($r->json(), $r->status());
        }

        $company = $this->companies->getById($id);

        if ($company === null) {
            return response()->json(['message' => "\u{4f01}\u{4e1a}\u{4e0d}\u{5b58}\u{5728}"], 404);
        }

        return response()->json($company);
    }

    /**
     * @return array<string, string>
     */
    private function downstreamUserHeaders(Request $request): array
    {
        $headers = ['Accept' => 'application/json'];
        $authorization = $request->headers->get('Authorization');
        if (is_string($authorization) && preg_match('/^Bearer\s+\S+/i', $authorization) === 1) {
            $headers['Authorization'] = $authorization;
        }

        return $headers;
    }

    /**
     * 创建企业主数据。
     */
    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'required|string|max:64|unique:companies,code',
            'contact' => 'sometimes|nullable|string|max:255',
            'address' => 'sometimes|nullable|string|max:512',
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)->post(config('atomic.company_url') . '/api/v1/companies', $data);

            return response()->json($r->json(), $r->status());
        }

        $company = $this->companies->create($data);

        return response()->json($company, 201);
    }

    /**
     * 更新企业主数据。
     */
    public function update(int $id, Request $request)
    {
        $data = $request->validate([
            'name' => 'sometimes|string|max:255',
            'code' => 'sometimes|string|max:64|unique:companies,code,' . $id,
            'contact' => 'sometimes|nullable|string|max:255',
            'address' => 'sometimes|nullable|string|max:512',
        ]);

        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)->put(config('atomic.company_url') . '/api/v1/companies/' . $id, $data);

            return response()->json($r->json(), $r->status());
        }

        $company = $this->companies->getById($id);

        if ($company === null) {
            return response()->json(['message' => "\u{4f01}\u{4e1a}\u{4e0d}\u{5b58}\u{5728}"], 404);
        }

        $company = $this->companies->update($company, $data);

        return response()->json($company);
    }

    /**
     * 删除指定企业。
     */
    public function destroy(int $id)
    {
        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)->delete(config('atomic.company_url') . '/api/v1/companies/' . $id);

            return response()->json($r->json(), $r->status());
        }

        $company = $this->companies->getById($id);

        if ($company === null) {
            return response()->json(['message' => "\u{4f01}\u{4e1a}\u{4e0d}\u{5b58}\u{5728}"], 404);
        }

        $this->companies->delete($company);

        return response()->json(['message' => "\u{5df2}\u{5220}\u{9664}"]);
    }
}
