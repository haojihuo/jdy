<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Concerns\ForwardsServiceAuthorization;
use App\Http\Controllers\Controller;
use App\LowCode\OrdersEngine\OrderInfoService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * 订单引擎网关控制器。
 * 维护订单 CRUD 的统一契约，并屏蔽 remote/local 执行差异。
 */
class OrdersEngineController extends Controller
{
    use ForwardsServiceAuthorization;

    private OrderInfoService $orders;

    /**
     * 注入订单领域服务实例。
     */
    public function __construct(OrderInfoService $orders)
    {
        $this->orders = $orders;
    }

    /**
     * 获取订单列表，支持公司与状态筛选。
     */
    public function index(Request $request)
    {
        // 列表查询以登录 Token 内 company_id 为准，忽略客户端伪造。
        $cid = $this->authContext($request)['company_id'];
        $status = $request->query('status');
        $limit = (int) $request->query('limit', 50);

        if (config('atomic.mode') === 'remote') {
            $query = ['limit' => $limit];
            if ($cid > 0) {
                $query['company_id'] = $cid;
            }
            if (is_string($status) && $status !== '') {
                $query['status'] = $status;
            }

            $r = Http::timeout(15)->get(config('atomic.orders_url') . '/api/v1/orders', $query);

            return response()->json($r->json(), $r->status());
        }

        return response()->json(
            $this->orders->list($limit, $cid > 0 ? $cid : null, is_string($status) ? $status : null)->values()
        );
    }

    /**
     * 按 ID 查询订单详情。
     */
    public function show(int $id)
    {
        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)->get(config('atomic.orders_url') . '/api/v1/orders/' . $id);

            return response()->json($r->json(), $r->status());
        }

        $order = $this->orders->getById($id);

        if ($order === null) {
            return response()->json(['message' => 'Order not found'], 404);
        }

        return response()->json($order);
    }

    /**
     * 创建订单。
     */
    public function store(Request $request)
    {
        // remote 模式不依赖本地 companies 表，校验规则相应放宽为整数即可。
        $companyIdRule = config('atomic.mode') === 'remote'
            ? 'sometimes|nullable|integer|min:1'
            : 'sometimes|nullable|integer|exists:companies,id';

        $data = $request->validate([
            'company_id' => $companyIdRule,
            'title' => 'required|string|max:255',
            'status' => 'sometimes|string|max:32',
            'total_amount' => 'sometimes|numeric|min:0',
            'lines' => 'sometimes|array',
            'lines.*.sku' => 'required_with:lines|string|max:128',
            'lines.*.qty' => 'required_with:lines|integer|min:1',
            'lines.*.price' => 'sometimes|numeric|min:0',
            'meta' => 'sometimes|array',
        ]);

        if (! array_key_exists('status', $data)) {
            // 保持与服务端默认行为一致，避免不同模式下语义偏差。
            $data['status'] = 'draft';
        }
        if (! array_key_exists('total_amount', $data)) {
            $data['total_amount'] = 0;
        }

        $data['company_id'] = $this->authContext($request)['company_id'];

        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)->post(config('atomic.orders_url') . '/api/v1/orders', $data);

            return response()->json($r->json(), $r->status());
        }

        $order = $this->orders->create($data);

        return response()->json($order, 201);
    }

    /**
     * 更新订单。
     */
    public function update(int $id, Request $request)
    {
        $companyIdRule = config('atomic.mode') === 'remote'
            ? 'sometimes|nullable|integer|min:1'
            : 'sometimes|nullable|integer|exists:companies,id';

        $data = $request->validate([
            'company_id' => $companyIdRule,
            'title' => 'sometimes|string|max:255',
            'status' => 'sometimes|string|max:32',
            'total_amount' => 'sometimes|numeric|min:0',
            'lines' => 'sometimes|array',
            'lines.*.sku' => 'required_with:lines|string|max:128',
            'lines.*.qty' => 'required_with:lines|integer|min:1',
            'lines.*.price' => 'sometimes|numeric|min:0',
            'meta' => 'sometimes|array',
        ]);

        $data['company_id'] = $this->authContext($request)['company_id'];

        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)->put(config('atomic.orders_url') . '/api/v1/orders/' . $id, $data);

            return response()->json($r->json(), $r->status());
        }

        $order = $this->orders->getById($id);

        if ($order === null) {
            return response()->json(['message' => 'Order not found'], 404);
        }

        $order = $this->orders->update($order, $data);

        return response()->json($order);
    }

    /**
     * 删除订单。
     */
    public function destroy(int $id)
    {
        if (config('atomic.mode') === 'remote') {
            $r = Http::timeout(15)->delete(config('atomic.orders_url') . '/api/v1/orders/' . $id);

            return response()->json($r->json(), $r->status());
        }

        $order = $this->orders->getById($id);

        if ($order === null) {
            return response()->json(['message' => 'Order not found'], 404);
        }

        $this->orders->delete($order);

        return response()->json(['message' => 'Deleted']);
    }
}
